<?php

namespace Brume\Tests\Support;

/**
 * The hand-written list rules of @brume-ui/brume-schema (`validateListRules`, docs/pages.md
 * "列表規則" 1–5) that v0.json cannot express: the toolbar's action references, the row tools'
 * keys, rowOrder and `_meta.tools`. JsonSchema::errors() checks the shapes; this checks the rest.
 */
final class ListRules
{
    /**
     * @param  array<string, mixed>  $list  a `list` page or `page.grid`
     * @return list<string> empty when every rule holds
     */
    public static function errors(array $list): array
    {
        $errors = [];
        $toolKeys = array_column($list['actions']['tools'], 'key');
        $seen = [];

        foreach ($list['toolbar'] ?? [] as $i => $node) {
            $refs = match ($node['type']) {
                'action' => [$node['key']],
                'dropdown' => array_column(array_filter($node['items'], fn (array $item) => $item['type'] === 'action'), 'key'),
                default => [],
            };

            foreach ($refs as $key) {
                if (! in_array($key, $toolKeys, true)) {
                    $errors[] = "/toolbar/{$i}: action「{$key}」is not in actions.tools";
                }
                if (isset($seen[$key])) {
                    $errors[] = "/toolbar/{$i}: action「{$key}」is referenced twice";
                }
                $seen[$key] = true;
            }

            if ($node['type'] === 'modal' && isset($node['children']) === isset($node['lazyUrl'])) {
                $errors[] = "/toolbar/{$i}: a modal has exactly one of children and lazyUrl";
            }
        }

        $rowKeys = array_column($list['actions']['row'], 'key');
        $defs = $list['rowTools'] ?? [];
        $rowToolKeys = array_column($defs, 'key');

        if (count(array_unique($rowToolKeys)) !== count($rowToolKeys)) {
            $errors[] = '/rowTools: duplicate key';
        }
        if (array_intersect($rowToolKeys, $rowKeys) !== []) {
            $errors[] = '/rowTools: a key is also in actions.row';
        }
        foreach ($defs as $i => $def) {
            if (in_array($def['kind'], ['modal', 'dialogTable'], true) && ! isset($def['title'])) {
                $errors[] = "/rowTools/{$i}: {$def['kind']} needs a title";
            }
        }

        if (isset($list['rowOrder'])) {
            $order = $list['rowOrder'];
            $all = [...$rowKeys, ...$rowToolKeys];
            sort($order);
            sort($all);
            if ($order !== $all) {
                $errors[] = '/rowOrder: not a permutation of actions.row and rowTools keys';
            }
        }

        foreach ($list['rows'] as $r => $row) {
            foreach (array_keys($row['_meta']['tools'] ?? []) as $key) {
                if (! in_array($key, $rowToolKeys, true)) {
                    $errors[] = "/rows/{$r}/_meta/tools: 「{$key}」is not a row tool";
                }
            }
        }

        return $errors;
    }
}
