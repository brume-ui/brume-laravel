<?php

namespace Brume\Form;

use Brume\Form\Fields\Captcha;
use Brume\Form\Fields\Upload;
use Brume\Models\FormDraft;
use Brume\OperationLog\PasswordFields;
use Brume\Uploads\TempUpload;
use Brume\Uploads\TempUploads;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Private per-user drafts of a step form (spec §5.4): one per user, form and record, on the form model's connection
 * (TempUploads::connection(), next to brume_uploads). Every query is scoped to the signed-in user.
 */
final class Drafts
{
    /** A byte count as the size copy shows it: B below 1 KB, KB below 1 MB, else MB; one decimal at most, no trailing `.0`. */
    public static function humanSize(int $bytes): string
    {
        foreach ([['MB', 1048576], ['KB', 1024]] as [$unit, $size]) {
            if ($bytes >= $size) {
                return rtrim(rtrim(number_format($bytes / $size, 1, '.', ''), '0'), '.').' '.$unit;
            }
        }

        return $bytes.' B';
    }

    /**
     * Cleans $values (editable fields only, no password field at any depth, no captcha answer, only the user's own live
     * upload tokens), checks the size, upserts the draft and extends the uploads it references, in one transaction.
     *
     * @throws ValidationException key `step` for an unknown or hidden step, `_draft` for a draft over max_bytes
     */
    public static function save(Form $form, ?Model $record, array $values, string $step): FormDraft
    {
        // JSON objects arrive as stdClass at any depth; a draft is stored as plain arrays.
        $values = JsonValues::validationView($values);
        if (! in_array($step, $form->stepKeys(), true) || ! $form->stepVisible($step, $values)) {
            throw ValidationException::withMessages(['step' => __('brume::form.step_not_found')]);
        }
        $clean = self::withoutKeys(FormValidator::editableValues($form, $values, $record), PasswordFields::names($form));
        unset($clean[Captcha::NAME]);
        $connection = TempUploads::connection($form);
        $userId = self::userId();

        DB::connection($connection)->transaction(function () use ($form, $record, $clean, $step, $connection, $userId) {
            $names = self::uploadNames($form);
            $rows = self::uploads($form, $record, self::tokens($clean, $names), lock: true);
            $uploads = [];
            $clean = self::keepUploads($clean, $names, $rows, '', $uploads);
            $json = json_encode($clean === [] ? new \stdClass : $clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $max = (int) config('brume.form_drafts.max_bytes', 1048576);
            if (strlen($json) > $max) {
                throw ValidationException::withMessages(['_draft' => __('brume::form.draft_too_large', ['size' => self::humanSize($max)])]);
            }
            $now = now();
            // Two tabs saving at once: the unique key makes the last write win, never a duplicate-key error.
            DB::connection($connection)->table('brume_form_drafts')->upsert([[
                'user_id' => $userId, 'form' => $form->formId(), 'record_key' => self::recordKey($record),
                'step' => $step, 'values' => $json, 'created_at' => $now, 'updated_at' => $now,
            ]], ['user_id', 'form', 'record_key'], ['step', 'values', 'updated_at']);
            $until = $now->copy()->addDays((int) config('brume.form_drafts.retention_days', 30));
            $ids = array_values(array_unique(array_map(fn (TempUpload $row) => $row->getKey(), $uploads)));
            if ($ids !== []) {
                TempUpload::on($connection)->whereKey($ids)->where('expires_at', '<', $until)->update(['expires_at' => $until]);
            }
        });

        return self::find($form, $record) ?? throw new \LogicException('The saved draft could not be read back.');
    }

    /** The signed-in user's draft of $form for $record (create mode when null). */
    public static function find(Form $form, ?Model $record): ?FormDraft
    {
        $key = ['user_id' => self::userId(), 'form' => $form->formId(), 'record_key' => self::recordKey($record)];
        $draft = FormDraft::on(TempUploads::connection($form))->where($key)->first();
        // SQL collations may fold case and trailing spaces; the owner and form must match byte for byte.
        foreach ($key as $column => $expected) {
            if ($draft !== null && $draft->getAttribute($column) !== $expected) {
                return null;
            }
        }

        return $draft;
    }

    /**
     * The FormDraft wire shape of the user's draft, or null. An upload token whose row is gone or expired is dropped from
     * values; the live ones are in uploads, keyed by their value path.
     */
    public static function forPage(Form $form, ?Model $record): ?array
    {
        $draft = self::find($form, $record);
        if ($draft === null) {
            return null;
        }
        $names = self::uploadNames($form);
        $values = is_array($draft->values) ? $draft->values : [];
        $uploads = [];
        $values = self::keepUploads($values, $names, self::uploads($form, $record, self::tokens($values, $names)), '', $uploads);
        foreach ($form->embedsPaths() as $path) {
            if (data_get($values, $path) === []) {
                data_set($values, $path, new \stdClass);
            }
        }

        return [
            'step' => $draft->step,
            'values' => $values === [] ? new \stdClass : $values,
            'savedAt' => self::savedAt($draft),
            'recordChangedSince' => self::recordChangedSince($record, $draft),
            'uploads' => $uploads === [] ? new \stdClass : array_map(fn (TempUpload $row) => TempUploads::response($row), $uploads),
        ];
    }

    public static function discard(Form $form, ?Model $record): void
    {
        FormDraft::on(TempUploads::connection($form))
            ->where(['user_id' => self::userId(), 'form' => $form->formId(), 'record_key' => self::recordKey($record)])
            ->delete();
    }

    /** ISO 8601 UTC. */
    public static function savedAt(FormDraft $draft): string
    {
        return $draft->updated_at->copy()->utc()->toIso8601ZuluString();
    }

    private static function recordChangedSince(?Model $record, FormDraft $draft): bool
    {
        $column = $record?->usesTimestamps() ? $record->getUpdatedAtColumn() : null;
        $updated = $column === null ? null : $record->getAttribute($column);

        return $updated instanceof \DateTimeInterface && Carbon::instance($updated)->gt($draft->updated_at);
    }

    private static function userId(): string
    {
        $guard = Auth::guard((string) config('brume.auth.guard'));
        abort_unless($guard->check(), 401);

        return (string) $guard->id();
    }

    private static function recordKey(?Model $record): string
    {
        return $record?->getKey() === null ? '' : (string) $record->getKey();
    }

    /**
     * The user's live temporary uploads among $tokens, keyed by token: the same owner, guard, form and record that
     * TempUploads::claim() checks.
     *
     * @param  list<string>  $tokens
     * @return array<string, TempUpload>
     */
    private static function uploads(Form $form, ?Model $record, array $tokens, bool $lock = false): array
    {
        if ($tokens === []) {
            return [];
        }
        $guard = (string) config('brume.auth.guard');
        $key = ['form' => $form->formId(), 'guard' => $guard, 'user_id' => self::userId(), 'record' => $record?->getKey() === null ? null : (string) $record->getKey()];
        $query = TempUpload::on(TempUploads::connection($form))->whereIn('token', $tokens)->where($key)->where('expires_at', '>', now());
        $rows = [];
        foreach (($lock ? $query->lockForUpdate() : $query)->get() as $row) {
            // Byte-exact, as claim() checks: SQL collations may fold case and trailing spaces.
            if (in_array($row->token, $tokens, true) && array_filter($key, fn ($expected, $column) => $row->getAttribute($column) !== $expected, ARRAY_FILTER_USE_BOTH) === []) {
                $rows[$row->token] = $row;
            }
        }

        return $rows;
    }

    /**
     * The names (last path segment) of a form's upload fields, at any depth of nested rows.
     *
     * @return list<string>
     */
    private static function uploadNames(Form $form): array
    {
        $names = [];
        foreach ($form->fields() as $path => $field) {
            if ($field instanceof Upload) {
                $names[] = Str::afterLast((string) $path, '.');
            }
            if (method_exists($field, 'rowForm')) {
                $names = [...$names, ...self::uploadNames($field->rowForm())];
            }
        }

        return array_values(array_unique($names));
    }

    private static function isToken(mixed $value): bool
    {
        return is_array($value) && is_string($value['token'] ?? null) && ! array_key_exists('path', $value);
    }

    /**
     * Every upload token under a key named after an upload field.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function tokens(array $values, array $names): array
    {
        $tokens = [];
        foreach ($values as $key => $item) {
            if (is_string($key) && in_array($key, $names, true)) {
                foreach (self::isToken($item) ? [$item] : (is_array($item) && array_is_list($item) ? $item : []) as $value) {
                    if (self::isToken($value)) {
                        $tokens[] = $value['token'];
                    }
                }
            } elseif (is_array($item)) {
                $tokens = [...$tokens, ...self::tokens($item, $names)];
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * $values keeping only the upload tokens in $rows: a dead single upload loses its key, a dead item of a multiple upload
     * leaves the list. $uploads collects the kept rows by value path.
     *
     * @param  list<string>  $names
     * @param  array<string, TempUpload>  $rows
     * @param  array<string, TempUpload>  $uploads
     */
    private static function keepUploads(array $values, array $names, array $rows, string $prefix, array &$uploads): array
    {
        foreach ($values as $key => $item) {
            $path = $prefix.$key;
            if (is_string($key) && in_array($key, $names, true)) {
                if (self::isToken($item)) {
                    if (isset($rows[$item['token']])) {
                        $uploads[$path] = $rows[$item['token']];
                    } else {
                        unset($values[$key]);
                    }
                } elseif (is_array($item) && array_is_list($item)) {
                    $kept = [];
                    foreach ($item as $value) {
                        if (self::isToken($value)) {
                            if (! isset($rows[$value['token']])) {
                                continue;
                            }
                            $uploads[$path.'.'.count($kept)] = $rows[$value['token']];
                        }
                        $kept[] = $value;
                    }
                    $values[$key] = $kept;
                }
            } elseif (is_array($item)) {
                $values[$key] = self::keepUploads($item, $names, $rows, $path.'.', $uploads);
            }
        }

        return $values;
    }

    /**
     * $value without any key named in $names, at any depth.
     *
     * @param  list<string>  $names
     */
    private static function withoutKeys(array $value, array $names): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, $names, true)) {
                unset($value[$key]);
            } elseif (is_array($item)) {
                $value[$key] = self::withoutKeys($item, $names);
            }
        }

        return $value;
    }
}
