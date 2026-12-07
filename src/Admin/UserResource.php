<?php

namespace Brume\Admin;

use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Permissions\Permissions;
use Brume\Resource\Resource;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * 管理員 (`brume.users`, routes brume.auth.users.*), spec §5.7. Admins are disabled and enabled, never
 * deleted. A non-super editor cannot touch super admins, nor admins whose roles grant anything the
 * editor lacks (no edit link, no disable/enable, 403 on a direct request); never sees the super
 * switch; and assigns only roles whose permissions they all hold. Roles they may not assign stay on
 * the admin as they were.
 */
class UserResource extends Resource
{
    protected string $name = '管理員';

    protected bool $deletable = false;

    /** Also sets the translated name: the controller instance outlives one request and one locale. */
    protected function query(): Builder
    {
        $this->name = __('brume::admin.users.name');
        $this->model = config('brume.auth.model');

        return $this->model::query()->with('roles');
    }

    protected function grid(Grid $grid): void
    {
        $checks = app(Permissions::class);
        $editor = $checks->user();
        $manages = fn (Model $user) => $this->manages($editor, $user);

        $grid->quickSearch('username', 'name')->quickSearchPlaceholder(__('brume::admin.users.search'));

        $grid->column('username', __('brume::admin.users.username'))->primary();
        $grid->column('name', __('brume::admin.users.display_name'));
        $grid->column('roles', __('brume::admin.users.roles'))
            ->display(fn (?Collection $roles) => $roles?->pluck('name')->implode('、') ?: null);
        $grid->column('is_super', __('brume::admin.users.is_super'))
            ->display(fn (mixed $value) => $value ? __('brume::admin.users.yes') : __('brume::admin.users.no'))
            ->label([__('brume::admin.users.yes') => [__('brume::admin.users.yes'), 'accent'], __('brume::admin.users.no') => __('brume::admin.users.no')]);
        $grid->column('status', __('brume::admin.users.status'))
            ->display(fn (mixed $value, Model $user) => $checks->isDisabled($user) ? __('brume::admin.users.disabled') : __('brume::admin.users.enabled'))
            ->label([__('brume::admin.users.enabled') => [__('brume::admin.users.enabled'), 'success'], __('brume::admin.users.disabled') => [__('brume::admin.users.disabled'), 'danger']]);
        $grid->column('created_at', __('brume::admin.users.created_at'))
            ->display(fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i'));

        $roleModel = config('brume.auth.role_model');
        $roleOptions = $roleModel::query()->orderBy('name')->pluck('name', $this->roleKeyName())->all();
        if ($roleOptions !== []) {
            $grid->filters()->where('role', __('brume::admin.users.roles'), fn (Builder $query, mixed $value) => $query->whereHas('roles', fn (Builder $roles) => $roles->whereKey($value)))
                ->select($roleOptions);
        }

        $grid->rowActions(
            Action::make('disable', __('brume::admin.users.disable.label'))->icon('ban')->danger()
                ->confirm(__('brume::admin.users.disable.confirm'), __('brume::admin.users.disable.description'))
                ->visible(fn (Model $user) => ! $checks->isDisabled($user) && $manages($user))
                ->handle(fn (Collection $users) => $this->disable($users->first(), $editor)),
            Action::make('enable', __('brume::admin.users.enable.label'))->icon('circle-check')
                ->confirm(__('brume::admin.users.enable.confirm'))
                ->visible(fn (Model $user) => $checks->isDisabled($user) && $manages($user))
                ->handle(fn (Collection $users) => $this->enable($users->first())),
        );
    }

    protected function form(Form $form): void
    {
        $checks = app(Permissions::class);
        $editor = $checks->user();
        $super = $editor !== null && $checks->isSuper($editor);
        $assignable = $this->assignableRoles($editor);
        $creating = $form->record() === null;
        $keyName = $this->roleKeyName();

        $form->text('username', __('brume::admin.users.username'))->required()->maxLength(191)->unique();
        $form->text('name', __('brume::admin.users.display_name'))->required()->maxLength(191);
        $form->image('avatar', __('brume::admin.users.avatar'));
        $form->password('password', __('brume::admin.users.password'))->required($creating)
            // rules(), not minLength(): the password FieldDef has no minLength property; the client still gets the rule.
            ->rules(['min:8']);
        $roles = $form->multipleSelect('roles', __('brume::admin.users.roles'))
            ->options($assignable)
            // Only the roles this editor could assign are shown; the others are kept as they are on save.
            ->value(fn (Model $user) => array_values(array_intersect(
                $user->roles()->pluck($user->roles()->getRelated()->qualifyColumn($keyName))->map(fn ($id) => (string) $id)->all(),
                array_map('strval', array_keys($assignable)),
            )));
        if (! $super) {
            $roles->help(__('brume::admin.users.roles_help'));
        }
        if ($super) {
            $form->switch('is_super', __('brume::admin.users.is_super'))->default(false);
        }

        $pendingRoles = null;
        $form->saving(function (Model $user, array &$values) use ($checks, $editor, $super, $assignable, $keyName, &$pendingRoles) {
            if (! $super) {
                unset($values['is_super']);
            } elseif (array_key_exists('is_super', $values) && ! filter_var($values['is_super'], FILTER_VALIDATE_BOOL) && $user->exists && $checks->isSuper($user)) {
                if ($this->isSelf($editor, $user)) {
                    throw ValidationException::withMessages(['is_super' => __('brume::admin.users.errors.unsuper_self')]);
                }
                if (! $this->anotherActiveSuper($user)) {
                    throw ValidationException::withMessages(['is_super' => __('brume::admin.users.errors.last_super')]);
                }
            }

            if (array_key_exists('roles', $values)) {
                $allowed = array_map('strval', array_keys($assignable));
                $submitted = array_map('strval', (array) ($values['roles'] ?? []));
                $current = $user->exists
                    ? $user->roles()->pluck($user->roles()->getRelated()->qualifyColumn($keyName))->map(fn ($id) => (string) $id)->all()
                    : [];
                $pendingRoles = array_values(array_unique([...array_intersect($submitted, $allowed), ...array_diff($current, $allowed)]));
                unset($values['roles']);
            }
        });
        $form->saved(function (Model $user) use ($checks, &$pendingRoles) {
            if ($pendingRoles !== null) {
                $user->roles()->sync($pendingRoles);
                $checks->flush();
            }
        });
    }

    /** A non-super editor may not edit a super admin (spec §5.7). */
    protected function editableRows(Request $request): ?Closure
    {
        $checks = app(Permissions::class);
        $editor = $checks->user();

        return $editor !== null && $checks->isSuper($editor) ? null : fn (Model $user) => $this->manages($editor, $user);
    }

    /**
     * Whether $editor may edit, disable or enable $user (R7): a super admin anyone; anyone else only
     * a non-super admin whose roles grant nothing the editor lacks. Otherwise an editor could set a
     * broader admin's password and sign in as them. Every stored name counts, including names the
     * catalog no longer has (they would grant again if the ability came back).
     */
    protected function manages(?Authenticatable $editor, Model $user): bool
    {
        $checks = app(Permissions::class);
        if ($editor === null || $checks->isDisabled($editor)) {
            return false;
        }
        if ($checks->isSuper($editor)) {
            return true;
        }

        return ! $checks->isSuper($user)
            && $user instanceof Authenticatable
            && array_diff($checks->namesFor($user), $checks->namesFor($editor)) === [];
    }

    /**
     * The roles $editor may assign, key => name: every role for a super admin; for anyone else the
     * roles whose stored permission names (all of them, stale ones included) the editor all holds.
     *
     * @return array<int|string, string>
     */
    protected function assignableRoles(?Authenticatable $editor): array
    {
        $checks = app(Permissions::class);
        $roleModel = config('brume.auth.role_model');
        $roles = $roleModel::query()->orderBy('name')->get();

        if ($editor !== null && $checks->isSuper($editor)) {
            return $roles->pluck('name', $this->roleKeyName())->all();
        }
        if ($editor === null || $checks->isDisabled($editor)) {
            return [];
        }

        $own = $checks->namesFor($editor);

        return $roles
            ->filter(fn (Model $role) => array_diff($role->permissions(), $own) === [])
            ->pluck('name', $this->roleKeyName())
            ->all();
    }

    protected function disable(Model $user, ?Authenticatable $editor): Feedback
    {
        if ($this->isSelf($editor, $user)) {
            throw ValidationException::withMessages(['user' => __('brume::admin.users.errors.disable_self')]);
        }
        if (app(Permissions::class)->isSuper($user) && ! $this->anotherActiveSuper($user)) {
            throw ValidationException::withMessages(['user' => __('brume::admin.users.errors.last_super')]);
        }
        $user->forceFill(['disabled_at' => now()])->save();

        return Feedback::toast('success', __('brume::admin.users.disable.done', ['name' => $user->getAttribute('name')]))->refresh();
    }

    protected function enable(Model $user): Feedback
    {
        $user->forceFill(['disabled_at' => null])->save();

        return Feedback::toast('success', __('brume::admin.users.enable.done', ['name' => $user->getAttribute('name')]))->refresh();
    }

    /** Whether an active super admin other than $user exists; locks those rows so two saves cannot both remove the last. */
    protected function anotherActiveSuper(Model $user): bool
    {
        return $user->newQuery()->where('is_super', true)->whereNull('disabled_at')
            ->whereKeyNot($user->getKey())->lockForUpdate()->exists();
    }

    protected function isSelf(?Authenticatable $editor, Model $user): bool
    {
        return $editor !== null && (string) $editor->getAuthIdentifier() === (string) $user->getKey();
    }

    protected function roleKeyName(): string
    {
        $roleModel = config('brume.auth.role_model');

        return (new $roleModel)->getKeyName();
    }
}
