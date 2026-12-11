<?php

namespace Brume\Settings;

use Brume\Form\Form;
use Brume\Form\FormValidator;
use Brume\Form\JsonValues;
use Brume\OperationLog\Masker;
use Brume\OperationLog\OperationLogger;
use Brume\Uploads\UploadArchiver;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Saves the settings page (spec §5.4a): validates the submitted values against the form, keeps only the keys the form
 * declares, archives the uploads, stores the changed ones (one row per full key) in one transaction and logs them. Keys no field declares, submitted or stored, are
 * never touched. Not FormSaver: there is no model row to save.
 */
class SettingsSaver
{
    public function __construct(private SettingsStore $store, private OperationLogger $logger) {}

    /**
     * @return array<string, array{old: mixed, new: mixed}> the changed keys, unmasked
     *
     * @throws ValidationException
     */
    public function save(Form $form, Request $request): array
    {
        $raw = JsonValues::requestValue($request, 'values', []);
        $raw = $raw instanceof \stdClass ? get_object_vars($raw) : $raw;
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['values' => 'Values must be an object.']);
        }

        $form->initialize();
        $validated = FormValidator::validate($form, $raw, $form->record());

        $record = $form->record();
        $changes = $passwords = [];
        $record->getConnection()->transaction(function () use ($form, $record, &$validated, &$changes, &$passwords) {
            // The old values from the DB under lock, not the cache: the upload paths this save replaces are deleted.
            $stored = $this->store->lockedAll();
            $current = SettingsRecord::fromSettings($stored);
            // Every upload field, built-in or a developer's: claim the temporary uploads and move them to the field's disk,
            // as FormSaver does. Replaced and cleared files go only once this transaction commits; a rollback removes the
            // copies and keeps the temporary uploads.
            app(UploadArchiver::class)->archive((clone $form)->forRecord($current), $current, $validated);

            foreach (FormValidator::editableFields($form, $record) as $key => $field) {
                $key = (string) $key;
                if (! Arr::has($validated, $key)) {
                    continue;
                }
                $value = $field->canonicalInput(Arr::get($validated, $key));
                if ($field->type() === 'password') {
                    // An empty password field means unchanged, as on every Brume form.
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $passwords[] = $key;
                }
                $old = $stored[$key] ?? null;
                if (json_encode($old) !== json_encode($value)) {
                    $changes[$key] = ['old' => $old, 'new' => $value];
                }
            }

            $this->store->put(array_map(fn (array $change) => $change['new'], $changes));
        });

        if ($changes === []) {
            return [];
        }
        // put() forgot the cache inside the transaction; a read since then may have cached the old values again.
        $this->store->forget();

        $logged = $changes;
        foreach ($passwords as $key) {
            if (isset($logged[$key])) {
                $logged[$key] = ['old' => Masker::MASK, 'new' => Masker::MASK];
            }
        }
        $this->logger->record('update', [
            'resource' => 'brume.settings',
            'permission' => 'brume.settings.update',
            'record_key' => null,
            'changes' => $logged,
        ]);

        return $changes;
    }
}
