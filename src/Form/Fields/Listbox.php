<?php

namespace Brume\Form\Fields;

use Brume\Options\OptionSource;
use InvalidArgumentException;

/** A multipleSelect shown as two lists. The value is `string[]`. */
class Listbox extends MultipleSelect
{
    protected array $schema = ['options' => [], 'appearance' => 'listbox'];

    private bool $staticOptionsDeclared = false;

    public function options(array $options): static
    {
        parent::options($options);
        $this->staticOptionsDeclared = true;

        return $this;
    }

    /** The schema has no text length for a listbox. */
    public function minLength(int $length): static
    {
        throw new InvalidArgumentException('A listbox has no minimum length.');
    }

    public function maxLength(int $length): static
    {
        throw new InvalidArgumentException('A listbox has no maximum length.');
    }

    public function max(int $max): static
    {
        if ($max < 1) {
            throw new InvalidArgumentException('Max selections must be positive.');
        }
        $this->schema['max'] = $max;

        return $this;
    }

    public function remote(OptionSource $source, array $dependsOn = []): static
    {
        if ($this->staticOptionsDeclared) {
            throw new InvalidArgumentException('A listbox cannot combine static and remote options.');
        }

        return parent::remote($source, $dependsOn);
    }

    public function excludeSelectedIn(array $paths): static
    {
        throw new InvalidArgumentException('A listbox cannot exclude selections of other fields.');
    }
}
