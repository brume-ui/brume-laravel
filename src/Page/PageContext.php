<?php

namespace Brume\Page;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Permissions\Permissions;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * State of one Page::toSchema() walk: where the walk is (row depth, modal, fragment) and what has
 * been seen so far (the one Grid, the forms, the tabs and metric keys), so a declaration error is
 * thrown at the place it is made. Rows nest at most MAX_ROW_DEPTH deep.
 */
final class PageContext
{
    public const MAX_ROW_DEPTH = 4;

    private int $rowDepth = 0;

    private int $modal = 0;

    private int $fragment = 0;

    private int $grids = 0;

    private int $gridToolbar = 0;

    /** @var array<string, mixed>|null the list schema of the embedded Grid, without its `type` */
    private ?array $gridSchema = null;

    /** @var list<Form> */
    private array $forms = [];

    /** @var array<string, true> */
    private array $tabsKeys = [];

    /** @var array<string, true> */
    private array $metricKeys = [];

    private ?Grid $embeddedGrid = null;

    /** @var array{ranged: bool, offered: bool, fill: Closure(): array<string, mixed>}|null */
    private ?array $metric = null;

    /**
     * $capture: walk only to find the Grid (an endpoint request) or the metric card $metricTarget
     * (a range switch). The Grid is recorded without being serialised, forms are not serialised and
     * metric cards resolve no data, so nothing but the endpoint's or the one card's own work is done.
     * $title: the page's, named by metric declaration errors.
     */
    public function __construct(
        private readonly Request $request,
        private readonly bool $capture = false,
        private readonly ?string $title = null,
        private readonly ?string $metricTarget = null,
    ) {}

    /** A capture walk: nodes are only found, not filled (no metric data is resolved). */
    public function capturing(): bool
    {
        return $this->capture;
    }

    /** The key of the metric card a range-switch capture walk looks for, or null. */
    public function metricTarget(): ?string
    {
        return $this->metricTarget;
    }

    /**
     * The card named by metricTarget(), met by a capture walk: whether it has ranges, whether the
     * request asks for one of them, and its node filled with data, deferred until called.
     *
     * @param  Closure(): array<string, mixed>  $fill
     */
    public function captureMetric(bool $ranged, bool $offered, Closure $fill): void
    {
        $this->metric = ['ranged' => $ranged, 'offered' => $offered, 'fill' => $fill];
    }

    /**
     * What captureMetric() recorded, or null when the walk met no card with that key.
     *
     * @return array{ranged: bool, offered: bool, fill: Closure(): array<string, mixed>}|null
     */
    public function capturedMetric(): ?array
    {
        return $this->metric;
    }

    /** The Grid met by the walk (in capture mode, or after a normal walk), or null. */
    public function embeddedGrid(): ?Grid
    {
        return $this->embeddedGrid;
    }

    public function request(): Request
    {
        return $this->request;
    }

    public function rowDepth(): int
    {
        return $this->rowDepth;
    }

    public function inModal(): bool
    {
        return $this->modal > 0;
    }

    public function inFragment(): bool
    {
        return $this->fragment > 0;
    }

    /** Directly in a Grid's toolbar (not inside a toolbar modal's content): a Dropdown may hold actions. */
    public function inGridToolbar(): bool
    {
        return $this->gridToolbar > 0;
    }

    public function gridCount(): int
    {
        return $this->grids;
    }

    /** The embedded Grid's list schema for `page.grid`, or null when the page has no Grid. */
    public function gridSchema(): ?array
    {
        return $this->gridSchema;
    }

    /** The explicit ids of the embedded forms, in page order. */
    public function formIds(): array
    {
        return array_values(array_filter(array_map(fn (Form $form) => $form->explicitId(), $this->forms), fn ($id) => $id !== null));
    }

    /** One row level deeper while $walk runs. */
    public function withinRow(Closure $walk): mixed
    {
        if ($this->rowDepth >= self::MAX_ROW_DEPTH) {
            throw new InvalidArgumentException('Row 最多只能巢狀 '.self::MAX_ROW_DEPTH.' 層（欄裡的列算一層，經過 Card、Tabs 也累計）。');
        }
        $this->rowDepth++;
        try {
            return $walk();
        } finally {
            $this->rowDepth--;
        }
    }

    /** Inside a modal's static content while $walk runs: no Grid, no Form there. */
    public function withinModal(Closure $walk): mixed
    {
        $this->modal++;
        try {
            return $walk();
        } finally {
            $this->modal--;
        }
    }

    /** Inside lazy fragment content while $walk runs: no Grid, no Form there. */
    public function withinFragment(Closure $walk): mixed
    {
        $this->fragment++;
        try {
            return $walk();
        } finally {
            $this->fragment--;
        }
    }

    /** One entry of a Grid's toolbar while $walk runs (Grid::toSchema() wraps each Dropdown in it). */
    public function withinGridToolbar(Closure $walk): mixed
    {
        $this->gridToolbar++;
        try {
            return $walk();
        } finally {
            $this->gridToolbar--;
        }
    }

    /** A `tabs` key may appear once per page: the URL hash names a tab set by it. */
    public function registerTabsKey(string $key): void
    {
        if (isset($this->tabsKeys[$key])) {
            throw new InvalidArgumentException("Tabs 的 key「{$key}」在同一頁出現了兩次；網址 hash 用它分辨分頁組，每組要不同。");
        }
        $this->tabsKeys[$key] = true;
    }

    /**
     * A metric card's key: /^[a-z0-9-]+$/ (it stands in the `metric[<key>]` query parameter) and
     * once per page, Tabs and Cards included. A card with ranges may not sit in a modal or lazy
     * fragment, whose URL is not the page's, so its range could not be switched or kept.
     */
    public function registerMetric(string $key, bool $ranged): void
    {
        if (preg_match('/^[a-z0-9-]+$/', $key) !== 1) {
            throw $this->metricError($key, '的 key 只能用小寫英文字母、數字和連字號（它會出現在網址的 metric[<key>] 參數裡）。');
        }
        if (isset($this->metricKeys[$key])) {
            throw $this->metricError($key, '的 key 在同一頁重複了（Tabs、Card 裡的也算），每張指標卡的 key 要不同。');
        }
        if ($ranged && $this->inFragment()) {
            throw $this->metricError($key, '有切換區間，不能放在延遲載入的片段裡（那裡的網址不是頁面網址）；請拿掉 ranges()，或把卡片放在頁面本身。');
        }
        if ($ranged && $this->inModal()) {
            throw $this->metricError($key, '有切換區間，不能放在 Modal 裡；請拿掉 ranges()，或把卡片放在頁面本身。');
        }
        $this->metricKeys[$key] = true;
    }

    /** A declaration error of the metric card $key, naming where it stands: "<page>的指標卡「<key>」<problem>". */
    public function metricError(?string $key, string $problem): InvalidArgumentException
    {
        $where = match (true) {
            $this->title !== null => "頁面「{$this->title}」",
            $this->inFragment() => '延遲載入片段裡',
            default => '這個頁面',
        };

        return new InvalidArgumentException("{$where}的指標卡".($key !== null ? "「{$key}」" : '').$problem);
    }

    /** One child of a row column, card or content tab, as its schema node. */
    public function node(PageNode|Grid|Form $child): array
    {
        if ($child instanceof PageNode) {
            return $child->toNode($this);
        }

        return $child instanceof Grid ? $this->embedGrid($child) : $this->embedForm($child);
    }

    /**
     * Children of a row column, card, content tab, modal or fragment, as schema nodes: a widget
     * marked with a permission the user lacks is left out (spec §5.4).
     *
     * @param  list<PageNode|Grid|Form>  $children
     * @return list<array<string, mixed>>
     */
    public function nodes(array $children): array
    {
        $permissions = app(Permissions::class);

        return array_values(array_map(
            fn (PageNode|Grid|Form $child) => $this->node($child),
            array_filter($children, fn (PageNode|Grid|Form $child) => $permissions->showsNode($child, $this->request)),
        ));
    }

    /** Checks that need the whole page; Page::toSchema() calls it after the walk. */
    public function finish(): void
    {
        if (count($this->forms) < 2) {
            return;
        }
        $seen = [];
        foreach ($this->forms as $position => $form) {
            $id = $form->explicitId();
            if ($id === null) {
                throw new InvalidArgumentException('同一頁有兩個以上的表單時，每個表單都要用 Form::id() 指定 id（第 '.($position + 1).' 個表單沒有指定）。');
            }
            if (isset($seen[$id])) {
                throw new InvalidArgumentException("同一頁的表單 id「{$id}」重複了，每個表單要用 Form::id() 指定不同的 id。");
            }
            $seen[$id] = true;
        }
    }

    private function embedGrid(Grid $grid): array
    {
        if ($this->inModal()) {
            throw new InvalidArgumentException('Modal 裡不能放 Grid；Grid 只能放在列／欄、Card 或 Tabs 的內容分頁。');
        }
        if ($this->inFragment()) {
            throw new InvalidArgumentException('延遲載入的片段裡不能放 Grid；Grid 只能放在列／欄、Card 或 Tabs 的內容分頁。');
        }
        if ($this->grids >= 1) {
            throw new InvalidArgumentException('一個頁面最多只能有一個 Grid；請把其他列表改成 Table，或拆成不同頁面。');
        }
        $this->grids++;
        $this->embeddedGrid = $grid;
        if ($this->capture) {
            return ['type' => 'grid'];
        }
        // The grid's toolbar walks its static modal content in this context, so the page-wide
        // checks (tabs keys, rows depth) cover it too.
        $schema = $grid->toSchema($this->request, $this);
        unset($schema['type']);
        $this->gridSchema = $schema;

        return ['type' => 'grid'];
    }

    private function embedForm(Form $form): array
    {
        if ($this->inModal()) {
            throw new InvalidArgumentException('Modal 裡不能放表單；要在視窗裡編輯請改用 DialogForm。');
        }
        if ($this->inFragment()) {
            throw new InvalidArgumentException('延遲載入的片段裡不能放表單；要在視窗裡編輯請改用 DialogForm。');
        }
        $this->forms[] = $form;

        return ['type' => 'form']
            + ($this->capture ? [] : ['form' => $form->toSchema($this->request)])
            + ($form->afterDeclared() ? ['followAfter' => true] : []);
    }
}
