<?php

namespace Brume\Admin;

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Grid\Actions\DeleteAction;
use Brume\Grid\Grid;
use Brume\Permissions\Permissions;
use Brume\Resource\Resource;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * 角色 (`brume.roles`, routes brume.auth.roles.*), spec §5.7. The permission matrix locks the names
 * the editor lacks and keeps them as they were on save; a non-super editor cannot edit a role they
 * belong to (no edit link, 403 on a direct request). A role in use can be deleted: the confirm names
 * how many admins have it, and they simply lose it.
 */
class RoleResource extends Resource
{
    protected string $name = '角色';

    protected bool $deletable = false;

    /** Also sets the translated name: the controller instance outlives one request and one locale. */
    protected function query(): Builder
    {
        $this->name = __('brume::admin.roles.name');
        $this->model = config('brume.auth.role_model');

        return $this->model::query()->withCount('users');
    }

    protected function grid(Grid $grid): void
    {
        $catalog = Brume::permissions();

        $grid->column('name', __('brume::admin.roles.role_name'))->primary();
        $grid->column('slug', __('brume::admin.roles.slug'));
        $grid->column('users_count', __('brume::admin.roles.members'))->numeric();
        // Names the catalog no longer has grant nothing, so they are not counted (spec §5.5).
        $grid->column('permissions_count', __('brume::admin.roles.permissions_count'))->numeric()
            ->display(fn (mixed $value, Model $role) => count(array_filter($role->permissions(), $catalog->has(...))));

        // The confirm text cannot read the row, so there is one delete action per member count on
        // the list, each offered on the rows with that count (only one per row).
        $counts = $this->query()->get()->map(fn (Model $role) => (int) $role->getAttribute('users_count'))->unique()->sort()->values();
        $grid->rowActions(...$counts->map(fn (int $count) => DeleteAction::make($count === 0 ? DeleteAction::KEY : DeleteAction::KEY.'-'.$count, __('brume::grid.delete.label'))
            ->icon('trash-2')->danger()
            ->confirm(
                __('brume::admin.roles.delete.confirm'),
                $count === 0 ? __('brume::admin.roles.delete.unused') : trans_choice('brume::admin.roles.delete.in_use', $count, ['count' => $count]),
                __('brume::grid.delete.label'),
            )
            ->visible(fn (Model $role) => (int) $role->getAttribute('users_count') === $count))->all());
        $grid->batchActions(DeleteAction::make(DeleteAction::KEY, __('brume::grid.delete.label'))->icon('trash-2')->danger()->confirm(
            __('brume::admin.roles.delete.batch_confirm'),
            __('brume::admin.roles.delete.batch_description'),
            __('brume::grid.delete.confirm_batch_label'),
        ));
    }

    protected function form(Form $form): void
    {
        $form->text('name', __('brume::admin.roles.role_name'))->required()->maxLength(191);
        $form->text('slug', __('brume::admin.roles.slug'))->required()->maxLength(191)
            ->pattern('^[a-z0-9][a-z0-9_-]*$')->unique()->help(__('brume::admin.roles.slug_help'));
        // Read and saved by the closures below; the attribute keeps the form off Role::permissions().
        $matrix = $form->permissions('permissions', __('brume::admin.roles.permissions'))
            ->attribute('permission_names')
            ->value(fn (Model $role) => $role->permissions());

        $pending = null;
        $form->saving(function (Model $role, array &$values) use ($matrix, &$pending) {
            if (array_key_exists('permissions', $values)) {
                $pending = $matrix->resolve(array_values((array) ($values['permissions'] ?? [])), $role->exists ? $role->permissions() : []);
                unset($values['permissions']);
            }
        });
        $form->saved(function (Model $role) use (&$pending) {
            if ($pending !== null) {
                $role->syncPermissions($pending);
                app(Permissions::class)->flush();
            }
        });
    }

    /** A non-super editor may not edit a role they belong to (spec §5.7): they could grant themselves more. */
    protected function editableRows(Request $request): ?Closure
    {
        $checks = app(Permissions::class);
        $editor = $checks->user();
        if ($editor !== null && $checks->isSuper($editor)) {
            return null;
        }
        $own = $editor === null ? [] : (new (config('brume.auth.role_model')))->getConnection()
            ->table('brume_role_user')->where('user_id', $editor->getAuthIdentifier())
            ->pluck('role_id')->map(fn ($id) => (string) $id)->all();

        return fn (Model $role) => $editor !== null && ! in_array((string) $role->getKey(), $own, true);
    }
}
