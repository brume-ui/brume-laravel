<?php

namespace Brume\Page;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Closure;

/** The content of one row column. */
class Column
{
    /** @var list<PageNode|Grid|Form> */
    protected array $children = [];

    public function add(PageNode|Grid|Form ...$nodes): static
    {
        array_push($this->children, ...$nodes);

        return $this;
    }

    /** A row nested in this column; the Closure receives it. */
    public function row(Closure $columns): static
    {
        $row = new Row;
        $columns($row);
        $this->children[] = $row;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function toNodes(PageContext $context): array
    {
        return array_map(fn (PageNode|Grid|Form $child) => $context->node($child), $this->children);
    }
}
