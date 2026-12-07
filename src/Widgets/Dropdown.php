<?php

namespace Brume\Widgets;

use Brume\Grid\Actions\Action;
use Brume\Page\PageContext;
use Brume\Permissions\HasPermission;
use InvalidArgumentException;

/**
 * A button that opens a menu of links. In a Grid's tools() it may also hold that grid's tool Actions
 * (action()); anywhere else it runs no server action.
 */
class Dropdown implements Tool
{
    use HasPermission;

    protected ?string $icon = null;

    protected ?string $variant = null;

    protected ?string $tooltip = null;

    /** @var list<array<string, mixed>> */
    protected array $items = [];

    /** @var list<string> */
    protected array $disabled = [];

    /** @var list<Action> */
    protected array $actions = [];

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

    /**
     * A tool Action of the Grid whose tools() holds this dropdown, run on its action endpoint with
     * its confirm() and form() as usual. Only in a Grid toolbar: elsewhere toNode() throws.
     */
    public function action(Action $action): static
    {
        $this->items[] = ['type' => 'action', 'key' => $action->key()];
        $this->actions[] = $action;

        return $this;
    }

    /**
     * @internal the actions added with action(), in order
     *
     * @return list<Action>
     */
    public function actions(): array
    {
        return $this->actions;
    }

    /** Grey out the link item labelled $label. */
    public function disabled(string $label): static
    {
        $this->disabled[] = $label;

        return $this;
    }

    public function toNode(PageContext $context): array
    {
        if ($this->actions !== [] && ! $context->inGridToolbar()) {
            throw new InvalidArgumentException(sprintf(
                'Dropdown「%s」裡有 action()（%s）：下拉裡的動作只能放在 Grid 的 tools() 工具列，由那個列表的動作端點執行。這裡請拿掉 action()，或改用 link()。',
                $this->label, implode('、', array_map(fn (Action $action) => $action->key(), $this->actions)),
            ));
        }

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
