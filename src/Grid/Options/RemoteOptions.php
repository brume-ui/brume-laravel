<?php

namespace Brume\Grid\Options;

use Brume\Grid\Query\Like;
use Brume\Grid\RowLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Options a remote select loads page by page from a model: GET endpoints.options/{source}
 * ?q=&page=&per_page= answers an OptionsResponse, and ?value[]= turns chosen values back into
 * their labels.
 *
 * The options come from the query given, not from the grid's: on a grid limited to one shop, pass
 * a Builder limited the same way (Customer::where('shop_id', $shop->id)), or every shop's rows are
 * offered.
 */
final class RemoteOptions
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 50;

    /** value[] resolves at most this many values; the rest are left out. */
    public const MAX_VALUES = 100;

    /**
     * @param  list<string>  $searchColumns
     */
    public function __construct(
        protected Builder $query,
        protected string $labelColumn,
        protected string $valueColumn,
        protected array $searchColumns,
    ) {}

    /**
     * @param  class-string<Model>|Builder  $model
     * @param  list<string>  $searchColumns  defaults to the label column
     */
    public static function make(string|Builder $model, string $labelColumn, ?string $valueColumn = null, array $searchColumns = []): self
    {
        $query = is_string($model) ? $model::query() : $model;

        if (str_contains($labelColumn, '.') || str_contains($valueColumn ?? '', '.')) {
            throw new InvalidArgumentException('Label and value must be local attributes.');
        }

        $options = new self(
            $query,
            $labelColumn,
            $valueColumn ?? $query->getModel()->getKeyName(),
            $searchColumns === [] ? [$labelColumn] : array_values($searchColumns),
        );
        $options->assertVisible();

        return $options;
    }

    /**
     * The label and value reach the page, and a search column answers whether a value matches, so
     * none of them may be an attribute the model hides ($hidden, or left out of $visible), as the
     * list's columns and export refuse them too.
     */
    protected function assertVisible(): void
    {
        foreach (array_unique([$this->labelColumn, $this->valueColumn, ...$this->searchColumns]) as $column) {
            $model = $this->query->getModel();
            $parts = explode('.', $column);
            foreach ($parts as $index => $part) {
                if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $part) ||
                    in_array($part, $model->getHidden(), true) ||
                    ($model->getVisible() !== [] && ! in_array($part, $model->getVisible(), true))) {
                    throw new InvalidArgumentException('遠端選項的「'.$column.'」在模型的 $hidden 裡或不可見。');
                }
                if ($index < count($parts) - 1) {
                    if (! method_exists($model, $part) ||
                        ! ($relation = $model->{$part}()) instanceof Relation ||
                        $relation instanceof MorphTo) {
                        throw new InvalidArgumentException("Invalid relation: {$column}");
                    }
                    $model = $relation->getRelated();
                }
            }
        }
    }

    /**
     * An OptionsResponse. Invalid paging falls back to the defaults; per_page is capped at 50.
     *
     * @return array{data: list<array{value: string, label: string}>, pagination: array{page: int, perPage: int, hasMore: bool}}
     */
    public function respond(Request $request): array
    {
        if ($request->query->has('value')) {
            $values = self::strings($request->query('value'));
            $labels = $this->labels($values);

            return [
                // In the order asked for; values that no longer exist are left out.
                'data' => array_values(array_map(
                    fn (string $value) => ['value' => $value, 'label' => $labels[$value]],
                    array_filter($values, fn (string $value) => isset($labels[$value])),
                )),
                'pagination' => ['page' => 1, 'perPage' => max(1, count($values)), 'hasMore' => false],
            ];
        }

        $page = self::positive($request->query('page'), 1, 999_999);
        $perPage = self::positive($request->query('per_page'), self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE);
        $q = is_string($request->query('q')) ? Str::trim($request->query('q')) : '';

        $query = clone $this->query;

        if ($q !== '') {
            $query->where(function (Builder $search) use ($q) {
                foreach ($this->searchColumns as $column) {
                    if (str_contains($column, '.')) {
                        $search->orWhereHas(Str::beforeLast($column, '.'), static function (Builder $related) use ($column, $q) {
                            Like::contains($related, $related->qualifyColumn(Str::afterLast($column, '.')), $q);
                        });

                        continue;
                    }
                    Like::contains($search, $search->qualifyColumn($column), $q, boolean: 'or');
                }
            });
        }

        // One extra row tells whether another page follows, without counting.
        $rows = $query
            ->orderBy($query->qualifyColumn($this->labelColumn))
            ->orderBy($query->getModel()->getQualifiedKeyName())
            ->offset(($page - 1) * $perPage)
            ->limit($perPage + 1)
            ->get();

        return [
            'data' => $rows->take($perPage)->map(fn (Model $row) => $this->option($row))->values()->all(),
            'pagination' => ['page' => $page, 'perPage' => $perPage, 'hasMore' => $rows->count() > $perPage],
        ];
    }

    /**
     * The labels of $values in one query, keyed by value.
     *
     * @param  list<string>  $values
     * @return array<string, string>
     */
    public function labels(array $values): array
    {
        if ($values === []) {
            return [];
        }

        $query = clone $this->query;

        $model = $query->getModel();
        if ($this->valueColumn === $model->getKeyName() && in_array($model->getKeyType(), ['int', 'integer'], true)) {
            // A stale label can be arbitrary text. Do not bind it to an integer column or
            // let a permissive driver coerce a string such as "1foo" to a different key.
            $lookup = new RowLookup($query);
            $ids = array_filter(array_map($lookup->normalizeId(...), $values), fn ($id) => $id !== null);
            if ($ids === []) {
                return [];
            }
            $query->whereKey($ids);
        } else {
            $query->whereIn($query->qualifyColumn($this->valueColumn), $values);
        }

        return $query->get()
            ->mapWithKeys(fn (Model $row) => [(string) data_get($row, $this->valueColumn) => (string) data_get($row, $this->labelColumn)])
            ->all();
    }

    /**
     * @return array{value: string, label: string}
     */
    protected function option(Model $row): array
    {
        return ['value' => (string) data_get($row, $this->valueColumn), 'label' => (string) data_get($row, $this->labelColumn)];
    }

    protected static function positive(mixed $value, int $default, int $max): int
    {
        if (! is_string($value) || ! preg_match('/^[1-9][0-9]{0,8}$/', $value)) {
            return $default;
        }

        return min((int) $value, $max);
    }

    /**
     * value[]=a&value[]=b, or a single value=a; at most MAX_VALUES of them.
     *
     * @return list<string>
     */
    protected static function strings(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        $values = array_values(array_unique(array_filter($values, fn ($v) => is_string($v) && $v !== '')));

        return array_slice($values, 0, self::MAX_VALUES);
    }
}
