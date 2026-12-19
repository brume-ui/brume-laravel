<?php

namespace Brume\Grid\Query;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/** Match exact string members of an array, including JSON1 on SQLite. */
final class JsonContains
{
    /**
     * @param  list<string>  $values
     */
    public static function apply(EloquentBuilder|QueryBuilder $query, string $column, array $values, bool $not = false): void
    {
        $base = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        $sqlite = $base->getConnection()->getDriverName() === 'sqlite';

        if ($sqlite && $values !== []) {
            $wrapped = $base->getGrammar()->wrap($column);
            $slots = implode(', ', array_fill(0, count($values), '?'));
            $exists = $not ? 'not exists' : 'exists';
            $query->whereRaw(
                "case when json_valid($wrapped) then json_type($wrapped) = 'array' and $exists (select 1 from json_each($wrapped) as brume_item where brume_item.type = 'text' and brume_item.value collate binary in ($slots)) else 0 end",
                $values,
            );

            return;
        }

        $any = function (EloquentBuilder|QueryBuilder $group) use ($column, $values) {
            foreach ($values as $value) {
                $group->orWhereJsonContains($column, $value);
            }
        };

        $not ? $query->whereNot($any) : $query->where($any);
    }
}
