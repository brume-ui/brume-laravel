<?php

namespace Brume\Widgets;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Page\PageContext;
use Brume\Page\PageNode;
use InvalidArgumentException;

/** A card with an optional title bar. It may hold a Grid or Form. */
class Card implements PageNode
{
    protected ?string $description = null;

    protected ?string $tone = null;

    protected bool $collapsible = false;

    protected bool $collapsed = false;

    protected bool $flush = false;

    /** @var list<Tool> */
    protected array $tools = [];

    /** @var list<PageNode|Grid|Form> */
    protected array $children;

    final public function __construct(protected ?string $title = null, PageNode|Grid|Form ...$children)
    {
        $this->children = array_values($children);
    }

    public static function make(?string $title = null, PageNode|Grid|Form ...$children): static
    {
        return new static($title, ...$children);
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    /** The colour bar along the top edge. */
    public function tone(string $tone): static
    {
        $this->tone = Guard::tone('Card', $tone);

        return $this;
    }

    /** The body folds away under the title; $collapsed is only the initial state. */
    public function collapsible(bool $collapsed = false): static
    {
        $this->collapsible = true;
        $this->collapsed = $collapsed;

        return $this;
    }

    /** No inner padding (for a table). */
    public function flush(bool $on = true): static
    {
        $this->flush = $on;

        return $this;
    }

    /** Buttons and dropdowns at the right of the title bar. */
    public function tools(PageNode ...$tools): static
    {
        foreach ($tools as $tool) {
            if (! $tool instanceof Tool) {
                throw new InvalidArgumentException('Card 的工具列只能放 Button、Dropdown、Modal、DialogForm 或 DialogTable，收到 '.$tool::class.'。');
            }
            $this->tools[] = $tool;
        }

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        return ['type' => 'card']
            + ($this->title !== null ? ['title' => $this->title] : [])
            + ($this->description !== null ? ['description' => $this->description] : [])
            + ($this->tone !== null ? ['tone' => $this->tone] : [])
            + ($this->collapsible ? ['collapsible' => true] : [])
            + ($this->collapsed ? ['collapsed' => true] : [])
            + ($this->flush ? ['flush' => true] : [])
            + ($this->tools !== [] ? ['tools' => array_map(fn (Tool $tool) => $tool->toNode($context), $this->tools)] : [])
            + ['children' => array_map(fn (PageNode|Grid|Form $child) => $context->node($child), $this->children)];
    }
}
