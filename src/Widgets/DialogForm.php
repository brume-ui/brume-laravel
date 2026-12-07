<?php

namespace Brume\Widgets;

use Brume\Grid\Tools\RowTool;
use Brume\Page\PageContext;
use Brume\Permissions\HasPermission;
use Closure;

/**
 * A trigger button that opens a form in a dialog. $url is a host route that answers with a Form
 * (the way a Resource's create/edit routes do, so `X-Brume-Form: 1` gives the form as JSON); it loads
 * and submits like a modal form of a Grid. In a Grid's rowActions() $url may be a Closure,
 * fn (Model $row): ?string, and key() and exposed() apply (see RowTool).
 */
class DialogForm implements Tool
{
    use HasPermission;
    use HasTrigger;
    use RowTool;

    protected const WIDGET = 'DialogForm';

    final public function __construct(protected string $label, protected string|Closure $url)
    {
        if (is_string($url)) {
            Guard::path(static::WIDGET, $url);
        }
    }

    public static function make(string $label, string|Closure $url): static
    {
        return new static($label, $url);
    }

    public function toNode(PageContext $context): array
    {
        $this->refuseRowUrl();

        return ['type' => 'dialogForm', 'trigger' => $this->trigger(), 'url' => $this->url] + $this->sizeNode();
    }

    public function rowToolKind(): string
    {
        return 'dialogForm';
    }

    public function rowToolDef(string $key): array
    {
        return $this->rowToolBase($key) + $this->sizeNode();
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
