<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;

/** A link styled as a button. */
class Button implements Tool
{
    protected bool $newTab = false;

    protected ?string $variant = null;

    protected ?string $tooltip = null;

    final public function __construct(protected string $label, protected string $url)
    {
        Guard::href('Button', $url);
    }

    public static function make(string $label, string $url): static
    {
        return new static($label, $url);
    }

    public function newTab(bool $on = true): static
    {
        $this->newTab = $on;

        return $this;
    }

    public function variant(string $variant): static
    {
        $this->variant = Guard::variant('Button', $variant);

        return $this;
    }

    public function tooltip(string $text): static
    {
        $this->tooltip = $text;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'button', 'label' => $this->label, 'href' => $this->url]
            + ($this->newTab ? ['newTab' => true] : [])
            + ($this->variant !== null ? ['variant' => $this->variant] : [])
            + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : []);
    }
}
