<?php

namespace Brume\Widgets;

/**
 * The button that opens a Modal, DialogForm or DialogTable (the schema's `trigger`) and the dialog size.
 * The using class names itself in $widget for the declaration errors.
 */
trait HasTrigger
{
    protected ?string $icon = null;

    protected ?string $variant = null;

    protected ?string $tooltip = null;

    protected ?string $size = null;

    public function icon(string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function variant(string $variant): static
    {
        $this->variant = Guard::variant(static::WIDGET, $variant);

        return $this;
    }

    public function tooltip(string $text): static
    {
        $this->tooltip = $text;

        return $this;
    }

    /** @param 'sm'|'md'|'lg' $size */
    public function size(string $size): static
    {
        $this->size = Guard::size(static::WIDGET, $size);

        return $this;
    }

    /** @return array<string, string> */
    protected function trigger(): array
    {
        return ['label' => $this->label]
            + ($this->icon !== null ? ['icon' => $this->icon] : [])
            + ($this->variant !== null ? ['variant' => $this->variant] : [])
            + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : []);
    }

    /** @return array<string, string> */
    protected function sizeNode(): array
    {
        return $this->size !== null ? ['size' => $this->size] : [];
    }
}
