<?php

namespace Brume\Widgets;

use Brume\Page\PageNode;

/**
 * A widget with no children and no page state (Alert, Callout, Markdown, Code, Table): the same node
 * stands in a page body and, through Form::widget(), in a form layout.
 */
interface DisplayWidget extends PageNode
{
    /** @return array<string, mixed> */
    public function node(): array;
}
