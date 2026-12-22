<?php

namespace Brume\Form\Relations;

use Brume\Form\Fields\RelationPicker;
use Brume\Form\Fields\Repeater;
use Brume\Form\Form;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

final class RelationSynchronizer
{
    /** Removal modes, see remove(). */
    private const RESTORABLE = 'restorable';

    private const PURGE = 'purge';

    private const FORCE = 'force';

    private const NO_CASCADE_TIME = 'No representable cascade deletion time.';

    private ?Model $rootContext;

    public function save(RelationPlan $plan): void
    {
        $tree = $plan->operations();
        $this->rootContext = $tree['model']->exists ? $tree['model'] : null;
        $this->node($tree);
        $plan->acceptSavedRoot($tree['model']);
    }

    private function ownerKey(Model $model, string $column): mixed
    {
        $key = $model->getAttribute($column);
        if ($key === null || $key === '') {
            throw ValidationException::withMessages([$column => 'A relation needs a persisted owner key.']);
        }

        return $key;
    }

    private function node(array $node, ?Model $parent = null, ?array $binding = null, ?Form $form = null): void
    {
        $model = $node['model'];
        foreach ($node['fields'] as $path => $field) {
            if (Arr::has($node['values'], $path)) {
                if (($field instanceof Repeater || $field instanceof RelationPicker) && isset($node['jsonOriginals'][$path])) {
                    $field->fillWithOriginal($model, Arr::get($node['values'], $path), $node['jsonOriginals'][$path], $this->rootContext, $node['jsonTemplates'][$path], $node['jsonContexts'][$path]);
                } else {
                    $field->fill($model, Arr::get($node['values'], $path));
                }
            }
        }
        if ($binding !== null) {
            $model->setAttribute($binding['foreign'], $this->ownerKey($parent, $binding['local']));
            if (isset($binding['association'])) {
                $model->setAttribute($binding['association'], $binding['selected']);
            }
            if (isset($binding['order'])) {
                $model->setAttribute($binding['order'], $binding['position']);
            }
        }
        if (isset($node['ordering'])) {
            $model->setAttribute($node['ordering']['attribute'], $node['ordering']['position']);
        }
        foreach ($node['relations'] as $operation) {
            if ($operation['kind'] === 'belongsTo') {
                if ($operation['row'] !== null && ($operation['row']['fields'] !== [] || $operation['row']['relations'] !== [])) {
                    $this->node($operation['row']);
                }
                $model->setAttribute($operation['foreign'], $operation['selected']);
            }
        }
        $trashedAt = $node['restore'] ? $model->getRawOriginal($model->getDeletedAtColumn()) : null;
        // restore() saves the filled attributes and honours the model's restoring veto.
        $saved = $node['restore'] ? $model->restore() : $model->save();
        if (! $saved) {
            throw new \LogicException('The model refused form persistence.');
        }
        if ($trashedAt !== null && $form !== null) {
            // Rows this save itself keeps or removes under the restored row follow the plan instead.
            $planned = [];
            foreach ($node['relations'] as $operation) {
                if ($operation['kind'] === 'children') {
                    foreach ([...$operation['removed'], ...array_column($operation['rows'], 'model')] as $row) {
                        if ($row->exists) {
                            $planned[$operation['name']][] = (string) $row->getKey();
                        }
                    }
                }
            }
            $this->restoreNested($model, $form, $trashedAt, $planned);
        }
        foreach ($node['relations'] as $operation) {
            if ($operation['kind'] === 'belongsTo') {
                continue;
            }
            if ($operation['kind'] === 'pivot') {
                $relation = $model->{$operation['name']}();
                foreach ($operation['removed'] as $removed) {
                    if (! $relation->detach($removed)) {
                        throw new \LogicException('The pivot refused removal.');
                    }
                }
                foreach ($operation['rows'] as $row) {
                    $pivot = $row['model'];
                    // Keep every undeclared pivot attribute, while binding identities server-side.
                    $pivot->setAttribute($relation->getForeignPivotKeyName(), $this->ownerKey($model, $relation->getParentKeyName()));
                    $pivot->setAttribute($relation->getRelatedPivotKeyName(), $row['relatedKey']);
                    $this->node($row);
                }

                continue;
            }
            if ($operation['kind'] === 'direct') {
                foreach ($operation['removed'] as $removed) {
                    $removed->setAttribute($operation['foreign'], null);
                    if (! $removed->save()) {
                        throw new \LogicException('The model refused deselection.');
                    }
                }
            } else {
                // A row trashed by an earlier removal stays as it is (and keeps its removal time).
                $removed = array_values(array_filter($operation['removed'], fn (Model $row) => ! $this->trashed($row)));
                if ($removed !== []) {
                    $this->remove($removed, $operation['form'], $this->softDeletes($removed[0]) ? self::RESTORABLE : self::PURGE);
                }
            }
            foreach ($operation['rows'] as $row) {
                $this->node($row, $model, $row['binding'], $operation['form']);
            }
        }
    }

    /**
     * Removed owned rows (all of one relation, so of one model) take their owned nested rows with
     * them through declared nested relation repeaters and associateBy() intermediaries; BelongsTo and
     * direct HasMany selections are sources and stay as they are. Each nested relation is handled for
     * the whole batch with one locked query.
     *
     * RESTORABLE: lock and collect the active soft-deletable subtree and any prior deletion
     * boundaries. Other nested rows and pivots stay attached to the trashed row.
     * PURGE (a row removed by a hard delete): its subtree goes deepest first. Nested rows are deleted
     * by their own model (trashed where it uses SoftDeletes) and pivots detach; nested rows that were
     * already trashed would be left pointing at the deleted row, so they are force-deleted (FORCE).
     * FORCE: the row and everything under it, trashed or not, is physically deleted.
     *
     * @param  list<Model>  $rows
     */
    private function remove(array $rows, Form $form, string $mode, ?array &$cascade = null): void
    {
        $start = $mode === self::RESTORABLE && $cascade === null;
        if ($mode === self::RESTORABLE) {
            $cascade['groups'][] = $rows;
        }
        foreach ($form->fields() as $field) {
            if (! ($field instanceof Repeater || $field instanceof RelationPicker) || $field->relationName() === null) {
                continue;
            }
            // Built without its parent constraint, so the batch's keys constrain it instead.
            $relation = Relation::noConstraints(fn () => $field->relationship($rows[0]));
            if ($relation instanceof BelongsToMany) {
                if ($mode !== self::RESTORABLE) {
                    $this->detach($field, $rows);
                }
            } elseif ($relation instanceof HasMany && ($field instanceof Repeater || $field->associationAttribute() !== null)) {
                $soft = $this->softDeletes($relation->getRelated());
                if ($mode === self::RESTORABLE && ! $soft) {
                    continue;
                }
                $relation->addEagerConstraints($rows);
                if ($soft) {
                    $relation->withTrashed();
                }
                $children = $relation->lockForUpdate()->get()->all();
                $trashed = array_values(array_filter($children, fn (Model $child) => $this->trashed($child)));
                $active = array_values(array_filter($children, fn (Model $child) => ! $this->trashed($child)));
                if ($mode === self::RESTORABLE) {
                    foreach ($trashed as $old) {
                        $time = $old->getAttribute($old->getDeletedAtColumn());
                        if (! isset($cascade['latest']) || $time->gt($cascade['latest'])) {
                            $cascade['latest'] = $time;
                        }
                    }
                } elseif ($trashed !== []) {
                    $this->remove($trashed, $field->rowForm(), self::FORCE);
                }
                if ($active !== []) {
                    $this->remove($active, $field->rowForm(), $mode, $cascade);
                }
            }
        }
        if ($mode !== self::RESTORABLE) {
            $this->delete($rows, $mode === self::FORCE);
        } elseif ($start) {
            $this->trashCascade($cascade);
        }
    }

    /**
     * Keep the historic >= restore boundary, even on second-precision columns and a frozen clock.
     *
     * A batch moved ahead of the clock can leave what its columns hold: the four-digit year, or a narrower
     * type such as MySQL's TIMESTAMP (what softDeletes() creates there), which ends in 2038. Only the
     * database knows that range, so such a batch is read back. Strict MySQL refuses the value; lenient
     * MySQL would store a zero date. Either way the save is refused and its transaction rolls back.
     */
    private function trashCascade(array $cascade): void
    {
        $time = now()->startOfSecond();
        $ahead = isset($cascade['latest']) && $cascade['latest']->gte($time);
        if ($ahead) {
            $time = $cascade['latest']->copy()->startOfSecond()->addSecond();
            if ($time->year > 9999) {
                throw new \LogicException(self::NO_CASCADE_TIME);
            }
        }
        foreach ($cascade['groups'] as $rows) {
            // Keep normal model events. Align only the newly deleted rows, never prior tombstones.
            $this->delete($rows, false);
            $model = $rows[0];
            $column = $model->getDeletedAtColumn();
            $stored = $model->fromDateTime($time);
            $keys = [];
            foreach ($rows as $row) {
                if ($row->getRawOriginal($column) !== $stored) {
                    $keys[] = $row->getKey();
                }
            }
            if ($keys !== []) {
                try {
                    $model->newModelQuery()->whereKey($keys)->toBase()->update([$column => $stored]);
                } catch (QueryException $e) {
                    // SQLSTATE class 22 is a data exception: the value is outside the column's range.
                    throw $ahead && str_starts_with((string) $e->getCode(), '22') ? new \LogicException(self::NO_CASCADE_TIME, 0, $e) : $e;
                }
            }
            if ($ahead) {
                $kept = $model->newModelQuery()->whereKey(array_map(fn (Model $row) => $row->getKey(), $rows))->distinct()->pluck($column);
                if ($kept->count() !== 1 || $kept[0] === null || ! $time->equalTo($kept[0])) {
                    throw new \LogicException(self::NO_CASCADE_TIME);
                }
            }
        }
    }

    /** @param  list<Model>  $rows */
    private function delete(array $rows, bool $force): void
    {
        foreach ($rows as $row) {
            $deleted = $force && $this->softDeletes($row) ? $row->forceDelete() : $row->delete();
            if (! $deleted) {
                throw new \LogicException('The model refused removal.');
            }
        }
    }

    /**
     * Detach every pivot of the batch in one statement, keeping the relation's own pivot
     * constraints (wherePivot...), as detach() does for one parent. A custom pivot class (its model
     * events, observers or SoftDeletes) or a touching relation detaches row by row through detach().
     *
     * @param  list<Model>  $rows
     */
    private function detach(Repeater|RelationPicker $field, array $rows): void
    {
        $relation = $field->relationship($rows[0]);
        $query = $relation->newPivotQuery();
        // newPivotQuery() ends with the single-parent constraint; widen it to the whole batch.
        $parent = end($query->wheres);
        $bindings = $query->getRawBindings()['where'];
        $custom = ! in_array($relation->getPivotClass(), [Pivot::class, MorphPivot::class], true);
        $plain = ! $custom
            && $relation->getRelated()->getTouchedRelations() === []
            && ! $rows[0]->touches($relation->getRelationName());
        if (! $plain || ($parent['type'] ?? null) !== 'Basic' || $parent['column'] !== $relation->getQualifiedForeignPivotKeyName() || end($bindings) !== $parent['value']) {
            foreach ($rows as $row) {
                $owned = $field->relationship($row);
                // A custom Pivot::deleting listener can veto just one of many detachments.
                // Compare affected rows, since soft-deleted pivots may remain in the table.
                $expected = $custom ? $owned->newPivotQuery()->count() : 0;
                if ($owned->detach() < $expected) {
                    throw new \LogicException('The pivot refused removal.');
                }
            }

            return;
        }
        array_pop($query->wheres);
        array_pop($bindings);
        $query->setBindings($bindings, 'where');
        $query->whereIn($relation->getQualifiedForeignPivotKeyName(), array_map(fn (Model $row) => $row->getAttribute($relation->getParentKeyName()), $rows))->delete();
    }

    /**
     * Restoring a removed row also restores the soft-deletable nested rows its removal trashed:
     * those trashed at or after the row itself (see remove()). Rows trashed earlier on their own stay
     * trashed, and so do rows the save's own plan removes or keeps ($planned keys per relation name),
     * so a nested restorable selection that was not picked again stays removed.
     *
     * @param  array<string, list<string>>  $planned
     */
    private function restoreNested(Model $row, Form $form, string $trashedAt, array $planned = []): void
    {
        // SQLite compares stored timestamps as text. A whole second sorts before its
        // equivalent ".000000" parent when the child uses a less precise column.
        $trashedAt = preg_replace('/\.0+$/D', '', $trashedAt);
        foreach ($form->fields() as $field) {
            if (! ($field instanceof Repeater || $field instanceof RelationPicker) || $field->relationName() === null) {
                continue;
            }
            $relation = $field->relationship($row);
            if (! $relation instanceof HasMany || ! ($field instanceof Repeater || $field->associationAttribute() !== null) || ! $this->softDeletes($relation->getRelated())) {
                continue;
            }
            $related = $relation->getRelated();
            foreach ($relation->onlyTrashed()->where($related->getQualifiedDeletedAtColumn(), '>=', $trashedAt)->lockForUpdate()->get() as $child) {
                if (in_array((string) $child->getKey(), $planned[$field->relationName()] ?? [], true)) {
                    continue;
                }
                $childTrashedAt = $child->getRawOriginal($child->getDeletedAtColumn());
                if (! $child->restore()) {
                    throw new \LogicException('The model refused restoration.');
                }
                $this->restoreNested($child, $field->rowForm(), $childTrashedAt);
            }
        }
    }

    private function softDeletes(Model $model): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($model), true) && ! $model->isForceDeleting();
    }

    private function trashed(Model $model): bool
    {
        return $this->softDeletes($model) && $model->trashed();
    }
}
