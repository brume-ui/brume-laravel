<?php

namespace Brume\Uploads;

use Brume\Form\Fields\Upload;
use Brume\Form\Form;
use Brume\Support\Href;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\MimeTypes;

class TempUploads
{
    public static function connections(): array
    {
        $names = config('brume.uploads.connections') ?? [config('database.default')];
        if (! is_array($names) || $names === []) {
            throw new \LogicException('Configure uploads.connections with migrated database connections.');
        }
        foreach ($names as $name) {
            if (! is_string($name) || ! is_array(config('database.connections.'.$name))) {
                throw new \LogicException('Unknown upload database connection.');
            }
        }

        return array_values(array_unique($names));
    }

    public static function connection(Form $form): string
    {
        $name = $form->query()->getModel()->getConnection()->getName();
        if (! in_array($name, self::connections(), true)) {
            throw new \LogicException('Add the model connection to brume.uploads.connections and migrate brume_uploads there.');
        }

        return $name;
    }

    /**
     * Sniff the content type (never the client's claim) and derive the extension from it.
     * The extension is null unless it is allowed by uploads.safe_extensions.
     *
     * @return array{0: ?string, 1: ?string} [mime, safe extension]
     */
    public static function sniff(UploadedFile $file): array
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: null;
        $extensions = MimeTypes::getDefault()->getExtensions($mime ?? '');
        $safe = $mime !== null && $extensions !== [] && in_array($extensions[0], config('brume.uploads.safe_extensions', []), true);

        return [$mime, $safe ? $extensions[0] : null];
    }

    public function store(UploadedFile $file, Form $form, string $field, Upload $definition, array $rowContext = [], array $ancestorSources = []): array
    {
        $resolved = UploadContext::resolve($form, $field, $rowContext, $ancestorSources);
        if ($resolved['field'] !== $definition) {
            throw ValidationException::withMessages(['field' => 'Invalid upload field.']);
        }
        $form->formId();
        self::connection($form);
        $settings = $definition->settings();
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:'.($settings['maxSize'] / 1024)]])->validate();
        [$mime, $extension] = self::sniff($file);
        if ($extension === null || ($settings['accept'] !== [] && ! in_array($mime, $settings['accept'], true))) {
            throw ValidationException::withMessages(['file' => 'Unsupported file type.']);
        }
        $token = Str::random(40);
        $disk = config('brume.uploads.temp_disk', 'local');
        $path = 'brume-tmp/'.$token.'.'.$extension;
        $connection = self::connection($form);
        $guard = (string) config('brume.auth.guard');
        abort_unless(Auth::guard($guard)->check(), 401);
        $private = PrivateUploads::enabled($disk) || PrivateUploads::enabled($definition->diskName());
        $digest = $private ? hash_file('sha256', $file->getRealPath()) : null;
        if ($digest === false) {
            throw new \RuntimeException('Unable to hash temporary upload.');
        }
        $stored = Storage::disk($disk)->putFileAs('brume-tmp', $file, basename($path), $private ? ['visibility' => 'private'] : []);
        if ($stored === false) {
            throw new \RuntimeException('Unable to store temporary upload.');
        }
        try {
            $row = TempUpload::on($connection)->create([
                ...($private ? ['sha256' => $digest] : []),
                'token' => $token, 'form' => $form->formId(), 'field' => $resolved['template'], 'row_context' => $resolved['rowContext'] ?: null,
                'user_id' => (string) Auth::guard($guard)->id(), 'guard' => $guard,
                'record' => $form->record()?->getKey() === null ? null : (string) $form->record()->getKey(),
                'disk' => $disk, 'path' => $path, 'original_name' => basename($file->getClientOriginalName()),
                'mime' => $mime, 'size' => $file->getSize(), 'expires_at' => now()->addMinutes(config('brume.uploads.temp_ttl', 1440)), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);
            throw $e;
        }

        return self::response($row);
    }

    /** The UploadTempResponse of a stored row. */
    public static function response(TempUpload $row): array
    {
        $response = ['token' => $row->token, 'name' => $row->original_name, 'size' => $row->size, 'mime' => $row->mime,
            'expiresAt' => $row->expires_at->toIso8601String()];
        if (in_array($row->mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            $response['previewUrl'] = Href::checked(route('brume.uploads.preview', $row->token), 'upload preview');
        }

        return $response;
    }

    /** Lock and inspect on the model connection; archival consumes the row in that transaction. */
    public function claim(string $token, Form $form, string $field, array $rowContext = []): ?TempUpload
    {
        if (! preg_match('/^[A-Za-z0-9]{40}$/D', $token)) {
            return null;
        }
        $guard = (string) config('brume.auth.guard');
        if (! Auth::guard($guard)->check()) {
            return null;
        }

        $row = TempUpload::on(self::connection($form))
            ->where('token', $token)->where('form', $form->formId())->where('field', $field)
            ->where('guard', $guard)->where('user_id', (string) Auth::guard($guard)->id())
            ->where('record', $form->record()?->getKey() === null ? null : (string) $form->record()->getKey())
            ->where('expires_at', '>', now())->lockForUpdate()->first();

        // SQL collations may fold case/trailing spaces; authority bindings remain byte-exact.
        $bindings = ['token' => $token, 'form' => $form->formId(), 'field' => $field,
            'guard' => $guard, 'user_id' => (string) Auth::guard($guard)->id(),
            'record' => $form->record()?->getKey() === null ? null : (string) $form->record()->getKey()];
        foreach ($bindings as $name => $expected) {
            if ($row === null || $row->getAttribute($name) !== $expected) {
                return null;
            }
        }

        // JSON databases may reorder object properties; row order and typed values stay exact.
        $storedContext = array_map(fn ($identity) => ['path' => $identity['path'], 'key' => $identity['key']] + (array_key_exists('id', $identity) ? ['id' => $identity['id']] : []), $row?->row_context ?? []);

        return $row !== null && $storedContext === $rowContext ? $row : null;
    }
}
