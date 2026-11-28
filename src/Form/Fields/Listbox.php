<?php

namespace Brume\Form\Fields;

use Brume\Options\OptionSource;
use InvalidArgumentException;

/** A multipleSelect shown as two lists. Static options only; the value is `string[]`. */
class Listbox extends MultipleSelect
{
    protected array $schema = ['options' => [], 'appearance' => 'listbox'];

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
        throw new InvalidArgumentException('A listbox takes static options only.');
    }

    public function excludeSelectedIn(array $paths): static
    {
        throw new InvalidArgumentException('A listbox cannot exclude selections of other fields.');
    }
}
