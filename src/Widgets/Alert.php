<?php

namespace Brume\Widgets;

/** A notice. Text and title are plain text. */
class Alert implements DisplayWidget
{
    use IsDisplayWidget;

    protected string $tone = 'info';

    protected bool $dismissible = false;

    final public function __construct(protected string $text, protected ?string $title = null) {}

    public static function make(string $text, ?string $title = null): static
    {
        return new static($text, $title);
    }

    public function info(): static
    {
        $this->tone = 'info';

        return $this;
    }

    public function success(): static
    {
        $this->tone = 'success';

        return $this;
    }

    public function warning(): static
    {
        $this->tone = 'warning';

        return $this;
    }

    public function danger(): static
    {
        $this->tone = 'danger';

        return $this;
    }

    /** Any of the six tones of the schema: neutral, accent, success, warning, danger or info. */
    public function tone(string $tone): static
    {
        $this->tone = Guard::tone('Alert', $tone);

        return $this;
    }

    /** The reader can close it; the choice is not remembered. */
    public function dismissible(bool $on = true): static
    {
        $this->dismissible = $on;

        return $this;
    }

    public function node(): array
    {
        return ['type' => 'alert', 'tone' => $this->tone]
            + ($this->title !== null ? ['title' => $this->title] : [])
            + ['text' => $this->text]
            + ($this->dismissible ? ['dismissible' => true] : []);
    }
}
