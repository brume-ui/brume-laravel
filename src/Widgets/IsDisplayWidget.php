<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;

trait IsDisplayWidget
{
    public function toNode(PageContext $context): array
    {
        return $this->node();
    }

    /** As the answer of a lazy Modal route: a Fragment of this one node. */
    public function toResponse($request)
    {
        return Fragment::make($this)->toResponse($request);
    }
}
