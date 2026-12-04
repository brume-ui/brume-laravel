<?php

namespace Brume\Page;

/**
 * Something that can stand in a page body: it serialises to one `PageNode` of the schema.
 * Grid and Form are not PageNodes themselves; PageContext::node() turns them into the `grid` marker
 * and the embedded `form` node.
 */
interface PageNode
{
    /** @return array<string, mixed> */
    public function toNode(PageContext $context): array;
}
