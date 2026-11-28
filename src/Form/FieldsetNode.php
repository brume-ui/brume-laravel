<?php

namespace Brume\Form;

/** A collapsible group of fields. Layout only: it has no value and field paths stay as declared. */
class FieldsetNode extends FormNode
{
    /** @param list<Fields\Field|FormNode> $children */
    public function __construct(string $key, string $title, array $children)
    {
        parent::__construct('fieldset', ['key' => $key, 'title' => $title], $children);
    }

    /** Start closed. Only the initial state: collapsing never drops values or skips validation. */
    public function collapsed(bool $collapsed = true): static
    {
        if ($collapsed) {
            $this->attributes['collapsed'] = true;
        } else {
            unset($this->attributes['collapsed']);
        }

        return $this;
    }
}
