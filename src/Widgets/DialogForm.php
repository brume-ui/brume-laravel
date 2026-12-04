<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;

/**
 * A trigger button that opens a form in a dialog. $url is a host route that answers with a Form
 * (the way a Resource's create/edit routes do, so `X-Brume-Form: 1` gives the form as JSON); it loads
 * and submits like a modal form of a Grid.
 */
class DialogForm implements Tool
{
    use HasTrigger;

    protected const WIDGET = 'DialogForm';

    final public function __construct(protected string $label, protected string $url)
    {
        Guard::href(static::WIDGET, $url);
    }

    public static function make(string $label, string $url): static
    {
        return new static($label, $url);
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'dialogForm', 'trigger' => $this->trigger(), 'url' => $this->url] + $this->sizeNode();
    }
}
