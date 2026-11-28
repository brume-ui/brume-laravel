<?php

namespace Brume\Form\Fields;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Free text with suggestions: static strings or a remote source. Suggestions never restrict the value. */
class Autocomplete extends Text
{
    use HasRemoteOptions;

    public const MAX_OPTIONS = 500;

    protected array|Closure|null $suggestions = null;

    /** Resolved once, when the schema is first built. */
    protected ?array $resolved = null;

    public function type(): string
    {
        return 'autocomplete';
    }

    /** Static suggestions (strings); a closure is called once, when the schema is built. */
    public function options(array|Closure $strings): static
    {
        if ($this->source !== null) {
            throw new InvalidArgumentException('Remote suggestions cannot also declare static ones.');
        }
        $this->suggestions = $strings;
        $this->resolved = null;
        if (! $strings instanceof Closure) {
            $this->suggestions();
        }

        return $this;
    }

    private function suggestions(): ?array
    {
        if ($this->suggestions === null) {
            return null;
        }
        $strings = $this->resolved ??= array_values($this->suggestions instanceof Closure ? ($this->suggestions)() : $this->suggestions);
        if (count($strings) > self::MAX_OPTIONS || count(array_filter($strings, 'is_string')) !== count($strings)) {
            $this->resolved = null;
            throw new InvalidArgumentException('Autocomplete takes at most '.self::MAX_OPTIONS.' string suggestions.');
        }

        return $strings;
    }

    public function toSchema(?Model $record = null): array
    {
        $suggestions = $this->source === null ? $this->suggestions() : null;

        return $this->remoteSchema() + parent::toSchema($record) + ($suggestions !== null ? ['options' => $suggestions] : []);
    }
}
