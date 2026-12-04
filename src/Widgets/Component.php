<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use Brume\Page\PageNode;
use Brume\Support\ComponentRef;

/**
 * A custom component registered in the frontend (`resources/js/brume/components.ts`), placed in a page
 * like a widget. The same reference `Dashboard::component()` and `Grid` cells use.
 */
class Component implements PageNode
{
    /** @param  array<string, mixed>  $props */
    final public function __construct(protected string $name, protected array $props = []) {}

    /** @param  array<string, mixed>  $props */
    public static function make(string $name, array $props = []): static
    {
        return new static($name, $props);
    }

    public function toNode(PageContext $context): array
    {
        return ComponentRef::make($this->name, $this->props);
    }
}
