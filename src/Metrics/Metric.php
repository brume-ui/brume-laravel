<?php

namespace Brume\Metrics;

use Brume\Page\PageContext;
use Brume\Page\PageNode;
use Closure;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;
use UnexpectedValueException;

/**
 * A statistic card (the `metric` page node): a figure or a chart, optionally with a range switch.
 * Declare it with make('key', '標題'), or as a class that sets $key, $title, $ranges and
 * $defaultRange and overrides resolve(). Its data comes from data(fn (?string $range) => ...) or
 * resolve(), called once per page load with the range selected by `metric[<key>]` (or the
 * default); data of the wrong shape, non-finite numbers and any exception put only this card in
 * its error state (`error: true`, no message) and are report()ed. Only for Page bodies; a card with
 * ranges may not sit in a Modal or a lazy fragment.
 */
abstract class Metric implements PageNode
{
    /** Request header of a range switch, naming the card; Page::toResponse() answers it. */
    public const HEADER = 'X-Brume-Metric';

    /** Unique within the page; /^[a-z0-9-]+$/, as it stands in the `metric[<key>]` query parameter. */
    protected string $key;

    protected string $title;

    /** @var array<string|int, string> range value => label; values become strings */
    protected array $ranges = [];

    protected ?string $defaultRange = null;

    protected ?string $description = null;

    protected ?string $hint = null;

    protected ?Closure $resolver = null;

    final public function __construct(?string $key = null, ?string $title = null)
    {
        if ($key !== null) {
            $this->key = $key;
        }
        if ($title !== null) {
            $this->title = $title;
        }
    }

    /** A class-based card takes both from its properties. */
    public static function make(?string $key = null, ?string $title = null): static
    {
        return new static($key, $title);
    }

    /**
     * The range switch: value => label (at least two), $default among the values. PHP turns a key
     * like '7' into the int 7, so values are normalised to strings ('7', '30').
     *
     * @param  array<string|int, string>  $options
     */
    public function ranges(array $options, string|int $default): static
    {
        $this->ranges = $options;
        $this->defaultRange = (string) $default;

        return $this;
    }

    /** fn (?string $range): the data of this kind of card; $range is null on a card without ranges. */
    public function data(Closure $resolve): static
    {
        $this->resolver = $resolve;

        return $this;
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    public function hint(string $text): static
    {
        $this->hint = $text;

        return $this;
    }

    /** The node's `kind`. */
    abstract protected function kind(): string;

    /**
     * The node's `props` from the resolved data; throws UnexpectedValueException when the data has
     * the wrong shape.
     *
     * @return array<string, mixed>
     */
    abstract protected function props(mixed $data): array;

    /** The data for $range; a class-based card overrides it instead of calling data(). */
    protected function resolve(?string $range): mixed
    {
        return $this->resolver !== null ? ($this->resolver)($range) : $this->staticData();
    }

    /** Data declared on the card itself (StatCard::value()), or null. */
    protected function staticData(): mixed
    {
        return null;
    }

    /** Declaration checks of the kind's own settings; throw $context->metricError(...). */
    protected function checkSettings(PageContext $context): void {}

    public function toNode(PageContext $context): array
    {
        if (! isset($this->key)) {
            throw $context->metricError(null, '沒有 key：請用 make(\'key\', \'標題\')，或在類別裡宣告 protected string $key。');
        }
        $key = $this->key;
        $ranged = $this->ranges !== [] || $this->defaultRange !== null;
        $context->registerMetric($key, $ranged);
        if (! isset($this->title)) {
            throw $context->metricError($key, '沒有標題：請用 make(\'key\', \'標題\')，或在類別裡宣告 protected string $title。');
        }
        $options = $ranged ? $this->rangeOptions($context) : [];
        $hasResolver = $this->resolver !== null || (new ReflectionMethod($this, 'resolve'))->getDeclaringClass()->getName() !== self::class;
        if (! $hasResolver && $this->staticData() === null) {
            throw $context->metricError($key, '沒有資料：請用 data(fn (?string $range) => ...) 提供，或在類別裡覆寫 resolve()。');
        }
        if ($ranged && ! $hasResolver) {
            throw $context->metricError($key, '有切換區間，資料必須隨區間變化：請用 data(fn (?string $range) => ...) 或 resolve() 提供。');
        }
        if ($this->resolver !== null && $this->staticData() !== null) {
            throw $context->metricError($key, '同時用了 data() 和直接宣告的數值，只能擇一。');
        }
        $this->checkSettings($context);

        $range = $ranged ? $this->selectedRange($context, $key, array_column($options, 'value')) : null;
        $node = ['type' => 'metric', 'kind' => $this->kind(), 'key' => $key, 'title' => $this->title]
            + ($this->description !== null ? ['description' => $this->description] : [])
            + ($this->hint !== null ? ['hint' => $this->hint] : [])
            + ($ranged ? ['ranges' => $options, 'range' => $range, 'defaultRange' => $this->defaultRange] : []);
        if ($context->capturing()) {
            if ($key === $context->metricTarget()) {
                // A range switch: hand over the filling, deferred, so only this card's data runs.
                $context->captureMetric(
                    ranged: $ranged,
                    offered: $ranged && $this->switchAsksOffered($context, $key, array_column($options, 'value')),
                    fill: fn (): array => $node + ['props' => $this->resolvedProps($range)],
                );
            }

            return $node;
        }

        try {
            $props = $this->resolvedProps($range);
        } catch (Throwable $e) {
            report($e);

            return $node + ['error' => true];
        }

        return $node + ['props' => $props];
    }

    /**
     * The node's `props` for $range; throws when the data fails or has the wrong shape.
     *
     * @return array<string, mixed>
     */
    private function resolvedProps(?string $range): array
    {
        $props = $this->props($this->resolve($range));
        // The page is JSON: anything that cannot be encoded fails this card, not the page.
        json_encode($props, JSON_THROW_ON_ERROR);

        return $props;
    }

    /**
     * Whether a range switch asks for one of $values. No `metric[<key>]` at all asks for the default
     * (the client leaves the default out of the URL); anything else that is not one of the options
     * (`?metric=7`, `metric[<key>][]=…`, an unknown value) is refused, unlike on a page load.
     *
     * @param  list<string>  $values
     */
    private function switchAsksOffered(PageContext $context, string $key, array $values): bool
    {
        $query = $context->request()->query('metric');
        if ($query === null || (is_array($query) && ! array_key_exists($key, $query))) {
            return true;
        }
        $asked = is_array($query) ? $query[$key] : null;

        return is_string($asked) && in_array($asked, $values, true);
    }

    /** @return list<array{value: string, label: string}> */
    private function rangeOptions(PageContext $context): array
    {
        $options = [];
        foreach ($this->ranges as $value => $label) {
            if (! is_string($label)) {
                throw $context->metricError($this->key, "的區間「{$value}」的名稱必須是字串。");
            }
            $options[] = ['value' => (string) $value, 'label' => $label];
        }
        if (count($options) < 2) {
            throw $context->metricError($this->key, '的 ranges() 至少要有兩個選項；只有一種區間時請拿掉 ranges()。');
        }
        $values = array_column($options, 'value');
        if ($this->defaultRange === null || ! in_array($this->defaultRange, $values, true)) {
            throw $context->metricError($this->key, '的預設區間「'.$this->defaultRange.'」不在選項（'.implode('、', $values).'）裡。');
        }

        return $options;
    }

    /**
     * `metric[<key>]` when it is one of $values; else (missing, not a string, unknown) the default,
     * so a hand-edited URL never fails the page.
     *
     * @param  list<string>  $values
     */
    private function selectedRange(PageContext $context, string $key, array $values): string
    {
        $query = $context->request()->query('metric');
        $asked = is_array($query) ? ($query[$key] ?? null) : null;

        return is_string($asked) && in_array($asked, $values, true) ? $asked : (string) $this->defaultRange;
    }

    /** A finite number, or a numeric string of one (a DECIMAL sum arrives as a string). */
    protected function number(mixed $value, string $what): int|float|string
    {
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }
        if (is_string($value) && is_numeric($value) && is_finite((float) $value)) {
            return $value;
        }

        throw $this->badData("{$what} 必須是有限的數字或數字字串，收到 ".get_debug_type($value).'。');
    }

    protected function text(mixed $value, string $what): string
    {
        if (! is_string($value)) {
            throw $this->badData("{$what} 必須是字串，收到 ".get_debug_type($value).'。');
        }

        return $value;
    }

    /**
     * A list of string-keyed arrays (chart rows, slices, rings).
     *
     * @return list<array<string, mixed>>
     */
    protected function records(mixed $data, string $what): array
    {
        if (! is_array($data) || ! array_is_list($data)) {
            throw $this->badData("{$what} 必須是陣列的清單（list）。");
        }
        foreach ($data as $i => $record) {
            if (! is_array($record) || $record === [] || array_is_list($record)) {
                throw $this->badData("{$what}第 ".($i + 1).' 筆必須是以欄位名稱為 key 的陣列。');
            }
        }

        return $data;
    }

    protected function badData(string $problem): UnexpectedValueException
    {
        return new UnexpectedValueException("指標卡「{$this->key}」的資料不正確：{$problem}");
    }

    /**
     * `Intl` format options as JSON: string keys, string / number / bool values.
     *
     * @param  array<string, string|int|float|bool>  $options
     * @return array<string, string|int|float|bool>|null null for no options
     */
    protected function intl(array $options, string $method): ?array
    {
        if ($options === []) {
            return null;
        }
        foreach ($options as $name => $value) {
            if (! is_string($name) || ! (is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)))) {
                throw new InvalidArgumentException("{$this->label()}的 {$method}() 只能是 Intl 格式選項：字串 key，值為字串、數字或布林。");
            }
        }

        return $options;
    }

    /** @param list<string> $allowed */
    protected function oneOf(string $value, array $allowed, string $method): string
    {
        if (! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("{$this->label()}的 {$method}()「{$value}」不存在，請改用 ".implode('、', $allowed).' 其中之一。');
        }

        return $value;
    }

    protected function positive(int|float $value, string $method): int|float
    {
        if (! ($value > 0) || ! is_finite($value)) {
            throw new InvalidArgumentException("{$this->label()}的 {$method}() 必須大於 0，收到 {$value}。");
        }

        return $value;
    }

    /** Names the card in a declaration error thrown by a setter (no page is known yet). */
    protected function label(): string
    {
        return '指標卡'.(isset($this->key) ? "「{$this->key}」" : '');
    }
}
