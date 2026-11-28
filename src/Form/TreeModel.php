<?php

namespace Brume\Form;

use InvalidArgumentException;

/**
 * The checkbox tree's rules, mirrored from the browser (`checkbox-tree-model.ts`, shared cases in
 * `fixtures/tree/canonical.json`). Options are a flat depth-first list of
 * `{value, label, depth, disabled?}`: depth 0 is a root and each depth is at most the previous
 * plus one. A node is a parent when the next option is deeper, otherwise a leaf.
 *
 * A node is locked in `leaves` and `all` when it or an ancestor is disabled, in `independent`
 * only when it is disabled itself. A locked leaf already in the value stays; expansion of a
 * parent never adds one.
 */
final class TreeModel
{
    public const MAX_OPTIONS = 2000;

    public const MAX_DEPTH = 20;

    /** Value ids in the order of the options, without duplicates and without unknown ids. */
    public static function canonical(array $options, array $value, string $mode): array
    {
        $n = count($options);
        $end = array_fill(0, $n, $n);
        $parent = array_fill(0, $n, -1);
        $isParent = array_fill(0, $n, false);
        $locked = array_fill(0, $n, false);
        $index = [];
        $stack = [];
        $options = array_values($options);
        for ($i = 0; $i < $n; $i++) {
            while ($stack !== [] && $options[$stack[count($stack) - 1]]['depth'] >= $options[$i]['depth']) {
                $end[array_pop($stack)] = $i;
            }
            $p = $stack === [] ? -1 : $stack[count($stack) - 1];
            $parent[$i] = $p;
            if ($p >= 0) {
                $isParent[$p] = true;
            }
            $locked[$i] = ($options[$i]['disabled'] ?? false) || ($mode !== 'independent' && $p >= 0 && $locked[$p]);
            $index[$options[$i]['value']] ??= $i;
            $stack[] = $i;
        }
        $on = array_fill(0, $n, false);
        foreach ($value as $id) {
            if (is_string($id) && isset($index[$id])) {
                $on[$index[$id]] = true;
            }
        }
        if ($mode === 'independent') {
            return array_values(array_map(fn ($i) => $options[$i]['value'], array_filter(array_keys($options), fn ($i) => $on[$i])));
        }
        // Parents expand to their unlocked leaves.
        $leaf = array_fill(0, $n, false);
        for ($i = 0; $i < $n; $i++) {
            if (! $on[$i]) {
                continue;
            }
            if (! $isParent[$i]) {
                $leaf[$i] = true;

                continue;
            }
            for ($j = $i + 1; $j < $end[$i]; $j++) {
                if (! $isParent[$j] && ! $locked[$j]) {
                    $leaf[$j] = true;
                }
            }
        }
        $full = [];
        if ($mode === 'all') {
            // A parent is in when all of its leaves are, locked ones included.
            $present = $total = [0];
            for ($i = 0; $i < $n; $i++) {
                $total[] = $total[$i] + ($isParent[$i] ? 0 : 1);
                $present[] = $present[$i] + (! $isParent[$i] && $leaf[$i] ? 1 : 0);
            }
            for ($i = 0; $i < $n; $i++) {
                $full[$i] = $isParent[$i] && $present[$end[$i]] - $present[$i + 1] === $total[$end[$i]] - $total[$i + 1];
            }
        }
        $result = [];
        for ($i = 0; $i < $n; $i++) {
            if ($isParent[$i] ? ($full[$i] ?? false) : $leaf[$i]) {
                $result[] = $options[$i]['value'];
            }
        }

        return $result;
    }

    /** @return list<string> the ids that are not an option */
    public static function unknown(array $options, array $value): array
    {
        $known = array_flip(array_column($options, 'value'));

        return array_values(array_filter($value, fn ($id) => ! is_string($id) || ! isset($known[$id])));
    }

    /** Declaration errors: a list that breaks the invariants never reaches the client. */
    public static function assertOptions(array $options): void
    {
        if (count($options) > self::MAX_OPTIONS) {
            throw new InvalidArgumentException('A tree holds at most '.self::MAX_OPTIONS.' nodes.');
        }
        $seen = [];
        $previous = -1;
        foreach (array_values($options) as $i => $option) {
            $depth = $option['depth'] ?? null;
            if (! is_string($option['value'] ?? null) || ! is_int($depth) || $depth < 0 || $depth > self::MAX_DEPTH) {
                throw new InvalidArgumentException('Tree node '.$i.' needs a string value and a depth from 0 to '.self::MAX_DEPTH.'.');
            }
            if ($depth > $previous + 1) {
                throw new InvalidArgumentException('Tree node '.$option['value'].' is deeper than its predecessor allows.');
            }
            if (isset($seen[$option['value']])) {
                throw new InvalidArgumentException('Duplicate tree node id: '.$option['value']);
            }
            $seen[$option['value']] = true;
            $previous = $depth;
        }
    }

    /**
     * Flat depth-first options from rows. A parent that is empty, the root id or unknown makes
     * a root; children keep the order of the rows. A cycle throws, naming its ids.
     *
     * @param  iterable<mixed>  $rows  arrays or objects
     */
    public static function fromRows(iterable $rows, string $idColumn, string $titleColumn, string $parentColumn, string|int|null $rootParentId, ?string $disabledColumn = null): array
    {
        $nodes = [];
        foreach ($rows as $row) {
            $id = data_get($row, $idColumn);
            if ($id === null || $id === '') {
                continue;
            }
            if (! is_scalar($id)) {
                throw new InvalidArgumentException('Tree ids must be strings or numbers.');
            }
            $id = (string) $id;
            if (isset($nodes[$id])) {
                throw new InvalidArgumentException('Duplicate tree node id: '.$id);
            }
            if (count($nodes) >= self::MAX_OPTIONS) {
                throw new InvalidArgumentException('A tree holds at most '.self::MAX_OPTIONS.' nodes.');
            }
            $parent = data_get($row, $parentColumn);
            $nodes[$id] = [
                'label' => (string) data_get($row, $titleColumn),
                'parent' => is_scalar($parent) && $parent !== '' ? (string) $parent : null,
                'disabled' => $disabledColumn !== null && (bool) data_get($row, $disabledColumn),
            ];
        }
        $children = ['' => []];
        foreach ($nodes as $id => $node) {
            $parent = $node['parent'];
            $root = $parent === null || ($rootParentId !== null && $parent === (string) $rootParentId) || ! isset($nodes[$parent]);
            $children[$root ? '' : $parent][] = (string) $id;
        }
        $options = [];
        $stack = array_map(fn ($id) => [$id, 0], array_reverse($children['']));
        while ($stack !== []) {
            [$id, $depth] = array_pop($stack);
            $options[] = ['value' => $id, 'label' => $nodes[$id]['label'], 'depth' => $depth] + ($nodes[$id]['disabled'] ? ['disabled' => true] : []);
            foreach (array_reverse($children[$id] ?? []) as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
        if (count($options) < count($nodes)) {
            throw new InvalidArgumentException('Tree rows form a cycle: '.implode(', ', self::cycle($nodes, array_flip(array_column($options, 'value')))));
        }
        self::assertOptions($options);

        return $options;
    }

    /** The ids on the cycles among the nodes the walk from the roots never reached. */
    private static function cycle(array $nodes, array $reached): array
    {
        $members = [];
        foreach (array_keys($nodes) as $start) {
            if (isset($reached[$start])) {
                continue;
            }
            $path = [];
            for ($id = (string) $start; ! isset($path[$id]) && isset($nodes[$id]); $id = $nodes[$id]['parent']) {
                $path[$id] = true;
            }
            // The walk ended on a repeat (a cycle) or at a descendant of one that is already known.
            if (isset($path[$id])) {
                $order = array_map('strval', array_keys($path));
                foreach (array_slice($order, (int) array_search((string) $id, $order, true)) as $member) {
                    $members[$member] = true;
                }
            }
        }

        return array_map('strval', array_keys($members));
    }
}
