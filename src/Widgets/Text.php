<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use Brume\Page\PageNode;

/** Inline plain text that can carry a tooltip. */
class Text implements PageNode
{
    protected ?string $tooltip = null;

    final public function __construct(protected string $text) {}

    public static function make(string $text): static
    {
        return new static($text);
    }

    public function tooltip(string $text): static
    {
        $this->tooltip = $text;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'text', 'text' => $this->text] + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : []);
    }
}
