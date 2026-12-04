<?php

namespace Brume\Widgets;

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Page\PageContext;
use Brume\Page\PageNode;
use InvalidArgumentException;

/**
 * Content tabs and link tabs. The selected content tab lives in the URL hash as
 * `#<tabs key>=<tab key>`, so both keys are restricted to letters, digits, "_" and "-".
 */
class Tabs implements PageNode
{
    /** @var array<string, array<string, mixed>> tab key => definition (children are resolved at serialisation) */
    protected array $tabs = [];

    /** @var array<string, int> */
    protected array $badges = [];

    /** @var array<string, string> */
    protected array $tooltips = [];

    final public function __construct(protected string $key)
    {
        Guard::hashKey('Tabs', $key, 'key');
    }

    public static function make(string $key): static
    {
        return new static($key);
    }

    /** A tab with content; it may hold a Grid or Form. */
    public function tab(string $key, string $label, PageNode|Grid|Form ...$children): static
    {
        $this->declare($key);
        $this->tabs[$key] = ['key' => $key, 'label' => $label, 'children' => $children];

        return $this;
    }

    /** A tab that navigates to $url. */
    public function link(string $key, string $label, string $url, bool $active = false): static
    {
        $this->declare($key);
        $this->tabs[$key] = ['key' => $key, 'label' => $label, 'href' => Guard::href('Tabs', $url)] + ($active ? ['active' => true] : []);

        return $this;
    }

    public function badge(string $tabKey, int $n): static
    {
        $this->badges[$tabKey] = $n;

        return $this;
    }

    public function tooltip(string $tabKey, string $text): static
    {
        $this->tooltips[$tabKey] = $text;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        if ($this->tabs === []) {
            throw new InvalidArgumentException("Tabs「{$this->key}」至少要有一個分頁，請用 tab() 或 link() 加入。");
        }
        foreach ([...array_keys($this->badges), ...array_keys($this->tooltips)] as $tabKey) {
            if (! isset($this->tabs[$tabKey])) {
                throw new InvalidArgumentException("Tabs「{$this->key}」沒有 key 為「{$tabKey}」的分頁，無法設定徽章或提示。");
            }
        }
        $context->registerTabsKey($this->key);

        $tabs = [];
        foreach ($this->tabs as $key => $tab) {
            $children = $tab['children'] ?? null;
            unset($tab['children']);
            $tabs[] = $tab
                + (isset($this->badges[$key]) ? ['badge' => $this->badges[$key]] : [])
                + (isset($this->tooltips[$key]) ? ['tooltip' => $this->tooltips[$key]] : [])
                + ($children !== null ? ['children' => array_map(fn (PageNode|Grid|Form $child) => $context->node($child), $children)] : []);
        }

        return ['type' => 'tabs', 'key' => $this->key, 'tabs' => $tabs];
    }

    private function declare(string $key): void
    {
        Guard::hashKey('Tabs', $key, '分頁 key');
        if (isset($this->tabs[$key])) {
            throw new InvalidArgumentException("Tabs「{$this->key}」的分頁 key「{$key}」重複了。");
        }
    }
}
