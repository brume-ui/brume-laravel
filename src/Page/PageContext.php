<?php

namespace Brume\Page;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * State of one Page::toSchema() walk: where the walk is (row depth, modal, fragment) and what has
 * been seen so far (the one Grid, the forms, the tabs keys), so a declaration error is thrown at the
 * place it is made. Rows nest at most MAX_ROW_DEPTH deep.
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

    private ?Grid $embeddedGrid = null;

    /**
     * $capture: walk only to find the Grid (an endpoint request). The Grid is recorded without being
     * serialised and forms are not serialised, so nothing but the Grid's own endpoint work is done.
     */
    public function __construct(private readonly Request $request, private readonly bool $capture = false) {}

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

    /** One child of a row column, card or content tab, as its schema node. */
    public function node(PageNode|Grid|Form $child): array
    {
        if ($child instanceof PageNode) {
            return $child->toNode($this);
        }

        return $child instanceof Grid ? $this->embedGrid($child) : $this->embedForm($child);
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
