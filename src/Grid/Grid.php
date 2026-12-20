<?php

namespace Brume\Grid;

use Brume\Contracts\Renderable;
use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\AddChildAction;
use Brume\Grid\Actions\DeleteAction;
use Brume\Grid\Filters\Filters;
use Brume\Grid\Ordering\Tree;
use Brume\Grid\Query\Like;
use Brume\Http\Controllers\GridEndpointController;
use Brume\Page\PageContext;
use Brume\Permissions\Permissions;
use Brume\Support\AppProfile;
use Brume\Support\Href;
use Brume\Widgets\Button;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Modal;
use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

class Grid implements Renderable, Responsable
{
    public const DEFAULT_PER_PAGE_OPTIONS = [10, 20, 50, 100];

    protected string $title = '';

    protected ?string $description = null;

    protected ?string $id = null;

    protected int $perPage = 20;

    /** @var list<int> */
    protected array $perPageOptions = self::DEFAULT_PER_PAGE_OPTIONS;

    /** @var list<Column> */
    protected array $columns = [];

    /** @var list<string|Closure> */
    protected array $quickSearch = [];

    protected ?string $quickSearchPlaceholder = null;

    /** @var array{key: string, direction: 'asc'|'desc'}|null */
    protected ?array $defaultSort = null;

    /** @var array<string, mixed>|null */
    protected ?array $empty = null;

    protected ?Filters $filters = null;

    /** @var array{row: list<Action>, batch: list<Action>} the declared row and batch actions (the tool actions live in the toolbar) */
    protected array $actions = ['row' => [], 'batch' => []];

    /** @var list<Action|Button|Dropdown|Modal|DialogForm|DialogTable> tools(), in call order */
    protected array $toolbar = [];

    /** @var list<Action|Button|Modal|DialogForm|DialogTable> rowActions(), in call order */
    protected array $rowEntries = [];

    /** @var array<string, true> row tools whose bad URL was already report()ed by this grid, by key */
    protected array $reportedRowTools = [];

    protected ?array $resource = null;

    protected ?Closure $deleteForm = null;

    protected ?Closure $quickFields = null;

    protected ?string $quickLabel = null;

    public function quickCreate(Closure $fields, ?string $label = null): static
    {
        $this->quickFields = $fields;
        $this->quickLabel = $label;

        return $this;
    }

    public function quickForm(): ?Form
    {
        if ($this->quickFields === null) {
            return null;
        }
        $form = Form::make($this->rows()->query());
        if ($this->editUrl !== null) {
            $form->urls(fn (Model $record) => ['edit' => ($this->editUrl)($record)]);
        }
        ($this->quickFields)($form);
        $form->initialize();
        $form->plainFields();

        return $form;
    }

    protected function quickSchema(Request $request): array
    {
        $form = $this->quickForm();

        return ['label' => $this->quickLabel ?? __('brume::grid.quick_create'), 'fields' => array_map(fn ($field) => $field->toSchema(null), $form->plainFields()), 'submitUrl' => $this->endpointBase($request).'/quick-create'];
    }

    public function resource(array $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    public function deleteUsing(Closure $form): static
    {
        $this->deleteForm = $form;

        return $this;
    }

    protected bool $deletable = false;

    /** @var array<int, bool> by column object id: editable but not by this user (see locksEditor()) */
    protected array $lockedEditors = [];

    /** Whether rows carry _meta.editUrl for this user, once asked (see showsEditUrl()). */
    protected ?bool $editUrlShown = null;

    protected ?Closure $editUrl = null;

    protected bool $exportable = false;

    protected ?string $exportFilename = null;

    /** @var array{column: string, direction: 'asc'|'desc', label: ?string}|null */
    protected ?array $ordering = null;

    protected ?Closure $orderSaved = null;

    /** @var array{left: int, right: int}|null */
    protected ?array $fixedColumns = null;

    /** @var list<array{label: string, keys: list<string>}> */
    protected array $columnGroups = [];

    /** @var array{parent: string, maxDepth: ?int, root: int|string|null, addChild: bool|Closure}|null */
    protected ?array $tree = null;

    /** The tree of the grid's query, once built for this request (see tree()). */
    protected ?Tree $builtTree = null;

    /** @var array<string, true> lists already warned about (see endpoints()), by title */
    protected static array $warnedWithoutEndpoints = [];

    final public function __construct(protected Builder $query) {}

    /**
     * @param  class-string<Model>|Builder  $modelOrQuery
     */
    public static function make(string|Builder $modelOrQuery): static
    {
        return new static(is_string($modelOrQuery) ? $modelOrQuery::query() : $modelOrQuery);
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    /**
     * The key the frontend remembers per-grid choices under (hidden columns). Defaults to the
     * current route name, or the path when the route has none.
     */
    public function id(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    public function perPage(int $n): static
    {
        $this->perPage = max(1, $n);

        return $this;
    }

    /**
     * The 每頁 {n} 筆 choices; perPage() is always added to them.
     *
     * @param  list<int>  $options
     */
    public function perPageOptions(array $options): static
    {
        if ($options === [] || array_filter($options, fn ($n) => ! is_int($n) || $n < 1) !== []) {
            throw new InvalidArgumentException('perPageOptions() 需要一組正整數，例如 [10, 20, 50, 100]。');
        }

        $this->perPageOptions = array_values($options);

        return $this;
    }

    /**
     * Search these columns with ?q=: a case-insensitive "contains" on each, joined with OR.
     * 'relation.column' searches through the relation (whereHas); a closure receives
     * (Builder $query, string $term) and adds its own condition.
     */
    public function quickSearch(string|Closure ...$columns): static
    {
        if ($columns === []) {
            throw new InvalidArgumentException('quickSearch() 至少要指定一個欄位，例如 quickSearch(\'name\', \'email\')。');
        }

        $this->quickSearch = array_values($columns);

        return $this;
    }

    public function quickSearchPlaceholder(string $text): static
    {
        $this->quickSearchPlaceholder = $text;

        return $this;
    }

    /**
     * The order when the URL asks for none. It is applied on the server only and not reported in
     * page.query.sort, so the header's sort cycle can still get back to "unsorted".
     */
    public function defaultSort(string $key, string $direction = 'asc'): static
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("defaultSort() 的方向只能是 asc 或 desc，目前是「{$direction}」。");
        }

        $this->defaultSort = ['key' => $key, 'direction' => $direction];

        return $this;
    }

    /**
     * What the list says when it has no rows and no search or filter applies, with an optional link.
     */
    public function emptyState(string $title, string $description, ?string $actionLabel = null, ?string $actionUrl = null): static
    {
        if (($actionLabel === null) !== ($actionUrl === null)) {
            throw new InvalidArgumentException('emptyState() 的按鈕需要同時提供文字和網址。');
        }

        $this->empty = ['title' => $title, 'description' => $description]
            + ($actionLabel !== null ? ['action' => ['label' => $actionLabel, 'url' => $actionUrl]] : []);

        return $this;
    }

    /**
     * Declare a column and return it for configuration; call $grid->column() again for the next one.
     */
    public function column(string $key, ?string $label = null): Column
    {
        $this->assertColumnKey($key);
        $column = (new Column($key, $label ?? Column::defaultLabel($key)))->withFilters($this->filters());

        return $this->columns[] = $key === 'id' ? $column->asRowId() : $column;
    }

    /**
     * A column key names a cell of the row, next to the row's own `id` and `_meta`. Keys are unique,
     * `_meta` is reserved, and `id` is the row's id, so a column keyed `id` must read the model key.
     */
    protected function assertColumnKey(string $key): void
    {
        if ($key === '_meta') {
            throw new InvalidArgumentException('欄位 key 不能是「_meta」：每一列用這個鍵傳送連結、內容和原始值。請換一個 key。');
        }

        foreach ($this->columns as $column) {
            if ($column->key() === $key) {
                throw new InvalidArgumentException("列表已經有 key 為「{$key}」的欄位，欄位的 key 不能重複。要用同一個屬性顯示兩次，請換一個 key 並用 display() 讀取它。");
            }
        }

        $keyName = $this->query->getModel()->getKeyName();

        if ($key === 'id' && $keyName !== 'id') {
            throw new InvalidArgumentException("欄位 key「id」是每一列的識別碼（row.id），這個模型的主鍵是「{$keyName}」，兩者會互相覆蓋。請換一個 key，例如 \$grid->column('{$keyName}')。");
        }
    }

    /**
     * The filter panel, hidden filters, selectors and scopes (column-header filters come from
     * Column::filter()). Each filter reads filter[key] from the URL.
     */
    public function filters(): Filters
    {
        return $this->filters ??= new Filters;
    }

    /**
     * Actions in each row's ⋯ menu (and its right-click menu); exposed() ones also show as buttons.
     * Next to them, row tools: a Button (link), a lazy() Modal, a DialogForm or a DialogTable, whose
     * URL may be a Closure, fn (Model $row): ?string (null leaves the tool off that row). The menu
     * lists actions and tools in declaration order; a tool's key defaults to "<kind>-<n>" (see
     * RowTool::key()). At most two exposed entries, actions and tools together.
     */
    public function rowActions(Action|Button|Modal|DialogForm|DialogTable ...$actions): static
    {
        foreach ($actions as $entry) {
            if ($entry instanceof Action) {
                $this->addActions('row', [$entry]);
            }
            $this->rowEntries[] = $entry;
        }

        $this->rowTools();

        $exposed = [];
        foreach ($this->rowEntries as $position => $entry) {
            if ($entry instanceof Action ? $entry->isExposed() : $entry->isExposedRowTool()) {
                $exposed[] = $this->rowEntryKey($position);
            }
        }

        if (count($exposed) > 2 && app()->environment('local')) {
            throw new LogicException(sprintf(
                '列表「%s」有 %d 個 exposed() 的列操作（%s），最多 2 個，其他的請放在「⋯」選單裡。',
                $this->title, count($exposed), implode('、', $exposed),
            ));
        }

        return $this;
    }

    /**
     * Actions on the selected rows, in the bar shown while rows are selected.
     */
    public function batchActions(Action ...$actions): static
    {
        $this->addActions('batch', $actions);

        return $this;
    }

    /**
     * The toolbar, in call order: Actions (run on no particular row) and Button, Dropdown (whose
     * action() items are this grid's tool actions too), Modal, DialogForm and DialogTable, with
     * fixed URLs. Action keys are unique across the toolbar, dropdowns included.
     */
    public function tools(Action|Button|Dropdown|Modal|DialogForm|DialogTable ...$tools): static
    {
        array_push($this->toolbar, ...$tools);
        $this->toolActions();

        return $this;
    }

    /**
     * A 刪除 row and batch action (key 'delete'), listed after the declared ones. Each row is
     * deleted with $model->delete(), so model events fire and soft deletes are kept.
     */
    public function deletable(bool $on = true): static
    {
        if ($on) {
            foreach (['row', 'batch'] as $target) {
                $this->assertNewKey($target, DeleteAction::KEY);
            }
        }

        $this->deletable = $on;

        return $this;
    }

    /**
     * The row's edit page, fn (Model $row): ?string, sent in _meta.editUrl: the primary column
     * links to it and the row offers 編輯. Only http, https, mailto, tel or relative URLs: another
     * scheme (javascript:) throws in the local environment and is dropped (and logged) elsewhere.
     */
    public function editUrl(Closure $fn): static
    {
        $this->editUrl = $fn;

        return $this;
    }

    /**
     * Keep the first $left and the last $right declared columns (hidden-by-default ones included)
     * in place while the table scrolls sideways. Checked against the columns in toSchema().
     */
    public function fixColumns(int $left, int $right = 0): static
    {
        $this->fixedColumns = ['left' => $left, 'right' => $right];

        return $this;
    }

    /**
     * Put the adjacent columns $keys under one header cell labelled $label. May be called before
     * the columns are declared; checked in toSchema().
     *
     * @param  list<string>  $keys
     */
    public function combine(string $label, array $keys): static
    {
        $this->columnGroups[] = ['label' => $label, 'keys' => array_values($keys)];

        return $this;
    }

    /**
     * The `fixed` side of each declared column (by position) and the groups, as the list schema
     * carries them; throws when the declaration is wrong.
     *
     * @return array{fixed: array<int, 'left'|'right'>, groups: list<array{label: string, keys: list<string>}>}
     */
    protected function columnLayout(): array
    {
        $title = '「'.$this->title.'」';
        $count = count($this->columns);

        if (($this->fixedColumns !== null || $this->columnGroups !== []) && $this->tree !== null) {
            throw new LogicException("列表{$title}用了 treeView()，樹狀列表不支援固定欄位（fixColumns()）和複合表頭（combine()）。請拿掉 fixColumns() 和 combine()，或拿掉 treeView()。");
        }

        $fixed = [];

        if ($this->fixedColumns !== null) {
            ['left' => $left, 'right' => $right] = $this->fixedColumns;

            if ($left < 0 || $right < 0) {
                throw new LogicException("列表{$title}的 fixColumns({$left}, {$right}) 不能是負數。");
            }

            if ($left + $right > $count) {
                throw new LogicException("列表{$title}的 fixColumns({$left}, {$right}) 要固定 ".($left + $right)." 欄，但只宣告了 {$count} 欄，左右固定的欄位不能重疊。");
            }

            for ($i = 0; $i < $left; $i++) {
                $fixed[$i] = 'left';
            }

            for ($i = $count - $right; $i < $count; $i++) {
                $fixed[$i] = 'right';
            }
        }

        $positions = array_flip(array_map(fn (Column $column) => $column->key(), $this->columns));
        $grouped = [];
        $groups = [];

        foreach ($this->columnGroups as $group) {
            $label = $group['label'];

            if ($group['keys'] === []) {
                throw new LogicException("列表{$title}的複合表頭「{$label}」沒有任何欄位 key。請在 combine() 的第二個參數放至少一個欄位 key。");
            }

            $at = [];

            foreach ($group['keys'] as $key) {
                if (! isset($positions[$key])) {
                    throw new LogicException("列表{$title}的複合表頭「{$label}」用了沒有宣告的欄位「{$key}」。請先用 column('{$key}') 宣告，或拿掉這個 key。");
                }

                if (isset($grouped[$key])) {
                    throw new LogicException("列表{$title}的欄位「{$key}」同時在複合表頭「{$grouped[$key]}」和「{$label}」裡，一個欄位最多只能屬於一個群組。");
                }

                $grouped[$key] = $label;
                $at[] = $positions[$key];
            }

            sort($at);

            if ($at !== range($at[0], $at[0] + count($at) - 1)) {
                throw new LogicException("列表{$title}的複合表頭「{$label}」的欄位（".implode('、', $group['keys']).'）在欄位順序裡不相鄰。請調整欄位宣告的順序讓它們相鄰，或拆成不同群組。');
            }

            // The first column whose side differs from the group's first column.
            $straddling = null;

            foreach ($at as $i) {
                if (($fixed[$i] ?? 'none') !== ($fixed[$at[0]] ?? 'none')) {
                    $straddling = $this->columns[$i]->key();
                    break;
                }
            }

            if ($straddling !== null) {
                throw new LogicException("列表{$title}的複合表頭「{$label}」跨過了固定欄位的邊界（欄位「{$straddling}」和其他欄位的固定狀態不同）。請調整 fixColumns() 或 combine()，讓群組整組固定或整組不固定。");
            }

            $groups[$at[0]] = ['label' => $label, 'keys' => array_map(fn (int $i) => $this->columns[$i]->key(), $at)];
        }

        ksort($groups);

        return ['fixed' => $fixed, 'groups' => array_values($groups)];
    }

    /**
     * The export's header cells: an exportable column grouped by combine() reads 群組／欄名.
     *
     * @internal
     *
     * @return list<string>
     */
    public function exportHeadings(): array
    {
        $groupOf = [];

        foreach ($this->columnGroups as $group) {
            foreach ($group['keys'] as $key) {
                $groupOf[$key] ??= $group['label'];
            }
        }

        return array_map(
            fn (Column $column) => isset($groupOf[$column->key()]) ? $groupOf[$column->key()].'／'.$column->heading() : $column->heading(),
            $this->exportColumns(),
        );
    }

    /**
     * Offer 匯出 Excel: all matching rows, the current page or the selected rows, as an .xlsx of
     * the exportable() columns. $filename defaults to "{title}-{Y-m-d-His}.xlsx".
     */
    public function exportable(?string $filename = null): static
    {
        $this->exportable = true;
        $this->exportFilename = $filename;

        return $this;
    }

    /**
     * Let the rows be put in order by dragging them, or in the 調整順序 dialog, saved in $column
     * (1, 2, 3, ... from the first row; with 'desc', the first row gets the highest number). The
     * order covers the grid's query as given to make() (its conditions, global scopes and soft
     * deletes), never the list's search, filters or sort. Rows whose value is NULL come last, and
     * get a number on the first save. The list is shown in this order (with defaultSort() the
     * grid throws when it is built).
     * $label is the attribute the dialog shows per row: by default the primary column, else the
     * first column.
     */
    public function orderable(string $column = 'order', string $direction = 'asc', ?string $label = null): static
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("orderable() 的方向只能是 asc 或 desc，目前是「{$direction}」。");
        }

        if ($this->tree !== null) {
            throw new LogicException('orderable() 和 treeView() 不能同時使用：樹狀列表本身就能拖曳排序。請拿掉 orderable()。');
        }

        $this->ordering = ['column' => $column, 'direction' => $direction, 'label' => $label];
        $this->assertOrderingNotEdited();

        return $this;
    }

    /**
     * Show the rows as a tree, put in order and moved between parents by dragging. $parent holds
     * the parent's key ($root, NULL by default, for a root: Dcat's tables use 0), $order the
     * position among siblings (1, 2, 3, ... from the first; NULLs come last and get a number on
     * the first save). The tree covers the grid's query as given to make() and shows every row at
     * once, without paging; a row whose parent is outside it is shown as a root. $maxDepth limits
     * the levels (a root is level 1). With a resource, each node offers 新增子項 ($addChild),
     * which opens the create form with the parent field filled in. $addChild may also be
     * fn (Model $row): bool, which picks the nodes that offer it; a node at maxDepth never does.
     *
     * A tree has no search, filters, sortable columns, batch actions or inline editing.
     */
    public function treeView(string $parent = 'parent_id', string $order = 'order', ?int $maxDepth = null, int|string|null $root = null, bool|Closure $addChild = true): static
    {
        if ($maxDepth !== null && $maxDepth < 1) {
            throw new InvalidArgumentException("treeView() 的 maxDepth 至少是 1（只有根節點），目前是 {$maxDepth}。");
        }

        if ($this->ordering !== null && $this->tree === null) {
            throw new LogicException('treeView() 和 orderable() 不能同時使用：樹狀列表本身就能拖曳排序。請拿掉 orderable()。');
        }

        $this->ordering = ['column' => $order, 'direction' => 'asc', 'label' => null];
        $this->tree = ['parent' => $parent, 'maxDepth' => $maxDepth, 'root' => $root, 'addChild' => $addChild];
        $this->builtTree = null;

        return $this;
    }

    /**
     * Called after a new order is saved, inside its transaction, with the ids of the rows whose
     * value changed: fn (list<int|string> $changedIds): void. An exception rolls the order back.
     * Without orderable() or treeView() the grid throws when it is built.
     */
    public function orderSaved(Closure $fn): static
    {
        $this->orderSaved = $fn;

        return $this;
    }

    /**
     * @internal
     *
     * @return array{mode: 'list'|'tree', column: string, direction: 'asc'|'desc', label: string, parent?: string, maxDepth?: ?int, root?: int|string|null}|null
     */
    public function ordering(): ?array
    {
        if ($this->ordering === null) {
            if ($this->orderSaved !== null) {
                throw new LogicException('orderSaved() 只能搭配 orderable() 或 treeView()：這個列表不能拖曳排序，順序不會被儲存。請加上 orderable() 或 treeView()，或拿掉 orderSaved()。');
            }

            return null;
        }

        if ($this->tree !== null) {
            $this->assertTreeCompatible();

            return ['mode' => 'tree', 'column' => $this->ordering['column'], 'direction' => 'asc', 'label' => $this->orderingLabel()] + $this->tree;
        }

        $this->assertOrderingNotEdited();

        if ($this->defaultSort !== null) {
            throw new LogicException('orderable() 和 defaultSort() 不能同時使用：可拖曳排序的列表依排序欄位的順序顯示。請拿掉 defaultSort()。');
        }

        return ['mode' => 'list', 'column' => $this->ordering['column'], 'direction' => $this->ordering['direction'], 'label' => $this->orderingLabel()];
    }

    /**
     * The parent column of a treeView() grid, else null.
     *
     * @internal
     */
    public function treeParent(): ?string
    {
        return $this->tree['parent'] ?? null;
    }

    /**
     * The tree of the grid's query (see treeView()), built once per grid.
     *
     * @internal
     */
    public function tree(): Tree
    {
        if ($this->tree === null) {
            throw new LogicException('這個列表沒有用 treeView()。');
        }

        return $this->builtTree ??= new Tree(
            $this->applyOrdering($this->rows()->query())->get()->map(fn (Model $model) => [
                'key' => $model->getKey(),
                'parent' => $model->getAttribute($this->tree['parent']),
                'value' => $model->getAttribute($this->ordering['column']),
                'model' => $model,
            ]),
            $this->tree['root'],
        );
    }

    /**
     * A tree shows every row at once, in its own order: what narrows, sorts or pages a list, and
     * inline editing, have no place in it.
     */
    protected function assertTreeCompatible(): void
    {
        $remove = fn (string $what, string $fix) => new LogicException("樹狀列表（treeView()）會一次顯示所有資料並依拖曳的順序排列，不能搭配{$what}。{$fix}");

        if ($this->quickSearch !== []) {
            throw $remove('quickSearch()', '請拿掉 quickSearch()。');
        }

        if ($this->defaultSort !== null) {
            throw $remove('defaultSort()', '請拿掉 defaultSort()。');
        }

        foreach ($this->columns as $column) {
            if ($column->hasFilter()) {
                throw $remove("篩選（欄位「{$column->key()}」）", '請拿掉這個欄位的 filter()。');
            }

            if ($column->isSortable()) {
                throw $remove("欄位排序（欄位「{$column->key()}」的 sortable()）", '請拿掉這個欄位的 sortable()。');
            }

            if ($column->isEditable()) {
                throw $remove("行內編輯（欄位「{$column->key()}」）", '請拿掉這個欄位的 editable()、switch() 或 switchGroup()。');
            }
        }

        if (! $this->filters()->isEmpty()) {
            throw $remove('篩選', '請拿掉 filters() 裡的篩選、選擇器和範圍。');
        }

        if ($this->actions['batch'] !== []) {
            throw $remove('batchActions()（樹狀列表不能多選）', '請拿掉 batchActions()；deletable() 的刪除在樹狀列表只會出現在每個節點上。');
        }
    }

    /**
     * @internal
     */
    public function orderSavedHook(): ?Closure
    {
        return $this->orderSaved;
    }

    /**
     * Orders $query by the orderable() column: NULLs last, then the column in its direction,
     * then the primary key ascending.
     *
     * @internal
     */
    public function applyOrdering(Builder $query): Builder
    {
        $column = $query->qualifyColumn($this->ordering['column']);
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);

        return $query->reorder()
            ->orderByRaw("{$wrapped} is null")
            ->orderBy($column, $this->ordering['direction'])
            ->orderBy($query->getModel()->getQualifiedKeyName());
    }

    /**
     * An inline edit of the order column would fight with the order saves.
     */
    protected function assertOrderingNotEdited(): void
    {
        $column = $this->ordering['column'];

        foreach ($this->columns as $declared) {
            if ($declared->editsAttribute($column)) {
                throw new LogicException("排序欄位「{$column}」由 orderable() 管理，不能同時行內編輯（欄位「{$declared->key()}」）。請拿掉這個欄位的 editable()、switch() 或 switchGroup()。");
            }
        }
    }

    protected function orderingLabel(): string
    {
        if ($this->ordering['label'] !== null) {
            return $this->ordering['label'];
        }

        foreach ($this->columns as $column) {
            if ($column->isPrimary()) {
                return $column->key();
            }
        }

        return ($this->columns[0] ?? null)?->key() ?? $this->query->getModel()->getKeyName();
    }

    /**
     * @internal
     */
    public function isExportable(): bool
    {
        return $this->exportable;
    }

    /**
     * The download's file name, ending in .xlsx; slashes, backslashes and control characters
     * become "_".
     *
     * @internal
     */
    public function exportFilename(): string
    {
        $name = $this->exportFilename ?? (($this->title !== '' ? $this->title : 'export').'-'.now()->format('Y-m-d-His'));
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '_', $name);

        return str_ends_with(strtolower($name), '.xlsx') ? $name : $name.'.xlsx';
    }

    /**
     * The columns that go into the export, in declaration order.
     *
     * @internal
     *
     * @return list<Column>
     */
    public function exportColumns(): array
    {
        return array_values(array_filter($this->columns, fn (Column $column) => $column->isExportable()));
    }

    /**
     * The page of $state the list shows; past the end, the last page.
     *
     * @internal
     */
    public function currentPage(GridQuery $state): LengthAwarePaginator
    {
        $paginator = $this->paginate($state, $state->page);

        return $paginator->currentPage() > $paginator->lastPage() ? $this->paginate($state, max(1, $paginator->lastPage())) : $paginator;
    }

    /**
     * The action keyed $key among those of $target, deletable()'s included.
     *
     * @internal
     *
     * @param  'row'|'batch'|'tool'  $target
     */
    public function findAction(string $target, string $key): ?Action
    {
        foreach ($this->actionsOf($target) as $action) {
            if ($action->key() === $key) {
                return $action;
            }
        }

        return null;
    }

    /**
     * The rows actions and inline edits may touch: the grid's query (its conditions and global
     * scopes) without the list's search, filters, sort or paging.
     *
     * @internal
     */
    public function rows(): RowLookup
    {
        return new RowLookup(clone $this->query);
    }

    /**
     * The declared column keyed $key when it is edited inline (editable(), switch(), switchGroup()).
     *
     * @internal
     */
    public function editableColumn(string $key): ?Column
    {
        return $this->editableColumns()[$key] ?? null;
    }

    /**
     * The declared columns edited inline, by key.
     *
     * @internal
     *
     * @return array<string, Column>
     */
    public function editableColumns(): array
    {
        $columns = [];
        foreach ($this->columns as $column) {
            if ($column->isEditable()) {
                $columns[$column->key()] ??= $column;
            }
        }

        return $columns;
    }

    /**
     * The row as the list sends it (declared columns and _meta), for an endpoint's answer.
     *
     * @internal
     *
     * @return array<string, mixed>
     */
    public function rowFor(Model $model): array
    {
        $request = app('request');

        return $this->row($model, $this->allowedActions('row', $request), $this->visibleRowTools($request));
    }

    /**
     * The most rows one batch action takes: the largest page the list can show.
     *
     * @internal
     */
    public function maxBatchSize(): int
    {
        return max($this->perPageChoices());
    }

    /**
     * $context: the page's, when the grid is embedded in one (PageContext passes it), so the toolbar's
     * static modal content is checked with the whole page; else the grid's own.
     */
    public function toSchema(Request $request, ?PageContext $context = null): array
    {
        $context ??= new PageContext($request);
        $state = GridQuery::fromRequest($request, $this);
        $endpoints = $this->endpoints($request);
        $ordering = $this->ordering();
        // Without the endpoint nothing could run them, so the actions are left out; so is every
        // action, tool, editor and link the user lacks the permission for (spec §5.4).
        $actions = $endpoints !== null ? ['row' => $this->allowedActions('row', $request), 'batch' => $this->allowedActions('batch', $request), 'tool' => $this->allowedActions('tool', $request)]
            : ['row' => [], 'batch' => [], 'tool' => []];
        $rowTools = $this->visibleRowTools($request);
        $permissions = app(Permissions::class);
        $toolbar = $this->toolbarSchema($context, $endpoints !== null);

        if ($ordering !== null && $ordering['mode'] === 'tree') {
            // Every row of the grid's query at once, depth first: one page holding them all.
            $tree = $this->tree();
            $rows = array_map(fn (string $id) => $this->treeRow($tree, $id, $actions['row'], $rowTools), $tree->order());
            $pagination = ['page' => 1, 'perPage' => max(1, count($rows)), 'total' => count($rows), 'lastPage' => 1];
        } else {
            $paginator = $this->paginate($state, $state->page);

            if ($paginator->currentPage() > $paginator->lastPage()) {
                // Past the end (a save or delete emptied the last page and the client reloaded the
                // same URL): a page view goes to the last page's URL; else, the last page is answered.
                $this->redirectToPage($request, $paginator->lastPage());
                $paginator = $this->paginate($state, $paginator->lastPage());
            }
            $rows = $paginator->getCollection()->map(fn (Model $row) => $this->row($row, $actions['row'], $rowTools))->all();
            $pagination = [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => max(1, $paginator->lastPage()),
            ];
        }

        $layout = $this->columnLayout();

        return [
            'type' => 'list',
            'title' => $this->title,
        ]
            + ($this->description !== null ? ['description' => $this->description] : [])
            + [
                'gridId' => AppProfile::rendererId($this->id ?? $request->route()?->getName() ?? $request->path()),
                'columns' => array_map(fn (Column $column, int $i) => $this->columnSchema($column, $request) + (isset($layout['fixed'][$i]) ? ['fixed' => $layout['fixed'][$i]] : []), $this->columns, array_keys($this->columns)),
                'rows' => $rows,
                'pagination' => $pagination,
                'query' => $state->toArray(),
                'perPageOptions' => $this->perPageChoices(),
            ]
            + ($layout['groups'] !== [] ? ['columnGroups' => $layout['groups']] : [])
            + ($this->searchable() ? ['quickSearch' => $this->quickSearchSchema()] : [])
            + $this->filters()->toSchema()
            + [
                'appliedFilters' => $this->appliedFilters($state),
                'actions' => [
                    'row' => array_map(fn (Action $action) => $action->toSchema(), $actions['row']),
                    'batch' => array_map(fn (Action $action) => $action->toSchema(), $actions['batch']),
                    'tools' => array_map(fn (Action $action) => $action->toSchema(), $actions['tool']),
                ],
            ]
            // Only when tools() / rowActions() were given more than Actions: an actions-only grid
            // sends what it always has.
            + ($toolbar !== null ? ['toolbar' => $toolbar] : [])
            + ($rowTools !== [] ? [
                'rowTools' => array_map(fn ($tool, string $key) => $tool->rowToolDef($key), $rowTools, array_keys($rowTools)),
                'rowOrder' => $this->rowOrder($actions['row'], $rowTools),
            ] : [])
            + ($endpoints !== null ? ['endpoints' => $endpoints] : [])
            + ($endpoints !== null && $this->exportable && $permissions->shows(null, 'export', $request) ? ['export' => ['url' => $this->endpointBase($request).'/export']] : [])
            // Dragging needs update: without it the reorder endpoint is left out, and a list's
            // ordering with it (a tree keeps its ordering, which is what lays its rows out as a tree).
            + ($endpoints !== null && $ordering !== null && ($ordering['mode'] === 'tree' || isset($endpoints['reorder'])) ? ['ordering' => ['mode' => $ordering['mode'], 'column' => $ordering['column'], 'direction' => $ordering['direction']]
                + (($ordering['maxDepth'] ?? null) !== null ? ['maxDepth' => $ordering['maxDepth']] : [])] : [])
            + ($this->empty !== null ? ['empty' => $this->empty] : [])
            + ($endpoints !== null && $this->quickFields !== null && $permissions->shows(null, 'create', $request) ? ['quickCreate' => $this->quickSchema($request)] : [])
            + ($this->resource !== null ? ['resource' => $this->resourceSchema($request)] : []);
    }

    /**
     * A column's schema; an editable one the user may not edit is sent without its editor, with a
     * read-only display in its place when it has none of its own (Column::readOnlyDisplay()).
     */
    protected function columnSchema(Column $column, Request $request): array
    {
        $schema = $column->toSchema();
        if ($this->locksEditor($column, $request)) {
            unset($schema['editor']);
            if (($display = $column->readOnlyDisplay()) !== null) {
                $schema['display'] = $display;
            }
        }

        return $schema;
    }

    /** Whether $column is editable but the user may not edit it; asked once per column. */
    protected function locksEditor(Column $column, ?Request $request = null): bool
    {
        return $this->lockedEditors[spl_object_id($column)] ??= $column->isEditable() && ! app(Permissions::class)->showsEditor($column, $request);
    }

    /** The resource's meta: the create page needs create, the edit page update. */
    protected function resourceSchema(Request $request): array
    {
        $permissions = app(Permissions::class);
        $resource = $this->resource;
        if (! $permissions->shows(null, 'create', $request)) {
            unset($resource['createUrl']);
        }
        if (! $permissions->shows(null, 'update', $request)) {
            unset($resource['editUrl']);
        }

        return $resource;
    }

    /**
     * The actions of $target the user may run: permission() if given, else delete for the built-in
     * delete, create for 新增子項, update for any other (R5).
     *
     * @param  'row'|'batch'|'tool'  $target
     * @return list<Action>
     */
    protected function allowedActions(string $target, Request $request): array
    {
        $permissions = app(Permissions::class);

        return array_values(array_filter($this->actionsOf($target), fn (Action $action) => $permissions->showsAction($action, $request)));
    }

    /**
     * The row tools the user sees: one marked with permission() needs it.
     *
     * @return array<string, Button|Modal|DialogForm|DialogTable>
     */
    protected function visibleRowTools(Request $request): array
    {
        $permissions = app(Permissions::class);

        return array_filter($this->rowTools(), fn (object $tool) => $permissions->showsNode($tool, $request));
    }

    /**
     * Whether rows carry _meta.editUrl: on a resource's list only with update (a plain grid's
     * editUrl() points wherever the project likes, and that page checks its own permission).
     */
    protected function showsEditUrl(): bool
    {
        return $this->editUrlShown ??= $this->resource === null || app(Permissions::class)->shows(null, 'update');
    }

    /**
     * The list page, or, on a Route::brumeGrid `_brume` endpoint (which runs the page action too),
     * that endpoint's answer.
     */
    public function toResponse($request)
    {
        if ($this->endpointRequest($request)) {
            return app(GridEndpointController::class)->handle($this, $request);
        }

        return Brume::render($this)->toResponse($request);
    }

    /**
     * The grid's query with the search and sort of $state applied, not paginated.
     *
     * @internal
     */
    public function queryFor(GridQuery $state): Builder
    {
        $query = clone $this->query;

        if ($state->q !== null) {
            $this->applyQuickSearch($query, $state->q);
        }

        $this->filters()->apply($query, $state->filters, $state->scope);

        $sort = $state->sort ?? $this->defaultSort;

        if ($sort === null && $this->ordering !== null) {
            $this->applyOrdering($query);
        } else {
            $this->applySort($query, $sort);
        }

        return $query;
    }

    /**
     * @internal
     */
    public function sortableColumn(string $key): ?Column
    {
        foreach ($this->columns as $column) {
            if ($column->key() === $key && $column->isSortable()) {
                return $column;
            }
        }

        return null;
    }

    /**
     * The per-page options with perPage() merged in, ascending.
     *
     * @internal
     *
     * @return list<int>
     */
    public function perPageChoices(): array
    {
        $options = array_unique([...$this->perPageOptions, $this->perPage]);
        sort($options);

        return $options;
    }

    /**
     * @internal
     */
    public function defaultPerPage(): int
    {
        return $this->perPage;
    }

    /**
     * @internal
     */
    public function searchable(): bool
    {
        return $this->quickSearch !== [];
    }

    /**
     * Whether the grid declares something served by the `_brume` endpoints (actions, inline
     * editing, export, remote filter options, ordering), which only Route::brumeGrid registers.
     */
    protected function needsEndpoints(): bool
    {
        return $this->quickFields !== null || $this->filters()->hasRemote() || $this->deletable || array_merge(...array_values($this->actions)) !== [] || $this->toolActions() !== []
            || $this->editsInline() || $this->exportable || $this->ordering !== null;
    }

    /**
     * Whether a column is edited inline (editable(), switch(), switchGroup()).
     *
     * @internal
     */
    public function editsInline(): bool
    {
        foreach ($this->columns as $column) {
            if ($column->isEditable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `_brume` endpoint URLs, on a Route::brumeGrid page only. A grid that needs them on
     * another route fails in local and, elsewhere, logs a warning and leaves those features out.
     *
     * @return array<string, string>|null
     */
    protected function endpoints(Request $request): ?array
    {
        if ($this->routeRole($request) === 'page') {
            $base = $this->endpointBase($request);

            return [
                'action' => $base.'/actions/{action}',
                'cell' => $base.'/cells/{id}',
                'options' => $base.'/options/{source}',
            ] + ($this->ordering !== null && app(Permissions::class)->shows(null, 'update', $request) ? ['reorder' => $base.'/reorder'] : []);
        }

        if ($this->needsEndpoints()) {
            $message = sprintf(
                '列表「%s」宣告了 Action、行內編輯、匯出、遠端篩選或拖曳排序，這些功能需要用 Route::brumeGrid 註冊路由，例如 Route::brumeGrid(\'orders\', OrderController::class)，而不是 Route::get。',
                $this->title,
            );

            if (app()->environment('local')) {
                throw new LogicException($message);
            }

            // Once per list and process, not on every page view.
            if (! isset(self::$warnedWithoutEndpoints[$this->title])) {
                self::$warnedWithoutEndpoints[$this->title] = true;
                Log::warning($message.' 目前先省略這些功能。');
            }
        }

        return null;
    }

    /**
     * The `_brume` prefix under the list page's URL. getBaseUrl() keeps an app served from a
     * subdirectory (/sub/admin/orders) working.
     */
    protected function endpointBase(Request $request): string
    {
        return rtrim($request->getBaseUrl().'/'.trim($request->path(), '/'), '/').'/_brume';
    }

    /**
     * 'page' on a Route::brumeGrid list page, the endpoint name on its `_brume` routes, else null.
     */
    protected function routeRole(Request $request): ?string
    {
        $route = $request->route();

        return $route instanceof Route ? $route->getAction(GridRouteRegistrar::ACTION_KEY) : null;
    }

    protected function endpointRequest(Request $request): bool
    {
        return ! in_array($this->routeRole($request), [null, 'page'], true);
    }

    /**
     * @return array<string, mixed>|object
     */
    protected function quickSearchSchema(): array|object
    {
        // An object even without a placeholder: a PHP [] would encode as a JSON list.
        return $this->quickSearchPlaceholder !== null ? ['placeholder' => $this->quickSearchPlaceholder] : (object) [];
    }

    /**
     * @return list<array{key: string, label: string, display: string}>
     */
    protected function appliedFilters(GridQuery $state): array
    {
        return [
            ...($state->q !== null ? [['key' => 'q', 'label' => __('brume::grid.search'), 'display' => $state->q]] : []),
            ...$this->filters()->applied($state->filters, $state->scope),
        ];
    }

    protected function applyQuickSearch(Builder $query, string $term): void
    {
        $query->where(function (Builder $group) use ($term) {
            foreach ($this->quickSearch as $column) {
                if ($column instanceof Closure) {
                    $group->orWhere(fn (Builder $nested) => $column($nested, $term));
                } elseif (str_contains($column, '.')) {
                    $group->orWhereHas(
                        Str::beforeLast($column, '.'),
                        fn (Builder $related) => Like::contains($related, $related->qualifyColumn(Str::afterLast($column, '.')), $term),
                    );
                } else {
                    Like::contains($group, $group->qualifyColumn($column), $term, boolean: 'or');
                }
            }
        });
    }

    /**
     * Without an ORDER BY, databases like MySQL may return rows in any order, so pages could repeat or
     * skip rows. A sort ends with the primary key so ties keep a stable order; with no sort, the
     * query's own order stands, or the ascending primary key when it has none.
     *
     * @param  array{key: string, direction: 'asc'|'desc'}|null  $sort
     */
    protected function applySort(Builder $query, ?array $sort): void
    {
        $keyName = $query->getModel()->getKeyName();

        if ($sort === null) {
            if (empty($query->getQuery()->orders) && empty($query->getQuery()->unionOrders)) {
                $query->orderBy($query->getModel()->getQualifiedKeyName());
            }

            return;
        }

        $query->reorder();

        if ($column = $this->sortableColumn($sort['key'])) {
            $column->applySort($query, $sort['direction']);
        } else {
            // A defaultSort() key without a sortable column: the developer's own column name.
            $query->orderBy($sort['key'], $sort['direction']);
        }

        if ($sort['key'] !== $keyName) {
            $query->orderBy($query->getModel()->getQualifiedKeyName());
        }
    }

    /**
     * @param  'row'|'batch'  $target
     * @param  list<Action>  $actions
     */
    protected function addActions(string $target, array $actions): void
    {
        foreach ($actions as $action) {
            $this->assertNewKey($target, $action->key());
            $this->actions[$target][] = $action;
        }
    }

    /**
     * Action keys name the action on the endpoint, so they are unique per target.
     */
    protected function assertNewKey(string $target, string $key): void
    {
        $taken = array_map(fn (Action $action) => $action->key(), $this->actionsOf($target));

        if (in_array($key, $taken, true)) {
            throw new InvalidArgumentException($key === DeleteAction::KEY && $this->deletable
                ? '列表已經用 deletable() 加上 key 為 delete 的刪除操作，請換一個 key。'
                : "列表的 {$target} 操作已經有 key 為「{$key}」的 Action，同一類操作的 key 不能重複。");
        }
    }

    /**
     * @param  'row'|'batch'|'tool'  $target
     * @return list<Action>
     */
    protected function actionsOf(string $target): array
    {
        // A tree has no selection, so no batch actions; its nodes may offer 新增子項.
        if ($this->tree !== null && $target === 'batch') {
            return [];
        }

        $delete = match (true) {
            ! $this->deletable => [],
            $target === 'row' => [DeleteAction::forRow()->resourceForm($this->deleteForm)],
            $target === 'batch' => [DeleteAction::forBatch()->resourceForm($this->deleteForm)],
            default => [],
        };

        if ($target === 'tool') {
            return $this->toolActions();
        }

        $addChild = $target === 'row' && ($action = $this->addChildAction()) !== null ? [$action] : [];

        return [...$this->actions[$target], ...$addChild, ...$delete];
    }

    /**
     * The tool actions: those given to tools() and those in its dropdowns, in toolbar order. They
     * share the action endpoint's `tool` target, so their keys are unique.
     *
     * @return list<Action>
     */
    protected function toolActions(): array
    {
        $actions = [];

        foreach ($this->toolbar as $tool) {
            foreach ($tool instanceof Action ? [$tool] : ($tool instanceof Dropdown ? $tool->actions() : []) as $action) {
                if (isset($actions[$action->key()])) {
                    throw new InvalidArgumentException("列表「{$this->title}」的工具列已經有 key 為「{$action->key()}」的 Action（工具列與 Dropdown 的 action() 共用同一組 key），同一個 key 只能出現一次，請換一個 key。");
                }
                $actions[$action->key()] = $action;
            }
        }

        return array_values($actions);
    }

    /**
     * The toolbar nodes, or null when tools() was given only Actions (the renderer then lists
     * actions.tools). An Action is a reference to actions.tools; without $withActions (no action
     * endpoint) the references are left out, with the actions, and so is a dropdown left with no
     * items (null when nothing is left at all).
     *
     * @return list<array<string, mixed>>|null
     */
    protected function toolbarSchema(PageContext $context, bool $withActions): ?array
    {
        if (array_filter($this->toolbar, fn ($tool) => ! $tool instanceof Action) === []) {
            return null;
        }

        $nodes = [];
        $permissions = app(Permissions::class);
        $request = $context->request();

        foreach ($this->toolbar as $tool) {
            if ($tool instanceof Action) {
                if ($withActions && $permissions->showsAction($tool, $request)) {
                    $nodes[] = ['type' => 'action', 'key' => $tool->key()];
                }

                continue;
            }

            // A Dropdown or widget marked with a permission the user lacks.
            if (! $permissions->showsNode($tool, $request)) {
                continue;
            }

            if ($tool instanceof Dropdown) {
                $node = $context->withinGridToolbar(fn () => $tool->toNode($context));
                $kept = $withActions ? array_map(fn (Action $action) => $action->key(), array_filter($tool->actions(), fn (Action $action) => $permissions->showsAction($action, $request))) : [];
                if (! $withActions || count($kept) < count($tool->actions())) {
                    $node['items'] = $this->withoutActionItems($node['items'], $kept);

                    // Nothing left to choose: the dropdown goes too.
                    if ($node['items'] === []) {
                        continue;
                    }
                }
                $nodes[] = $node;

                continue;
            }

            if ($tool->hasRowUrl()) {
                throw new InvalidArgumentException("列表「{$this->title}」的工具列 {$tool->widgetName()}「{$tool->toolLabel()}」的網址是 Closure：只有 rowActions() 的列操作能依每一列決定網址。工具列請改用固定的網址字串。");
            }

            $nodes[] = $tool->toNode($context);
        }

        return $nodes !== [] ? $nodes : null;
    }

    /**
     * A dropdown's items without its action items (but those keyed in $keep), and without the
     * dividers that leaves at the start, at the end or next to another divider. Empty when only
     * dividers would be left.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $keep
     * @return list<array<string, mixed>>
     */
    protected function withoutActionItems(array $items, array $keep = []): array
    {
        $kept = [];

        foreach ($items as $item) {
            if (($item['type'] === 'action' && ! in_array($item['key'], $keep, true)) || ($item['type'] === 'divider' && ($kept === [] || end($kept)['type'] === 'divider'))) {
                continue;
            }
            $kept[] = $item;
        }

        while ($kept !== [] && end($kept)['type'] === 'divider') {
            array_pop($kept);
        }

        return $kept;
    }

    /**
     * The row tools by key, in declaration order; throws when a key is taken by a row action or
     * another tool, or a Modal is not lazy().
     *
     * @return array<string, Button|Modal|DialogForm|DialogTable>
     */
    protected function rowTools(): array
    {
        $tools = [];
        $actionKeys = null;

        foreach ($this->rowEntries as $position => $entry) {
            if ($entry instanceof Action) {
                continue;
            }

            $actionKeys ??= array_map(fn (Action $action) => $action->key(), $this->actionsOf('row'));
            $key = $this->rowEntryKey($position);
            $named = "{$entry->widgetName()}「{$entry->toolLabel()}」";

            if (isset($tools[$key]) || in_array($key, $actionKeys, true)) {
                throw new InvalidArgumentException("列表「{$this->title}」的列操作 {$named} 的 key「{$key}」已經被".(isset($tools[$key]) ? '另一個列工具' : '列操作的 Action')."用了，列操作的 key 不能重複。請用 ->key('...') 換一個 key。");
            }

            if ($entry instanceof Modal && ! $entry->isLazy()) {
                throw new InvalidArgumentException("列表「{$this->title}」的列操作 {$named} 要用 lazy()：列上的彈窗在打開時才依那一列載入內容，不能用 body() 放靜態內容。請改成 ->lazy(fn (Model \$row) => ...)，由路由回傳 Fragment。");
            }

            $tools[$key] = $entry;
        }

        return $tools;
    }

    /**
     * The key of the rowActions() entry at $position: an Action's key, a tool's key() or else
     * "<kind>-<position>". By position, so the same widget passed twice gets one key per entry.
     */
    protected function rowEntryKey(int $position): string
    {
        $entry = $this->rowEntries[$position];

        return $entry instanceof Action ? $entry->key() : ($entry->rowToolKey() ?? $entry->rowToolKind().'-'.$position);
    }

    /**
     * The menu order: the declared row actions and tools as declared, then 新增子項 and delete.
     * Only the actions the list sends ($rowActions) are named.
     *
     * @param  list<Action>  $rowActions
     * @param  array<string, Button|Modal|DialogForm|DialogTable>  $rowTools
     * @return list<string>
     */
    protected function rowOrder(array $rowActions, array $rowTools): array
    {
        $sent = array_map(fn (Action $action) => $action->key(), $rowActions);
        $order = [];

        foreach (array_keys($this->rowEntries) as $position) {
            $order[] = $this->rowEntryKey($position);
        }

        $order = array_values(array_intersect($order, [...$sent, ...array_keys($rowTools)]));

        return [...$order, ...array_values(array_diff($sent, $order))];
    }

    /**
     * Each row tool's URL for $row, by key; a tool whose Closure returns null is left out. A refused
     * URL or a throwing Closure throws in the local environment; elsewhere it is report()ed (once per
     * tool and grid, i.e. per request) and the tool is left off the row, as Table::link() does.
     *
     * @param  array<string, Button|Modal|DialogForm|DialogTable>  $rowTools
     * @return array<string, string>
     */
    protected function rowToolUrls(Model $model, array $rowTools): array
    {
        $urls = [];

        foreach ($rowTools as $key => $tool) {
            $where = "列表「{$this->title}」的列操作「{$key}」對 id 為 {$model->getKey()} 的列";

            try {
                $url = $tool->rowUrlFor($model);
            } catch (Throwable $e) {
                // In local, wrapped so the message names the grid, the tool and the row.
                $this->refuseRowToolUrl($key, $e, fn () => new RuntimeException("{$where}：網址的 Closure 丟出了例外（".$e::class."）：{$e->getMessage()}", previous: $e));

                continue;
            }

            if ($url === null) {
                continue;
            }

            try {
                $urls[$key] = $tool->checkRowUrl($url);
            } catch (InvalidArgumentException $e) {
                $wrapped = new InvalidArgumentException("{$where}：{$e->getMessage()}", previous: $e);
                $this->refuseRowToolUrl($key, $wrapped, fn () => $wrapped);
            }
        }

        return $urls;
    }

    /**
     * A row tool URL that could not be had: in local, throws $local(); elsewhere report()s $e once
     * per tool key and grid (i.e. per request), and the caller leaves the tool off the row.
     *
     * @param  Closure(): Throwable  $local
     */
    protected function refuseRowToolUrl(string $key, Throwable $e, Closure $local): void
    {
        if (app()->environment('local')) {
            throw $local();
        }

        if (! isset($this->reportedRowTools[$key])) {
            $this->reportedRowTools[$key] = true;
            report($e);
        }
    }

    /**
     * 新增子項 on a treeView() grid with a resource create form: it opens the form with
     * ?_brume_parent={id}, and is left out on the nodes at maxDepth and those an addChild closure refuses.
     */
    protected function addChildAction(): ?AddChildAction
    {
        $createUrl = $this->resource['createUrl'] ?? null;

        if ($this->tree === null || ! $this->tree['addChild'] || ! is_string($createUrl)) {
            return null;
        }

        foreach ($this->actions['row'] as $declared) {
            if ($declared->key() === AddChildAction::KEY) {
                throw new InvalidArgumentException('樹狀列表的「新增子項」操作使用 key「'.AddChildAction::KEY.'」，請把同 key 的列操作換一個 key，或用 treeView(addChild: false) 關掉新增子項。');
            }
        }

        $action = AddChildAction::to($createUrl);
        $maxDepth = $this->tree['maxDepth'];
        $rule = $this->tree['addChild'] instanceof Closure ? $this->tree['addChild'] : null;

        if ($maxDepth !== null || $rule !== null) {
            $action->visible(function (Model $row) use ($maxDepth, $rule) {
                if ($rule !== null && ! $rule($row)) {
                    return false;
                }
                if ($maxDepth === null) {
                    return true;
                }
                $tree = $this->tree();
                $id = (string) $row->getKey();

                return $tree->has($id) && $tree->depth($id) < $maxDepth;
            });
        }

        return $action;
    }

    /**
     * The row's id, column values and, when there is any, its _meta: editUrl, the row actions it
     * allows (only when one declares visible()), and href, content, raw and depth keyed by column.
     *
     * @param  list<Action>  $rowActions
     * @param  array<string, Button|Modal|DialogForm|DialogTable>  $rowTools
     * @return array<string, mixed>
     */
    protected function row(Model $model, array $rowActions = [], array $rowTools = []): array
    {
        $row = ['id' => null];
        $meta = ['href' => [], 'content' => [], 'raw' => []];

        foreach ($this->columns as $column) {
            $value = $column->value($model);
            $row[$column->key()] = $this->locksEditor($column) ? $column->readOnlyValue($value) : $value;

            foreach ($column->rowMeta($model) as $entry => $value) {
                $meta[$entry][$column->key()] = $value;
            }
        }

        // Written last, so nothing a column holds can replace the row's identity.
        $row['id'] = $model->getKey();

        $meta = array_filter($meta);

        $editUrl = $this->editUrl !== null && $this->showsEditUrl() ? ($this->editUrl)($model) : null;

        if ($editUrl !== null && ($editUrl = Href::checked((string) $editUrl, 'editUrl()')) !== null) {
            $meta['editUrl'] = $editUrl;
        }

        // Left out means every row action; an empty list (none allowed) is still sent.
        if (array_filter($rowActions, fn (Action $action) => $action->hasVisibility()) !== []) {
            $meta['actions'] = array_values(array_map(
                fn (Action $action) => $action->key(),
                array_filter($rowActions, fn (Action $action) => $action->isVisibleFor($model)),
            ));
        }

        if (($tools = $this->rowToolUrls($model, $rowTools)) !== []) {
            $meta['tools'] = $tools;
        }

        return $row + ($meta !== [] ? ['_meta' => $meta] : []);
    }

    /**
     * A tree node's row: the row with _meta.parent, the key of the row it is shown under (null for
     * a root, whatever the table stores for one).
     *
     * @param  list<Action>  $rowActions
     * @param  array<string, Button|Modal|DialogForm|DialogTable>  $rowTools
     * @return array<string, mixed>
     */
    protected function treeRow(Tree $tree, string $id, array $rowActions, array $rowTools = []): array
    {
        $row = $this->row($tree->row($id)['model'], $rowActions, $rowTools);
        $parent = $tree->parent($id);
        $row['_meta'] = ($row['_meta'] ?? []) + ['parent' => $parent !== null ? $tree->row($parent)['key'] : null];

        return $row;
    }

    /**
     * On a routed GET (the list page, the page holding the grid, or the Inertia partial reload the
     * client sends after a save), throws a redirect to the same URL at $page: the raw query string
     * is kept, only its `page` key changes, so filters, sort and search come back byte for byte. A
     * plain 302, which the browser follows inside the Inertia request with its headers. Otherwise
     * (a request built by hand, another method) it returns and the caller answers $page itself.
     */
    protected function redirectToPage(Request $request, int $page): void
    {
        if ($request->route() === null || ! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return;
        }

        $parts = [];
        $placed = false;

        $raw = (string) $request->server->get('QUERY_STRING', '');

        foreach (explode('&', $raw) as $part) {
            if ($part === '') {
                continue;
            }

            if (urldecode(explode('=', $part, 2)[0]) !== 'page') {
                $parts[] = $part;
            } elseif (! $placed) {
                $parts[] = 'page='.$page;
                $placed = true;
            }
        }

        $target = $request->url().'?'.implode('&', $parts);

        // Never send the browser to the URL it asked for (a `page` PHP's parser normalised, or one a
        // middleware put into the query bag, has no raw segment to rewrite): that would loop. The
        // caller answers the last page directly instead.
        if (! $placed || $target === $request->url().'?'.$raw || $target === $request->fullUrl()) {
            return;
        }

        // The extra hop must not eat a host's one-time flash (a toast set just before redirecting here).
        if ($request->hasSession()) {
            $request->session()->reflash();
        }

        throw new HttpResponseException(redirect()->to($target));
    }

    protected function paginate(GridQuery $state, int $page): LengthAwarePaginator
    {
        return $this->queryFor($state)->paginate($state->perPage, ['*'], 'page', $page);
    }
}
