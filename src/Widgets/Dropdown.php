<?php

namespace Brume\Widgets;

use Brume\Page\PageContext;
use InvalidArgumentException;

/** A button that opens a menu of links. It runs no server action. */
class Dropdown implements Tool
{
    protected ?string $icon = null;

    protected ?string $variant = null;

    protected ?string $tooltip = null;

    /** @var list<array<string, mixed>> */
    protected array $items = [];

    /** @var list<string> */
    protected array $disabled = [];

    final public function __construct(protected string $label) {}

    public static function make(string $label): static
    {
        return new static($label);
    }

    public function icon(string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function variant(string $variant): static
    {
        $this->variant = Guard::variant('Dropdown', $variant);

        return $this;
    }

    public function tooltip(string $text): static
    {
        $this->tooltip = $text;

        return $this;
    }

    public function link(string $label, string $url, bool $newTab = false): static
    {
        $this->items[] = ['type' => 'link', 'label' => $label, 'href' => Guard::href('Dropdown', $url)] + ($newTab ? ['newTab' => true] : []);

        return $this;
    }

    public function divider(): static
    {
        $this->items[] = ['type' => 'divider'];

        return $this;
    }

    /** Grey out the link item labelled $label. */
    public function disabled(string $label): static
    {
        $this->disabled[] = $label;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        $items = $this->items;
        foreach ($this->disabled as $label) {
            $found = false;
            foreach ($items as $i => $item) {
                if ($item['type'] === 'link' && $item['label'] === $label) {
                    $items[$i]['disabled'] = true;
                    $found = true;
                }
            }
            if (! $found) {
                throw new InvalidArgumentException("Dropdown「{$this->label}」沒有名為「{$label}」的連結項目，無法停用。");
            }
        }

        return [
            'type' => 'dropdown',
            'trigger' => ['label' => $this->label]
                + ($this->icon !== null ? ['icon' => $this->icon] : [])
                + ($this->variant !== null ? ['variant' => $this->variant] : [])
                + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : []),
            'items' => $items,
        ];
    }
}
