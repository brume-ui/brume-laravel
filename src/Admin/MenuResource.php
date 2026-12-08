<?php

namespace Brume\Admin;

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\DeleteAction;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Menu\MenuBuilder;
use Brume\Menu\MenuPages;
use Brume\Models\MenuItem;
use Brume\Resource\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * 選單 (`brume.menu`, routes brume.auth.menu.*), spec §6: the stored menu on the drag tree. Two levels, as the AppShell renders
 * them: a group is only ever a root; a page or link is a root or a child of a root group. The rule holds on form save, on drag
 * (orderSaved() rolls the move back) and on delete (only an item without children). A page that no longer has a listed page shows
 * 頁面不存在 and can be pointed at another one. The type is chosen on create only: a group with children turned into a page would
 * orphan them.
 */
class MenuResource extends Resource
{
    protected string $name = '選單';

    protected bool $deletable = false;

    /** Only http://, https:// or a single leading slash; no whitespace or control characters (browsers drop some, which could turn "/\t/x" into "//x"). */
    public const URL_PATTERN = '^(?:[Hh][Tt][Tt][Pp][Ss]?://[^\s\x00-\x1F\x7F]+|/(?![/\\\\])[^\s\x00-\x1F\x7F]*)$';

    /** Also sets the translated name: the controller instance outlives one request and one locale. */
    protected function query(): Builder
    {
        $this->name = __('brume::admin.menu.name');
        $this->model = MenuItem::class;

        return MenuItem::query();
    }

    protected function grid(Grid $grid): void
    {
        $pages = app(MenuPages::class)->options();
        $permissions = $this->permissionOptions();
        $types = $this->typeOptions();
        $missing = __('brume::admin.menu.missing_page');
        $disabled = __('brume::admin.menu.disabled');
        // Read once per request: the delete action's visible() is checked again, from a fresh grid, when it runs.
        $parents = MenuItem::query()->whereNotNull('parent_id')->distinct()->pluck('parent_id')
            ->mapWithKeys(fn ($id) => [(string) $id => true])->all();

        $grid->column('title', __('brume::admin.menu.title'))->primary()
            ->display(fn (mixed $title) => self::translated((string) $title));
        $grid->column('enabled', __('brume::admin.menu.status'))
            ->display(fn (mixed $enabled) => $enabled ? null : $disabled)
            ->label([$disabled => [$disabled, 'danger']]);
        $grid->column('type', __('brume::admin.menu.type'))
            ->display(fn (mixed $type) => $types[$type] ?? $type);
        $grid->column('target', __('brume::admin.menu.target'))
            ->display(fn (mixed $target, MenuItem $item) => match ($item->type) {
                'page' => $pages[$target] ?? $missing,
                'link' => $target,
                default => null,
            })
            ->label([$missing => [$missing, 'danger']]);
        $grid->column('permission', __('brume::admin.menu.permission'))
            ->display(fn (mixed $name) => $name === null || $name === '' ? null : ($permissions[$name] ?? $name));
        $grid->column('icon', __('brume::admin.menu.icon'));

        $grid->treeView(maxDepth: 2, addChild: fn (MenuItem $item) => $item->type === 'group');
        $grid->orderSaved(function (array $changedIds) {
            $this->assertStructure($changedIds);
            app(MenuBuilder::class)->flush();
        });

        $grid->rowActions(
            Action::make('disable', __('brume::admin.menu.disable.label'))->icon('ban')->danger()
                ->confirm(__('brume::admin.menu.disable.confirm'), __('brume::admin.menu.disable.description'))
                ->visible(fn (MenuItem $item) => $item->enabled)
                ->handle(fn (Collection $items) => $this->toggle($items->first(), false)),
            Action::make('enable', __('brume::admin.menu.enable.label'))->icon('circle-check')
                ->confirm(__('brume::admin.menu.enable.confirm'))
                ->visible(fn (MenuItem $item) => ! $item->enabled)
                ->handle(fn (Collection $items) => $this->toggle($items->first(), true)),
            // Only a leaf: deleting a group would leave its children as orphans. The runner checks visible() again.
            DeleteAction::forRow()->visible(fn (MenuItem $item) => ! isset($parents[(string) $item->getKey()])),
        );
    }

    protected function form(Form $form): void
    {
        /** @var MenuItem|null $record */
        $record = $form->record();

        $pages = app(MenuPages::class)->options();
        if ($record?->type === 'page' && $record->target !== null && ! isset($pages[$record->target])) {
            // Kept so the item still opens and saves; pick another page to retarget it.
            $pages[$record->target] = __('brume::admin.menu.missing_page');
        }
        $permissions = $this->permissionOptions();
        if ($record?->type === 'link' && $record->permission !== null && $record->permission !== '' && ! isset($permissions[$record->permission])) {
            $permissions[$record->permission] = $record->permission;
        }
        $parents = MenuItem::query()->where('type', 'group')->whereNull('parent_id')
            ->when($record, fn (Builder $query, MenuItem $item) => $query->whereKeyNot($item->getKey()))
            ->orderByRaw($this->wrapped('order').' is null')->orderBy('order')->orderBy('id')->get()
            ->mapWithKeys(fn (MenuItem $group) => [$group->getKey() => self::translated($group->title)])->all();
        if ($record !== null && $record->type !== 'group' && $record->parent_id !== null && ! isset($parents[$record->parent_id])) {
            // Hand-edited data (an orphan, a child of a page or of a nested group): offered so the form opens with it, then
            // refused on save with a message that says to pick another parent.
            $parents[$record->parent_id] = __('brume::admin.menu.invalid_parent');
        }

        // On edit the stored type stays: readOnly() makes the save use it, whatever is submitted.
        $type = $form->radio('type', __('brume::admin.menu.type'))->options($this->typeOptions())->default('page')->required()
            ->readOnly(fn (?Model $item) => $item !== null && $item->exists);
        $form->text('title', __('brume::admin.menu.title'))->required()->maxLength(191)
            ->value(fn (MenuItem $item) => self::translated($item->title));
        $form->icon('icon', __('brume::admin.menu.icon'));

        $type->when('page', function (Form $form) use ($pages) {
            $form->select('page', __('brume::admin.menu.page'))->options($pages)->searchable()->required()
                ->value(fn (MenuItem $item) => $item->type === 'page' ? $item->target : null)
                ->saveUsing(function (MenuItem $item, mixed $value) {
                    if ($item->type === 'page') {
                        $item->target = $value;
                    }
                });
        });
        $type->when('link', function (Form $form) use ($permissions) {
            $form->text('target', __('brume::admin.menu.url'))->required()->maxLength(2048)
                ->pattern(self::URL_PATTERN, __('brume::admin.menu.errors.url'))->help(__('brume::admin.menu.url_help'))
                ->value(fn (MenuItem $item) => $item->type === 'link' ? $item->target : null)
                ->saveUsing(function (MenuItem $item, mixed $value) {
                    if ($item->type === 'link') {
                        $item->target = $value;
                    }
                });
            $form->select('permission', __('brume::admin.menu.permission'))->options($permissions)->searchable()->clearable()
                ->help(__('brume::admin.menu.permission_help'))
                ->value(fn (MenuItem $item) => $item->type === 'link' ? $item->permission : null)
                ->saveUsing(fn (MenuItem $item, mixed $value) => $item->permission = $item->type === 'link' && $value !== '' ? $value : null);
        });
        $type->when('in', ['page', 'link'], function (Form $form) use ($parents) {
            $form->select('parent_id', __('brume::admin.menu.parent'))->options($parents)->clearable()
                ->placeholder(__('brume::admin.menu.root'))
                ->saveUsing(fn (MenuItem $item, mixed $value) => $item->parent_id = $item->type === 'group' || $value === null || $value === '' ? null : (int) $value);
        });
        $form->switch('enabled', __('brume::admin.menu.enabled'))->default(true);

        $form->saving(function (MenuItem $item, array &$values) {
            $creating = ! $item->exists;
            $type = $creating ? (string) ($values['type'] ?? 'page') : $item->type;
            // Set before the fields write: their writers read it.
            $item->type = $type;

            // A title left as shown keeps its stored translation key, so it keeps following the locale.
            if (! $creating && isset($values['title']) && $values['title'] === self::translated((string) $item->getOriginal('title'))) {
                $values['title'] = $item->getOriginal('title');
            }

            $parent = null;
            if ($type !== 'group') {
                $submitted = array_key_exists('parent_id', $values) ? $values['parent_id'] : $item->getOriginal('parent_id');
                $parent = $submitted === null || $submitted === '' ? null : (int) $submitted;
                if ($parent !== null && ! MenuItem::query()->whereKey($parent)->where('type', 'group')->whereNull('parent_id')->lockForUpdate()->exists()) {
                    $kept = ! $creating && $parent === $item->getOriginal('parent_id');

                    throw ValidationException::withMessages(['parent_id' => __($kept ? 'brume::admin.menu.errors.stale_parent' : 'brume::admin.menu.errors.parent')]);
                }
            }
            if ($type !== 'link') {
                $item->permission = null;
            }
            if ($type === 'group') {
                $item->target = null;
            }

            if ($creating || $item->getOriginal('parent_id') !== $parent) {
                $item->order = $this->nextOrder($parent, $item);
            }
            $item->parent_id = $parent;
        });
        $form->saved(fn () => app(MenuBuilder::class)->flush());
    }

    /**
     * The two-level rule over the whole table, after a drag (inside its transaction): a group has no parent, a page or link sits
     * at the root or under a group. A parent that is not in the table is an orphan the menu shows as a root, so it passes. The
     * moved rows are checked first, so the message names the row that was dragged.
     *
     * @param  list<int|string>  $changedIds
     *
     * @throws ValidationException rolls the move back; the list shows the message
     */
    protected function assertStructure(array $changedIds): void
    {
        $rows = MenuItem::query()->get(['id', 'parent_id', 'type', 'title'])->keyBy('id');
        $changed = array_map('strval', $changedIds);
        $ordered = $rows->sortBy(fn (MenuItem $row) => in_array((string) $row->id, $changed, true) ? 0 : 1, SORT_REGULAR);

        foreach ($ordered as $row) {
            if ($row->parent_id === null || ! $rows->has($row->parent_id)) {
                continue;
            }
            if ($row->type === 'group') {
                throw ValidationException::withMessages(['parent' => __('brume::admin.menu.errors.group_parent', ['title' => self::translated($row->title)])]);
            }
            if ($rows[$row->parent_id]->type !== 'group') {
                throw ValidationException::withMessages(['parent' => __('brume::admin.menu.errors.item_parent', ['title' => self::translated($row->title)])]);
            }
        }
    }

    /** Last among the siblings under $parent: after the largest order, or unnumbered (sorted last by id) when a sibling is. */
    protected function nextOrder(?int $parent, MenuItem $item): ?int
    {
        $siblings = MenuItem::query()->where('parent_id', $parent)->when($item->exists, fn (Builder $query) => $query->whereKeyNot($item->getKey()));
        if ((clone $siblings)->whereNull('order')->exists()) {
            return null;
        }

        return (int) (clone $siblings)->max('order') + 1;
    }

    protected function toggle(MenuItem $item, bool $enabled): Feedback
    {
        $item->forceFill(['enabled' => $enabled])->save();
        app(MenuBuilder::class)->flush();

        return Feedback::toast('success', __($enabled ? 'brume::admin.menu.enable.done' : 'brume::admin.menu.disable.done', ['title' => self::translated($item->title)]))->refresh();
    }

    /** @return array<string, string> */
    protected function typeOptions(): array
    {
        return array_combine(MenuItem::TYPES, array_map(fn (string $type) => __('brume::admin.menu.types.'.$type), MenuItem::TYPES));
    }

    /**
     * Every catalog permission name => 「資源 · 功能」, in matrix order.
     *
     * @return array<string, string>
     */
    protected function permissionOptions(): array
    {
        $options = [];
        foreach (Brume::permissions()->toArray()['resources'] as $resource) {
            foreach ($resource['abilities'] as $ability) {
                $label = $ability['label'] ?? __('brume::admin.menu.abilities.'.$ability['key']);
                $options[$resource['key'].'.'.$ability['key']] = $resource['label'].' · '.$label;
            }
        }

        return $options;
    }

    /** A stored title in the current locale: a translation key reads as its text, anything else as it is. */
    protected static function translated(string $title): string
    {
        $translated = __($title);

        return is_string($translated) ? $translated : $title;
    }

    protected function wrapped(string $column): string
    {
        return (new MenuItem)->getConnection()->getQueryGrammar()->wrap($column);
    }
}
