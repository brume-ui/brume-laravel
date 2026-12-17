<?php

namespace Brume\Form\Fields;

use Brume\Form\Structural;
use Brume\Form\TreeModel;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * A checkbox tree over a flat depth-first list of nodes. The value is the list of checked node
 * ids (strings), stored as a JSON list in the field's mode: `leaves` (default) keeps leaf ids only,
 * `all` also keeps every fully checked parent, `independent` exactly what is checked.
 */
class Tree extends Field
{
    protected array $schema = ['mode' => 'leaves', 'expanded' => true];

    protected array|Closure $rows = [];

    protected array $columns = ['id' => 'id', 'title' => 'name', 'parent' => 'parent_id', 'disabled' => null];

    protected string|int|null $rootParentId = 0;

    /** Built and validated once, on first use, so the order of the setters does not matter. */
    protected ?array $options = null;

    public function type(): string
    {
        return 'tree';
    }

    /** The schema has no text length for a tree. */
    public function minLength(int $length): static
    {
        throw new InvalidArgumentException('A tree has no minimum length.');
    }

    public function maxLength(int $length): static
    {
        throw new InvalidArgumentException('A tree has no maximum length.');
    }

    /** Rows with an id, a title and a parent: arrays or models; a closure is resolved once, lazily. */
    public function nodes(iterable|Closure $rows): static
    {
        // Materialised once: a generator is read a single time, a lazy collection queried once.
        $this->rows = $rows instanceof Closure ? $rows : iterator_to_array($rows, false);
        $this->options = null;

        return $this;
    }

    public function idColumn(string $column = 'id'): static
    {
        return $this->column('id', $column);
    }

    public function titleColumn(string $column = 'name'): static
    {
        return $this->column('title', $column);
    }

    public function parentColumn(string $column = 'parent_id'): static
    {
        return $this->column('parent', $column);
    }

    /** A column whose truthy value disables that node (and, in leaves and all, everything below it). */
    public function disabledColumn(?string $column = 'disabled'): static
    {
        return $this->column('disabled', $column);
    }

    /** Rows whose parent is this id, empty or unknown are roots. */
    public function rootParentId(string|int|null $id = 0): static
    {
        $this->rootParentId = $id;
        $this->options = null;

        return $this;
    }

    public function dialog(bool $on = true): static
    {
        $this->schema['dialog'] = $on;

        return $this;
    }

    public function searchable(bool $on = true): static
    {
        $this->schema['searchable'] = $on;

        return $this;
    }

    /** A same-origin, authenticated endpoint returning the complete scoped option list. */
    public function remoteTree(string $url): static
    {
        if (! preg_match('~^/[a-zA-Z0-9_./-]+$~D', $url) || str_starts_with($url, '//')) {
            throw new InvalidArgumentException('Expected a local tree path.');
        }
        $this->schema['treeUrl'] = $url;

        return $this->dialog();
    }

    public function treeOptions(): array
    {
        return ['options' => $this->options()];
    }

    /** Page whole root branches so checked parents always represent a complete subtree. */
    public function searchTree(string $query = '', int $page = 1, int $perPage = 20): array
    {
        $branches = [];
        foreach ($this->options() as $option) {
            if ($option['depth'] === 0) {
                $branches[] = [];
            }
            $branches[array_key_last($branches)][] = $option;
        }
        $query = trim($query);
        if ($query !== '') {
            $branches = array_values(array_filter($branches, static function ($branch) use ($query) {
                foreach ($branch as $node) {
                    if (mb_stripos($node['label'], $query) !== false) {
                        return true;
                    }
                }

                return false;
            }));
        }
        $page = max(1, min(2000, $page));
        $perPage = max(1, min(100, $perPage));

        return [
            'options' => array_merge(...array_slice($branches, ($page - 1) * $perPage, $perPage)),
            'hasMore' => count($branches) > $page * $perPage,
        ];
    }

    public function expand(bool $expanded = true): static
    {
        $this->schema['expanded'] = $expanded;

        return $this;
    }

    /** Parents are stored too once all their leaves are checked. */
    public function withParents(): static
    {
        $this->schema['mode'] = 'all';

        return $this;
    }

    /** Checking a node never changes its parents or children. */
    public function independent(): static
    {
        $this->schema['mode'] = 'independent';

        return $this;
    }

    private function column(string $key, ?string $column): static
    {
        if ($column !== null && ! preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $column)) {
            throw new InvalidArgumentException('Tree columns must be attribute names.');
        }
        $this->columns[$key] = $column;
        $this->options = null;

        return $this;
    }

    /** @return list<array{value: string, label: string, depth: int, disabled?: true}> */
    private function options(): array
    {
        return $this->options ??= TreeModel::fromRows(
            $this->rows instanceof Closure ? ($this->rows)() : $this->rows,
            $this->columns['id'], $this->columns['title'], $this->columns['parent'], $this->rootParentId, $this->columns['disabled'],
        );
    }

    public function settings(): array
    {
        return ['options' => $this->options()] + parent::settings();
    }

    public function toSchema(?Model $record = null): array
    {
        $schema = parent::toSchema($record);
        $schema['options'] = isset($this->schema['treeUrl']) ? [] : $this->options();

        return $schema;
    }

    /** Only `required` is a Laravel rule; unknown ids are refused by Structural. */
    public function impliedRules(): array
    {
        return [...($this->schema['required'] ?? false) ? ['required'] : [], 'array', 'list'];
    }

    public function isLong(): bool
    {
        return true;
    }

    /** Canonical ids; an id that is not a node stays in, so that the write is refused with a 422. */
    public function normalizeBlank(mixed $input): mixed
    {
        if ($input === null || ! Structural::hasShape('tree', $input) || TreeModel::unknown($this->options(), $input) !== []) {
            return $input;
        }

        return Structural::normalize('tree', $input, $this->settings());
    }

    public function fill(Model $record, mixed $value): void
    {
        parent::fill($record, is_array($value) ? Structural::normalize('tree', array_values($value), $this->settings()) : []);
    }

    /** The stored ids in the field's mode: a list, a JSON string or Dcat's comma-joined string. */
    protected function normalizeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value);
            // Only Dcat's comma-joined pieces are trimmed; entries of a list stay exact.
            $value = is_array($decoded) ? $decoded : array_map(self::jsTrim(...), explode(',', $value));
        }
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        $ids = [];
        foreach (is_array($value) ? $value : [] as $id) {
            if (is_string($id) || is_int($id)) {
                $ids[] = (string) $id;
            }
        }

        return TreeModel::canonical($this->options(), array_values(array_filter($ids, fn ($id) => $id !== '')), $this->schema['mode']);
    }
}
