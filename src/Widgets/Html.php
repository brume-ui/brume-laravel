<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use Brume\Page\PageNode;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Rich copy. The only way HTML enters a page: like Form::html() it is not touched here, the front
 * end cleans it with the `brume.html` rules before drawing it.
 */
class Html implements PageNode
{
    final public function __construct(protected string|Htmlable $html) {}

    public static function make(string|Htmlable $html): static
    {
        return new static($html);
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'html', 'html' => $this->html instanceof Htmlable ? $this->html->toHtml() : $this->html];
    }
}
