<?php

namespace Brume\Widgets;

use Brume\Grid\Tools\RowTool;
use Brume\Page\PageContext;
use Brume\Permissions\HasPermission;
use Closure;

/**
 * A link styled as a button. In a Grid's rowActions() the URL may be a Closure,
 * fn (Model $row): ?string, and key() and exposed() apply (see RowTool).
 */
class Button implements Tool
{
    use HasPermission;
    use RowTool;

    protected const WIDGET = 'Button';

    protected bool $newTab = false;

    protected ?string $icon = null;

    protected ?string $variant = null;

    protected ?string $tooltip = null;

    final public function __construct(protected string $label, protected string|Closure $url)
    {
        if (is_string($url)) {
            Guard::href(static::WIDGET, $url);
        }
    }

    public static function make(string $label, string|Closure $url): static
    {
        return new static($label, $url);
    }

    public function newTab(bool $on = true): static
    {
        $this->newTab = $on;

        return $this;
    }

    /** A lucide icon name in kebab-case, e.g. 'plus'. */
    public function icon(string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    /** Not shown on a row tool (a row's menu and buttons have one style). */
    public function variant(string $variant): static
    {
        $this->variant = Guard::variant(static::WIDGET, $variant);

        return $this;
    }

    public function tooltip(string $text): static
    {
        $this->tooltip = $text;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        $this->refuseRowUrl();

        return ['type' => 'button', 'label' => $this->label, 'href' => $this->url]
            + ($this->newTab ? ['newTab' => true] : [])
            + ($this->variant !== null ? ['variant' => $this->variant] : [])
            + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : [])
            + ($this->icon !== null ? ['icon' => $this->icon] : []);
    }

    public function rowToolKind(): string
    {
        return 'link';
    }

    public function rowToolDef(string $key): array
    {
        return $this->rowToolBase($key) + ($this->newTab ? ['newTab' => true] : []);
    }

    protected function rowToolUrlSource(): string|Closure|null
    {
        return $this->url;
    }

    protected function checkUrl(string $url): string
    {
        return Guard::href(static::WIDGET, $url);
    }
}
