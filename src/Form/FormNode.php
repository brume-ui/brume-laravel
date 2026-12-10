<?php

namespace Brume\Form;

use Brume\Form\Fields\Field;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** A structural node. Field names remain relative; their server-side paths are separate. */
class FormNode
{
    /** @param list<Field|FormNode> $children */
    public function __construct(public readonly string $type, protected array $attributes = [], protected array $children = []) {}

    public function mapFields(Closure $map): self
    {
        $copy = clone $this;
        $copy->children = array_map(fn ($node) => $node instanceof Field ? $map($node) : $node->mapFields($map), $this->children);

        return $copy;
    }

    public function attribute(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    /** @return list<Field|FormNode> */
    public function children(): array
    {
        return $this->children;
    }

    /** Group nodes only: the when() branches this group stands for, outermost first. */
    protected array $cascades = [];

    /**
     * Register a when() branch on every field below this node, however deep (never into a
     * repeater's rows), and on every group node below it, so a group always names the same
     * condition as its fields.
     */
    public function cascade(Field $source, Conditions $condition): void
    {
        if ($this->type === 'group') {
            array_unshift($this->cascades, ['source' => $source, 'condition' => $condition]);
        }
        foreach ($this->children as $child) {
            $child instanceof Field ? $child->addCascade($source, $condition) : $child->cascade($source, $condition);
        }
    }

    /** Point the branch sources at the copies of a copied declaration. */
    public function remapCascades(Closure $map): void
    {
        $this->cascades = array_map(fn ($c) => ['source' => $map($c['source'])] + $c, $this->cascades);
        foreach ($this->children as $child) {
            $child instanceof self && $child->remapCascades($map);
        }
    }

    /**
     * The one condition for a list of branches plus an optional own condition: for each branch the
     * source's effective showWhen (its own condition and the branches it sits in: a hidden source
     * hides its branches) and the branch condition. An `all` is spliced in and a repeated term kept once,
     * so the output stays flat.
     *
     * @param  list<array{source: Field, condition: Conditions}>  $cascades
     */
    public static function combined(array $cascades, ?array $own): ?array
    {
        $parts = [];
        $add = function (array $ast) use (&$parts): void {
            foreach ($ast['op'] === 'all' ? $ast['conditions'] : [$ast] as $term) {
                $parts[json_encode($term)] = $term;
            }
        };
        foreach ($cascades as $cascade) {
            if (($gate = $cascade['source']->gateWhen()) !== null) {
                $add($gate);
            }
            $add($cascade['condition']->jsonSerialize());
        }
        if ($own !== null) {
            $add($own);
        }

        return match (count($parts)) {
            0 => null,
            1 => reset($parts),
            default => Conditions::all(...array_map(Conditions::fromArray(...), array_values($parts)))->jsonSerialize(),
        };
    }

    /**
     * Replace group nodes by their children. A group only repeats what each field already carries,
     * so a table row (plain field columns only) can drop it without changing what is shown.
     *
     * @param  list<Field|FormNode>  $nodes
     * @return list<Field|FormNode>
     */
    public static function withoutGroups(array $nodes): array
    {
        $flat = [];
        foreach ($nodes as $node) {
            if ($node instanceof self && $node->type === 'group') {
                array_push($flat, ...self::withoutGroups($node->children));
            } else {
                $flat[] = $node;
            }
        }

        return $flat;
    }

    /** Null when the node chooses to leave itself out of the page (a button whose closure URL is unusable). */
    public function toSchema(?Model $record = null, ?Model $root = null): ?array
    {
        if ($this->type === 'row' && app()->environment('local')) {
            $width = array_sum(array_map(fn (Field $field) => $field->gridWidth(), $this->children));
            if ($width > 12) {
                throw new InvalidArgumentException('Form row widths exceed 12.');
            }
        }
        if ($this->type === 'html') {
            $html = $this->attributes['html'];
            $html = $html instanceof Closure ? $html($record) : $html;

            return ['type' => 'html', 'html' => $html instanceof Htmlable ? $html->toHtml() : (string) $html] + array_diff_key($this->attributes, ['html' => 1]);
        }
        $children = self::schemas($this->children, $record, $root);
        if ($this->type === 'group') {
            return ['type' => 'group', 'showWhen' => self::combined($this->cascades, null), 'children' => $children];
        }
        if ($this->type === 'column') {
            return $this->attributes + ['children' => $children];
        }

        return ['type' => $this->type] + $this->attributes + ($this->type === 'divider' ? [] : [$this->type === 'columns' ? 'columns' : 'children' => $children]);
    }

    /** @param list<Field|FormNode> $nodes */
    public static function schemas(array $nodes, ?Model $record, ?Model $root): array
    {
        $schemas = [];
        foreach ($nodes as $node) {
            if ($node instanceof Field && $node->omittedFromSchema($record)) {
                continue;
            }
            $schema = $node instanceof Field ? ['type' => 'field', 'field' => $node->schemaFor($record, $root)] : $node->toSchema($record, $root);
            if ($schema !== null) {
                $schemas[] = $schema;
            }
        }

        return $schemas;
    }
}
