<?php

namespace Brume\Form\Fields;

use BackedEnum;
use Brume\Form\ConditionPath;
use Brume\Form\Conditions;
use Brume\Form\Form;
use Closure;
use InvalidArgumentException;

/**
 * Dcat's cascade: fields that exist only while this field has a given value.
 *
 * when() declares them in the same form scope right after the source, puts a showWhen on each one
 * (the client and the server both judge visibility per field) and wraps them in a presentation-only
 * group node. Only a single select, a radio and a switch can be the source.
 */
trait CascadesFields
{
    private ?Form $cascadeForm = null;

    /** @var list<string|bool|null> */
    private array $cascadeChecked = [];

    /** Set by Form when the field is declared. */
    public function bindCascade(Form $form): static
    {
        $this->cascadeForm = $form;

        return $this;
    }

    /**
     * when($value, $fields) tests equality; when($operator, $value, $fields) takes '=', '!=', 'in' or 'notIn'.
     *
     * @return $this
     */
    public function when(mixed $operator, mixed $value = null, mixed $fields = null): static
    {
        if (func_num_args() === 2) {
            [$operator, $value, $fields] = ['=', $operator, $value];
        }
        if (func_num_args() < 2) {
            throw new InvalidArgumentException('when() needs a value and a closure that declares the fields of the branch.');
        }
        if (in_array($this->type(), ['multipleSelect', 'checkbox', 'tags'], true)
            && in_array($operator, ['contains', 'containsAny', 'containsAll'], true)) {
            if (! $fields instanceof Closure || $this->cascadeForm === null) {
                throw new InvalidArgumentException('A multi-value branch needs a form and a closure.');
            }
            $values = $this->cascadeOperands($operator === 'contains' ? [$value] : $value);
            if (! $values || in_array(null, $values, true)) {
                throw new InvalidArgumentException('Supply at least one non-null value.');
            }
            $this->checkCascadeOperands($values);
            $path = $this->cascadeForm->isRowScope() ? ConditionPath::row($this->path()) : ConditionPath::root($this->path());
            $tests = array_map(fn ($item) => Conditions::contains($path, $item), $values);
            $condition = $operator === 'containsAll' ? Conditions::all(...$tests) : Conditions::any(...$tests);
            $this->cascadeForm->cascade($this, $condition, $fields);
            array_push($this->cascadeChecked, ...$values);

            return $this;
        }
        if (! in_array($this->type(), ['select', 'radio', 'switch'], true)) {
            throw new InvalidArgumentException('when() is only available on a single select, a radio or a switch, not on '.$this->type().' field "'.$this->name().'".');
        }
        if (! $fields instanceof Closure) {
            throw new InvalidArgumentException('when() needs a closure that declares the fields of the branch.');
        }
        if ($this->cascadeForm === null) {
            throw new InvalidArgumentException('when() needs a field declared on a form: $form->select(...)->when(...).');
        }
        if (! is_string($operator) || ! in_array($operator, ['=', '!=', 'in', 'notIn'], true)) {
            throw new InvalidArgumentException('when() operator '.(is_string($operator) ? '"'.$operator.'"' : 'of that type').' is not supported; use "=", "!=", "in" or "notIn", or declare the field with showWhen(Conditions::...) for anything else.');
        }
        $path = ($this->cascadeForm->isRowScope() ? ConditionPath::row($this->path()) : ConditionPath::root($this->path()));
        $condition = match ($operator) {
            '=' => Conditions::eq($path, $this->cascadeOperand($value)),
            '!=' => Conditions::ne($path, $this->cascadeOperand($value)),
            'in' => Conditions::in($path, $this->cascadeOperands($value)),
            'notIn' => Conditions::not(Conditions::in($path, $this->cascadeOperands($value))),
        };
        $operands = $operator === 'in' || $operator === 'notIn' ? $this->cascadeOperands($value) : [$this->cascadeOperand($value)];
        $this->checkCascadeOperands($operands);
        $this->cascadeForm->cascade($this, $condition, $fields);
        array_push($this->cascadeChecked, ...$operands);

        return $this;
    }

    /** Options may be declared after when(), so the declaration check runs again with the registry. */
    public function assertCascadeOperands(): void
    {
        $this->checkCascadeOperands($this->cascadeChecked);
    }

    private function checkCascadeOperands(array $operands): void
    {
        $options = $this->schema['options'] ?? [];
        if ($this->type() === 'switch' || $options === [] || (method_exists($this, 'optionSource') && $this->optionSource() !== null)) {
            return;
        }
        $values = array_column($options, 'value');
        foreach ($operands as $operand) {
            if (! in_array($operand, $values, true)) {
                throw new InvalidArgumentException('when() operand '.json_encode($operand).' is not an option of field "'.$this->name().'"'.($operand === null ? '; use showWhen(Conditions::empty(...)) to test for no value.' : '.'));
            }
        }
    }

    private function cascadeOperands(mixed $values): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new InvalidArgumentException('when() with "in" or "notIn" takes a list of values.');
        }

        return array_map(fn ($value) => $this->cascadeOperand($value), $values);
    }

    /** The operand in the form the source's value has on the wire: strings for a select or radio, a bool for a switch. */
    private function cascadeOperand(mixed $value): string|bool|null
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;
        if ($this->type() === 'switch') {
            return match (true) {
                is_bool($value) => $value,
                $value === 0 || $value === 1 => $value === 1,
                default => throw new InvalidArgumentException('A switch when() compares with true or false.'),
            };
        }
        if ($value === null) {
            return null;
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException('when() on a select or radio compares with a string, an integer or a backed enum.');
        }

        return (string) $value;
    }
}
