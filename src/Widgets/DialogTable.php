<?php

namespace Brume\Widgets;

use Brume\Grid\Tools\RowTool;
use Brume\Page\PageContext;
use Brume\Permissions\HasPermission;
use Closure;
use InvalidArgumentException;

/**
 * A trigger button that opens a dialog holding a lazily loaded Table. $url is a host route that
 * returns a Table (a Fragment of one node); it is asked for `?page=N` (1-based) and pages with
 * Table::page(). Not allowed inside lazy fragment content. In a Grid's rowActions() $url may be a
 * Closure, fn (Model $row): ?string, and key() and exposed() apply (see RowTool).
 */
class DialogTable implements Tool
{
    use HasPermission;
    use HasTrigger;
    use RowTool;

    protected const WIDGET = 'DialogTable';

    final public function __construct(protected string $label, protected string $title, protected string|Closure $url)
    {
        if (is_string($url)) {
            Guard::path(static::WIDGET, $url);
        }
    }

    public static function make(string $label, string $title, string|Closure $url): static
    {
        return new static($label, $title, $url);
    }

    public function toNode(PageContext $context): array
    {
        $this->refuseRowUrl();
        if ($context->inFragment()) {
            throw new InvalidArgumentException("DialogTable「{$this->label}」不能放在延遲載入的片段裡（含片段裡 Card 的工具列）。");
        }

        return ['type' => 'dialogTable', 'trigger' => $this->trigger(), 'title' => $this->title, 'url' => $this->url] + $this->sizeNode();
    }

    public function rowToolKind(): string
    {
        return 'dialogTable';
    }

    public function rowToolDef(string $key): array
    {
        return $this->rowToolBase($key) + ['title' => $this->title] + $this->sizeNode();
    }

    protected function rowToolUrlSource(): string|Closure|null
    {
        return $this->url;
    }

    protected function checkUrl(string $url): string
    {
        return Guard::path(static::WIDGET, $url);
    }
}
