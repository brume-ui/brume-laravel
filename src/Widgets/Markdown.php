<?php

namespace Brume\Widgets;

/** Markdown source, drawn by the Markdown renderer (raw HTML in it shows as text). */
class Markdown implements DisplayWidget
{
    use IsDisplayWidget;

    final public function __construct(protected string $text) {}

    public static function make(string $text): static
    {
        return new static($text);
    }

    public function node(): array
    {
        return ['type' => 'markdown', 'text' => $this->text];
    }
}
