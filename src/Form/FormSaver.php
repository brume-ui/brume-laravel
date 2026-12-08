<?php

namespace Brume\Form;

use Brume\Form\Fields\Captcha;
use Brume\Form\Relations\RelationPlanner;
use Brume\Form\Relations\RelationSynchronizer;
use Brume\Grid\Actions\Feedback;
use Brume\OperationLog\Masker;
use Brume\OperationLog\OperationLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormSaver
{
    /**
     * Saves $form's submitted values to $record (a new record when null), then writes the operation log: $event, or create /
     * update by whether $record is null, with the changed field paths. An update that changes nothing writes no row.
     */
    public function save(Form $form, ?Model $record, Request $request, ?string $event = null): array
    {
        $raw = JsonValues::requestValue($request, 'values', []);
        if ($raw instanceof \stdClass) {
            $raw = get_object_vars($raw);
        } elseif ($request->isJson()) {
            throw ValidationException::withMessages(['values' => 'Values must be an object.']);
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['values' => 'Values must be an object.']);
        }
        $creating = $record === null;
        $record ??= $form->query()->getModel()->newInstance();
        $connection = $record->getConnection();
        if ($form->query()->getModel()->getConnection()->getName() !== $connection->getName()) {
            throw ValidationException::withMessages(['record' => 'Form and root must use the same connection.']);
        }
        $connection->beginTransaction();
        try {
            if (! $creating) {
                $locked = (clone $form->query())->whereKey($record->getKey())->lockForUpdate()->firstOrFail();
                $record->setRawAttributes($locked->getAttributes(), true);
                $record->unsetRelations();
            }
            $context = $creating ? null : $record;
            $form->forRecord($context)->initializeForSave();
            // The answer is checked once and dropped: it is not a value, so nothing below ever sees it.
            if (($captcha = $form->captchaField()) !== null) {
                $captcha->assertAnswer($raw);
                unset($raw[Captcha::NAME]);
            }
            $feedback = $form->fire('submitted', $raw);
            if ($feedback instanceof Feedback) {
                $connection->rollBack();

                return ['cancelled' => true, 'feedback' => $feedback->toArray() ?: (object) []];
            }
            $form->assertSaveUrls();
            $planner = new RelationPlanner;
            $before = $planner->plan($form, $record, $raw, $context);
            $values = $before->values();
            // The log's before snapshot: the locked row, once the graph is known valid and before the saving hooks touch it. A
            // new record has none, so every value it is saved with is new.
            $snapshot = $creating ? [] : $this->snapshot($form, $record);
            $archiveForm = clone $form;
            $archiveForm->forRecord($creating ? null : clone $record);
            $identity = $record->getKey();
            $feedback = $form->fireSaving($record, $values);
            if ($feedback instanceof Feedback) {
                $connection->rollBack();

                return ['cancelled' => true, 'feedback' => $feedback->toArray() ?: (object) []];
            }
            if ($record->getKey() !== $identity || $record->getConnection()->getName() !== $connection->getName()) {
                throw ValidationException::withMessages(['record' => 'Saving hooks cannot change root identity or connection.']);
            }
            $plan = $planner->plan($form, $record, $values, $context)->withOriginalInventory($before->inventory()['original']);
            $values = $plan->values();
            // Complete graph validation precedes one whole-graph upload preflight.
            app(UploadArchiver::class)->archivePlan($archiveForm, $record, $values, $plan);
            (new RelationSynchronizer)->save($plan->withArchivedValues($values));
            // Read back from the database, so both snapshots go through the same casts.
            $changes = $snapshot === null ? null : $this->changes($form, $snapshot, $this->snapshot($form, $record, fresh: true), $raw);
            $feedback = $form->fire('saved', $record);
            $urls = $form->saveUrls($record);
            $result = $feedback instanceof Feedback ? $feedback->toArray() : [];
            $result += ['toast' => ['type' => 'success', 'message' => __($creating ? 'brume::form.created' : 'brume::form.updated', ['name' => $form->formName()])]];
            $response = ['id' => $record->getKey(), 'feedback' => $result, 'urls' => $urls];
            $connection->commit();
            if ($creating || $changes !== []) {
                $logger = app(OperationLogger::class);
                $logger->guard(fn () => $logger->record($event ?? ($creating ? 'create' : 'update'), [
                    ...$logger->routeContext($request->route() instanceof Route ? $request->route() : null),
                    'record_key' => $record->getKey(),
                    'changes' => $changes,
                ]));
            }

            return $response;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * The form's values for $record (read back from the database when $fresh) as the edit page reads them, without
     * evaluating any row's readOnly or rules callbacks. Read under a savepoint: when reading fails, the failure is reported
     * and rolled back to the savepoint (a failed query would otherwise abort a PostgreSQL transaction), the save goes on,
     * and null is returned, so the log has no changes.
     */
    protected function snapshot(Form $form, Model $record, bool $fresh = false): ?array
    {
        $connection = $record->getConnection();
        $connection->beginTransaction();
        try {
            $read = $fresh ? ($record->fresh() ?? $record) : $record;
            $values = (new FormSnapshot(capabilities: false))->values($form, $read, root: $read);
            $connection->commit();

            return $values;
        } catch (\Throwable $e) {
            $connection->rollBack();
            report($e);

            return null;
        }
    }

    /**
     * The changed top-level paths between the two snapshots; a password field counts as changed when it was submitted
     * non-empty, and a password field inside a repeater or relation row is masked wherever its name appears under its
     * container. Null when a snapshot could not be read, or the diff failed (reported).
     *
     * @return array<string, array{old: mixed, new: mixed}>|null
     */
    protected function changes(Form $form, array $before, ?array $after, array $raw): ?array
    {
        if ($after === null) {
            return null;
        }

        return app(OperationLogger::class)->guard(function () use ($form, $before, $after, $raw) {
            $fields = $form->fields();
            $passwords = array_keys(array_filter($fields, fn ($field) => $field->type() === 'password'));
            $submitted = [];
            foreach ($passwords as $path) {
                $submitted[$path] = Arr::get($raw, $path);
            }
            $changes = app(OperationLogger::class)->diff($before, $after, $passwords, $submitted);
            foreach ($fields as $path => $field) {
                if (isset($changes[$path]) && method_exists($field, 'rowForm') && ($names = $this->passwordNames($field->rowForm())) !== []) {
                    $changes[$path] = $this->maskKeys($changes[$path], $names);
                }
            }

            return $changes;
        });
    }

    /**
     * The names of the password fields of a row form, at any depth of nested rows.
     *
     * @return list<string>
     */
    protected function passwordNames(Form $row): array
    {
        $names = [];
        foreach ($row->fields() as $path => $field) {
            if ($field->type() === 'password') {
                $names[] = Str::afterLast((string) $path, '.');
            }
            if (method_exists($field, 'rowForm')) {
                $names = [...$names, ...$this->passwordNames($field->rowForm())];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * $value with every value under a key named in $names replaced by the mask, at any depth.
     *
     * @param  list<string>  $names
     */
    protected function maskKeys(mixed $value, array $names): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = is_string($key) && in_array($key, $names, true) ? Masker::MASK : $this->maskKeys($item, $names);
        }

        return $value;
    }

    protected function fill(array $fields, Model $record, array $values): void
    {
        foreach ($fields as $path => $field) {
            if (Arr::has($values, $path)) {
                $field->fill($record, Arr::get($values, $path));
            }
        }
    }
}
