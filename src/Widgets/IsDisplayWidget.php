<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;

trait IsDisplayWidget
{
    public function toNode(PageContext $context): array
    {
        return $this->node();
    }
}
