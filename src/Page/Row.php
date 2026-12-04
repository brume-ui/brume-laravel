<?php

namespace Brume\Page;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Closure;
use InvalidArgumentException;

/** A row of up to twelve columns whose widths are 1 to 12 grid units; below the md breakpoint they stack. */
class Row implements PageNode
{
    /** @var list<array{width: int, column: Column}> */
    protected array $columns = [];

    public static function make(): static
    {
        return new static;
    }

    /** A Closure argument receives the Column to fill; any other argument is added to it as is. */
    public function column(int $width, PageNode|Grid|Form|Closure ...$content): static
    {
        if ($width < 1 || $width > 12) {
            throw new InvalidArgumentException("Row 的欄寬必須是 1 到 12 的整數，收到 {$width}。");
        }
        if (count($this->columns) >= 12) {
            throw new InvalidArgumentException('Row 最多只能有 12 欄。');
        }
        $column = new Column;
        foreach ($content as $item) {
            $item instanceof Closure ? $item($column) : $column->add($item);
        }
        $this->columns[] = ['width' => $width, 'column' => $column];

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        if ($this->columns === []) {
            throw new InvalidArgumentException('Row 至少要有一欄，請用 column() 加入內容。');
        }

        return $context->withinRow(fn () => [
            'type' => 'row',
            'columns' => array_map(fn (array $entry) => ['width' => $entry['width'], 'children' => $entry['column']->toNodes($context)], $this->columns),
        ]);
    }
}
