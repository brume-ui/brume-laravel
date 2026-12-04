<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use InvalidArgumentException;

/**
 * A trigger button that opens a dialog holding a lazily loaded Table. $url is a host route that
 * returns a Table (a Fragment of one node); it is asked for `?page=N` (1-based) and pages with
 * Table::page(). Not allowed inside lazy fragment content.
 */
class DialogTable implements Tool
{
    use HasTrigger;

    protected const WIDGET = 'DialogTable';

    final public function __construct(protected string $label, protected string $title, protected string $url)
    {
        Guard::href(static::WIDGET, $url);
    }

    public static function make(string $label, string $title, string $url): static
    {
        return new static($label, $title, $url);
    }

    public function toNode(PageContext $context): array
    {
        if ($context->inFragment()) {
            throw new InvalidArgumentException("DialogTable「{$this->label}」不能放在延遲載入的片段裡（含片段裡 Card 的工具列）。");
        }

        return ['type' => 'dialogTable', 'trigger' => $this->trigger(), 'title' => $this->title, 'url' => $this->url] + $this->sizeNode();
    }
}
