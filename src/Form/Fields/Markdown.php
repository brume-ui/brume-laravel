<?php

namespace Brume\Form\Fields;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use Stringable;

/**
 * Markdown source edited with a text area, toolbar and preview. The server stores the text and
 * never renders it: raw HTML in the source is kept as is and shown as text by the client.
 *
 * The stored text has its line endings normalised to "\n". A value that is empty after
 * JavaScript's trim() is null; otherwise the text itself is never trimmed or rewritten.
 * maxLength counts code points of the normalised text, default and ceiling 65,535.
 */
class Markdown extends Field implements AcceptsImages
{
    use HasEditorImages;

    public const MAX_LENGTH = 65535;

    protected bool $images = false;

    protected function imageDirectory(): string
    {
        return 'markdown';
    }

    public function imagesEnabled(): bool
    {
        return $this->images;
    }

    public function type(): string
    {
        return 'markdown';
    }

    public function height(int $pixels): static
    {
        if ($pixels < 120 || $pixels > 2000) {
            throw new InvalidArgumentException('Editor height must be between 120 and 2000.');
        }
        $this->schema['height'] = $pixels;

        return $this;
    }

    public function maxLength(int $length): static
    {
        if ($length < 1 || $length > self::MAX_LENGTH) {
            throw new InvalidArgumentException('Markdown max length must be between 1 and '.self::MAX_LENGTH.'.');
        }

        return parent::maxLength($length);
    }

    /** Allows pasted, dropped and toolbar image uploads (needs Form::id()). */
    public function images(): static
    {
        $this->images = true;

        return $this;
    }

    public function minLength(int $length): static
    {
        throw new LogicException('A markdown field has no minimum length; only maxLength() is supported.');
    }

    public function pattern(string $regex, ?string $message = null): static
    {
        throw new LogicException('A markdown field cannot declare a pattern.');
    }

    public function attributes(array $attributes): static
    {
        throw new InvalidArgumentException('Markdown fields store one text string and cannot map attributes.');
    }

    public function toSchema(?Model $record = null): array
    {
        return parent::toSchema($record) + $this->imagesSchema();
    }

    public function impliedRules(): array
    {
        $rules = ['string', ...parent::impliedRules()];
        if (! isset($this->schema['maxLength'])) {
            $rules[] = 'max:'.self::MAX_LENGTH;
        }

        return $rules;
    }

    /** Invalid UTF-8 is refused first; nothing else is judged on bytes that are not text. */
    public function serverRules(?Model $record = null, ?Model $model = null, bool $includeUnique = true): array
    {
        $rules = parent::serverRules($record, $model, $includeUnique);
        array_splice($rules, 1, 0, ['bail', self::encodingRule()]);

        return $rules;
    }

    public static function encodingRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('brume::form.markdown_encoding')->translate();
            }
        };
    }

    /** CRLF and lone CR become LF; a value JavaScript's trim() empties is null; the text is otherwise untouched. */
    public function canonicalInput(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }
        $text = str_replace(["\r\n", "\r"], "\n", $value);

        return self::jsTrim($text) === '' ? null : $text;
    }

    public function normalizeBlank(mixed $input): mixed
    {
        return $this->canonicalInput($input);
    }

    public function fill(Model $record, mixed $value): void
    {
        parent::fill($record, $this->canonicalInput($value));
    }

    protected function normalizeValue(mixed $value): mixed
    {
        $value = parent::normalizeValue($value);
        if ($value instanceof Stringable || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) ? $value : null;
    }
}
