<?php

namespace Brume\Widgets;

/** A lighter notice than Alert (a colour bar on the left, no fill). */
class Callout implements DisplayWidget
{
    use IsDisplayWidget;

    protected string $tone = 'info';

    final public function __construct(protected string $text, protected ?string $title = null) {}

    public static function make(string $text, ?string $title = null): static
    {
        return new static($text, $title);
    }

    public function tone(string $tone): static
    {
        $this->tone = Guard::tone('Callout', $tone);

        return $this;
    }

    public function node(): array
    {
        return ['type' => 'callout', 'tone' => $this->tone]
            + ($this->title !== null ? ['title' => $this->title] : [])
            + ['text' => $this->text];
    }
}
