<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use Brume\Page\PageNode;

class Divider implements PageNode
{
    final public function __construct(protected ?string $label = null) {}

    public static function make(?string $label = null): static
    {
        return new static($label);
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'divider'] + ($this->label !== null ? ['label' => $this->label] : []);
    }
}
