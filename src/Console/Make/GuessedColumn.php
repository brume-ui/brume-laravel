<?php

namespace Brume\Console\Make;

/**
 * What a generated Resource declares for one column. `form` is the field call after `$form->`
 * (null: not in the form; `commented`: written as a comment under its TODO); `grid` lists the chained
 * calls after `$grid->column(...)` (null: not in the grid).
 */
final class GuessedColumn
{
    /**
     * @param  list<string>|null  $grid
     */
    public function __construct(
        public readonly string $name,
        public readonly string $label,
        public readonly ?string $form,
        public readonly ?array $grid,
        public readonly bool $isKey,
        public readonly bool $isString,
        public readonly bool $trailing = false,
        public readonly ?string $todo = null,
        public readonly bool $commented = false,
        public readonly bool $usesOptionSource = false,
    ) {}
}
