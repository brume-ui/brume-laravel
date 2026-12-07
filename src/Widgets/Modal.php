<?php

namespace Brume\Widgets;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Grid\Tools\RowTool;
use Brume\Page\PageContext;
use Brume\Page\PageNode;
use Brume\Permissions\HasPermission;
use Closure;
use InvalidArgumentException;

/**
 * A trigger button that opens a dialog. The content is either static (body(): sent with the page,
 * so no Grid or Form in it; use DialogForm to edit in a dialog) or lazy (lazy(): fetched from a host
 * route that answers a Fragment when the dialog opens). In a Grid's rowActions() it must be lazy, its
 * URL may be a Closure, fn (Model $row): ?string, and key() and exposed() apply (see RowTool).
 */
class Modal implements Tool
{
    use HasPermission;
    use HasTrigger;
    use RowTool;

    protected const WIDGET = 'Modal';

    /** @var list<PageNode|Grid|Form>|null */
    protected ?array $body = null;

    protected string|Closure|null $lazyUrl = null;

    final public function __construct(protected string $label, protected string $title) {}

    public static function make(string $label, string $title): static
    {
        return new static($label, $title);
    }

    /** Static content, sent with the page. */
    public function body(PageNode|Grid|Form ...$children): static
    {
        if ($this->lazyUrl !== null) {
            throw new InvalidArgumentException("Modal「{$this->label}」已經用 lazy() 設定了延遲載入，不能再同時設定 body()。");
        }
        $this->body = [...($this->body ?? []), ...$children];

        return $this;
    }

    /** Content fetched from $url when the dialog opens; the route answers with Fragment::make(...). */
    public function lazy(string|Closure $url): static
    {
        if ($this->body !== null) {
            throw new InvalidArgumentException("Modal「{$this->label}」已經用 body() 設定了靜態內容，不能再同時設定 lazy()。");
        }
        $this->lazyUrl = is_string($url) ? Guard::path(static::WIDGET, $url) : $url;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        if ($this->body === null && $this->lazyUrl === null) {
            throw new InvalidArgumentException("Modal「{$this->label}」沒有內容，請用 body() 放入節點，或用 lazy() 指定延遲載入的網址。");
        }
        $this->refuseRowUrl();
        if ($this->lazyUrl !== null && $context->inFragment()) {
            throw new InvalidArgumentException("Modal「{$this->label}」是延遲載入的，而延遲載入的片段裡不能再放延遲 Modal；請改用靜態 body()。");
        }

        return ['type' => 'modal', 'trigger' => $this->trigger(), 'title' => $this->title]
            + $this->sizeNode()
            + ($this->lazyUrl !== null
                ? ['lazyUrl' => $this->lazyUrl]
                : ['children' => $context->withinModal(fn () => $context->nodes($this->body))]);
    }

    /** @internal whether the content is fetched with lazy() (the only kind a row tool may have) */
    public function isLazy(): bool
    {
        return $this->lazyUrl !== null;
    }

    public function rowToolKind(): string
    {
        return 'modal';
    }

    public function rowToolDef(string $key): array
    {
        return $this->rowToolBase($key) + ['title' => $this->title] + $this->sizeNode();
    }

    protected function rowToolUrlSource(): string|Closure|null
    {
        return $this->lazyUrl;
    }

    protected function checkUrl(string $url): string
    {
        return Guard::path(static::WIDGET, $url);
    }
}
