<?php

namespace Brume\Menu;

use Brume\Facades\Brume;
use Brume\Models\MenuItem;
use Brume\Permissions\Permissions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;

/**
 * Turns the `brume_menu` rows into the MenuItem[] shape of @brume-ui/brume-schema for one user. Rows are read once per request
 * (the binding is scoped; `flush()` after the editor saves). Inconsistent rows never break the menu: an orphan, or a child of
 * a page or link, shows as a root; a group inside a group shows as a root; rows on a parent cycle (and what hangs below them)
 * are left out.
 */
final class MenuBuilder
{
    /** @var Collection<int, MenuItem>|null */
    private ?Collection $rows = null;

    public function __construct(private Permissions $permissions, private MenuPages $pages) {}

    /**
     * @return list<array{title: string, icon?: string, url?: string, children?: list<array<string, mixed>>}>
     */
    public function itemsFor(?Authenticatable $user): array
    {
        if ($user === null) {
            return [];
        }

        $rows = $this->rows();
        $children = [];
        $roots = [];
        foreach ($rows as $row) {
            if ($this->onCycle($row, $rows)) {
                continue;
            }
            $parent = $row->parent_id === null ? null : $rows->get($row->parent_id);
            if ($parent !== null && $parent->type === 'group' && $row->type !== 'group') {
                $children[$parent->id][] = $row;
            } else {
                $roots[] = $row;
            }
        }

        usort($roots, fn (MenuItem $a, MenuItem $b) => $this->compare($a, $b));

        $items = [];
        foreach ($roots as $root) {
            $item = $this->build($root, $children[$root->id] ?? [], $user);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** Whether the table has any row: an empty table means the menu was never imported, and the config menu is shown instead. */
    public function hasRows(): bool
    {
        return $this->rows()->isNotEmpty();
    }

    /** Forget the rows read so far, e.g. after the editor saved in this request. */
    public function flush(): void
    {
        $this->rows = null;
    }

    /** @return Collection<int, MenuItem> keyed by id */
    private function rows(): Collection
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $connection = (new MenuItem)->getConnection();
        $order = $connection->getQueryGrammar()->wrap('order');
        $read = fn () => MenuItem::query()
            ->orderBy('parent_id')
            ->orderByRaw($order.' is null')
            ->orderBy('order')
            ->orderBy('id')
            ->get()
            ->keyBy('id');

        // The caller falls back to the config menu when the table is absent. Keep a failed
        // lookup from aborting the surrounding PostgreSQL transaction before that fallback.
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() === 0) {
            return $this->rows = $read();
        }

        // A read must not trigger the host's TransactionBeginning listeners. Use a local
        // PostgreSQL savepoint without entering a new Laravel transaction level.
        $pdo = $connection->getPdo();
        $pdo->exec('SAVEPOINT brume_menu_read');
        try {
            return $this->rows = $read();
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT brume_menu_read');
            throw $e;
        } finally {
            $pdo->exec('RELEASE SAVEPOINT brume_menu_read');
        }
    }

    /** Whether following parent_id from $row loops (including a row that is its own parent) or runs into a loop. */
    private function onCycle(MenuItem $row, Collection $rows): bool
    {
        $seen = [$row->id => true];
        $current = $row;
        while ($current->parent_id !== null && ($parent = $rows->get($current->parent_id)) !== null) {
            if (isset($seen[$parent->id])) {
                return true;
            }
            $seen[$parent->id] = true;
            $current = $parent;
        }

        return false;
    }

    private function compare(MenuItem $a, MenuItem $b): int
    {
        return [$a->order === null, $a->order, $a->id] <=> [$b->order === null, $b->order, $b->id];
    }

    /**
     * @param  list<MenuItem>  $children
     * @return array<string, mixed>|null
     */
    private function build(MenuItem $row, array $children, Authenticatable $user): ?array
    {
        if (! $row->enabled) {
            return null;
        }

        $item = ['title' => $this->title($row->title)];
        if ($row->icon !== null && $row->icon !== '') {
            $item['icon'] = $row->icon;
        }

        if ($row->type === 'group') {
            $built = [];
            foreach ($children as $child) {
                $childItem = $this->build($child, [], $user);
                if ($childItem !== null) {
                    $built[] = $childItem;
                }
            }

            return $built === [] ? null : [...$item, 'children' => $built];
        }

        $url = $this->url($row, $user);

        return $url === null ? null : [...$item, 'url' => $url];
    }

    /**
     * The prefixed url of a page or link the user may see, else null. A page needs `<key>.view` and whatever brume.authorize
     * checks on its route; a relative link needs that too (plus its permission, if any); an absolute link only its permission.
     * A stored link the editor would refuse (`javascript:`, `//host`, ...) is never shown.
     */
    private function url(MenuItem $row, Authenticatable $user): ?string
    {
        if ($row->type === 'page') {
            $url = $this->pages->url((string) $row->target);

            return $url !== null && $this->permissions->allows($user, $row->target.'.view') && $this->permissions->opens($user, $url) ? $url : null;
        }

        if ($row->type !== 'link' || $row->target === null || ! MenuItem::isSafeUrl($row->target)) {
            return null;
        }

        $absolute = ! str_starts_with($row->target, '/');
        $url = $absolute ? $row->target : Brume::url($row->target);

        if ($row->permission !== null && $row->permission !== '' && ! $this->permissions->allows($user, $row->permission)) {
            return null;
        }

        return $absolute || $this->permissions->opens($user, $url) ? $url : null;
    }

    private function title(string $title): string
    {
        $translated = __($title);

        return is_string($translated) ? $translated : $title;
    }
}
