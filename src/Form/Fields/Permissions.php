<?php

namespace Brume\Form\Fields;

use Brume\Facades\Brume;
use Brume\Permissions\Catalog;
use Brume\Permissions\KeyDeriver;
use Brume\Permissions\Permissions as PermissionChecks;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * The permission matrix (field type `permissions`): the value is a list of permission names, drawn
 * as one row of checkboxes per catalog resource. Names the editor may not grant are sent in
 * `locked`; the browser shows them but cannot toggle them, and resolve() keeps them as they were
 * whatever is submitted (spec §5.7). Saving the value is the form's job (see RoleResource).
 */
class Permissions extends Field
{
    /** @var array{resources: list<array<string, mixed>>}|null */
    protected ?array $catalog = null;

    /** @var list<string>|null null: the signed-in admin's grantable names */
    protected ?array $editable = null;

    public function type(): string
    {
        return 'permissions';
    }

    /**
     * The resources and abilities to draw. Defaults to Brume::permissions().
     *
     * @param  Catalog|array{resources: list<array<string, mixed>>}  $catalog
     */
    public function catalog(Catalog|array $catalog): static
    {
        $this->catalog = $catalog instanceof Catalog ? $catalog->toArray() : $catalog;

        return $this;
    }

    /**
     * The names the editor may toggle. Defaults to what the signed-in admin may grant: every name
     * for a super admin, their own names for anyone else (Permissions::grantableBy()).
     *
     * @param  list<string>  $names
     */
    public function editableNames(array $names): static
    {
        $this->editable = array_values($names);

        return $this;
    }

    /** @return array{resources: list<array<string, mixed>>} */
    public function catalogArray(): array
    {
        return $this->catalog ?? Brume::permissions()->toArray();
    }

    /**
     * Every name in the catalog, in matrix order.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];
        foreach ($this->catalogArray()['resources'] as $resource) {
            foreach ($resource['abilities'] as $ability) {
                $names[] = $resource['key'].'.'.$ability['key'];
            }
        }

        return $names;
    }

    /** @return list<string> */
    public function editable(): array
    {
        if ($this->editable === null) {
            $checks = app(PermissionChecks::class);
            $this->editable = $checks->grantableBy($checks->user());
        }

        return array_values(array_intersect($this->names(), $this->editable));
    }

    /**
     * The catalog names the editor may not toggle.
     *
     * @return list<string>
     */
    public function locked(): array
    {
        return array_values(array_diff($this->names(), $this->editable()));
    }

    /**
     * What to store, in matrix order: the submitted names the editor may toggle, plus the stored
     * names the editor may not (kept as they were). Names outside the catalog, stale or forged, are
     * dropped either way. Any ability on a key brings `<key>.view` with it (spec §5.1: every ability
     * implies view), so no combination of locked and submitted names stores an ability without view.
     *
     * @param  list<string>  $submitted
     * @param  list<string>  $previous
     * @return list<string>
     */
    public function resolve(array $submitted, array $previous): array
    {
        $editable = $this->editable();
        $locked = $this->locked();
        $names = $this->names();

        $kept = array_filter(
            $names,
            fn (string $name) => (in_array($name, $submitted, true) && in_array($name, $editable, true))
                || (in_array($name, $previous, true) && in_array($name, $locked, true)),
        );
        $views = array_map(fn (string $name) => substr($name, 0, (int) strrpos($name, '.')).'.view', $kept);

        return array_values(array_filter($names, fn (string $name) => in_array($name, $kept, true) || in_array($name, $views, true)));
    }

    public function isLong(): bool
    {
        return true;
    }

    public function impliedRules(): array
    {
        return ['array', 'list', ...parent::impliedRules()];
    }

    public function serverRules(?Model $record = null, ?Model $model = null, bool $includeUnique = true): array
    {
        return [...parent::serverRules($record, $model, $includeUnique), $this->namesRule()];
    }

    /** Every submitted entry is a well-formed permission name; one malformed entry fails the field. */
    protected function namesRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_array($value)) {
                return;
            }
            foreach ($value as $name) {
                if (! is_string($name) || ! preg_match(KeyDeriver::NAME.'D', $name)) {
                    $fail(__('brume::validation.permission_names', ['attribute' => $this->validationLabel()]));

                    return;
                }
            }
        };
    }

    /** Stored names the catalog no longer has are not shown (spec §5.5). */
    protected function normalizeValue(mixed $value): mixed
    {
        $value = is_array($value) ? $value : [];

        return array_values(array_intersect($this->names(), $value));
    }

    public function toSchema(?Model $record = null): array
    {
        $locked = $this->locked();

        return parent::toSchema($record) + ['catalog' => $this->catalogArray()] + ($locked !== [] ? ['locked' => $locked] : []);
    }
}
