<?php

namespace Brume\Widgets;

use Brume\Page\PageNode;
use Illuminate\Contracts\Support\Responsable;

/**
 * A widget with no children and no page state (Alert, Callout, Markdown, Code, Table): the same node
 * stands in a page body and, through Form::widget(), in a form layout. Returned from a lazy route
 * it answers as a one-node Fragment.
 */
interface DisplayWidget extends PageNode, Responsable
{
    /** @return array<string, mixed> */
    public function node(): array;
}
