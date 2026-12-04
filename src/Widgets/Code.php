<?php

namespace Brume\Widgets;

/** A monospaced code block with a copy button; no syntax colouring. */
class Code implements DisplayWidget
{
    use IsDisplayWidget;

    protected ?string $language = null;

    protected bool $lineNumbers = false;

    final public function __construct(protected string $code) {}

    public static function make(string $code): static
    {
        return new static($code);
    }

    public function language(string $language): static
    {
        $this->language = $language;

        return $this;
    }

    public function lineNumbers(bool $on = true): static
    {
        $this->lineNumbers = $on;

        return $this;
    }

    public function node(): array
    {
        return ['type' => 'code', 'code' => $this->code]
            + ($this->language !== null ? ['language' => $this->language] : [])
            + ($this->lineNumbers ? ['lineNumbers' => true] : []);
    }
}
