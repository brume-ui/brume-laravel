<?php

namespace Brume\Metrics;

/**
 * A big figure with an optional change vs the previous period and a sparkline (brume-react
 * StatCard). Data: StatCard::values(value, delta, trend) or the same array by hand, where `delta`
 * may also be `['value' => ..., 'period' => '上月', 'good' => 'up'|'down'|'none', 'format' => [...]]`.
 * A card without ranges may declare its figures directly with value() / delta() / trend().
 */
class StatCard extends Metric
{
    private const GOOD = ['up', 'down', 'none'];

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $format = null;

    protected int|float|string|null $value = null;

    /** @var array{value: int|float|string, period?: string, good?: string}|null */
    protected ?array $delta = null;

    /** @var list<int|float|string>|null */
    protected ?array $trend = null;

    /**
     * The data of a stat card: $delta is the change as a fraction (0.124 = +12.4%), $trend recent
     * values for the sparkline, oldest first.
     *
     * @param  list<int|float|string>|null  $trend
     * @return array{value: int|float|string, delta?: int|float|string, trend?: list<int|float|string>}
     */
    public static function values(int|float|string $value, int|float|string|null $delta = null, ?array $trend = null): array
    {
        return ['value' => $value]
            + ($delta !== null ? ['delta' => $delta] : [])
            + ($trend !== null ? ['trend' => $trend] : []);
    }

    /** The figure, declared on a card without a data closure. */
    public function value(int|float|string $value): static
    {
        $this->value = $value;

        return $this;
    }

    /** The change as a fraction (0.124 = +12.4%) vs $period (default 「上期」); $good: up, down or none. */
    public function delta(int|float|string $value, ?string $period = null, string $good = 'up'): static
    {
        $this->delta = ['value' => $value]
            + ($period !== null ? ['period' => $period] : [])
            + ($this->oneOf($good, self::GOOD, 'delta') !== 'up' ? ['good' => $good] : []);

        return $this;
    }

    /** @param list<int|float|string> $values recent values for the sparkline, oldest first */
    public function trend(array $values): static
    {
        $this->trend = $values;

        return $this;
    }

    /** `Intl.NumberFormatOptions` of the figure, e.g. ['style' => 'currency', 'currency' => 'TWD']. */
    public function format(array $intl): static
    {
        $this->format = $this->intl($intl, 'format');

        return $this;
    }

    protected function kind(): string
    {
        return 'stat';
    }

    protected function staticData(): mixed
    {
        if ($this->value === null) {
            return null;
        }

        return ['value' => $this->value]
            + ($this->delta !== null ? ['delta' => $this->delta] : [])
            + ($this->trend !== null ? ['trend' => $this->trend] : []);
    }

    protected function props(mixed $data): array
    {
        if (! is_array($data) || ! array_key_exists('value', $data)) {
            throw $this->badData('必須是含 value 的陣列（可用 StatCard::values()）。');
        }
        $delta = $data['delta'] ?? null;
        $trend = $data['trend'] ?? null;
        if ($trend !== null && (! is_array($trend) || ! array_is_list($trend))) {
            throw $this->badData('trend 必須是數字的清單（list）。');
        }

        return ['value' => $this->number($data['value'], 'value')]
            + ($this->format !== null ? ['format' => $this->format] : [])
            + ($delta !== null ? ['delta' => $this->deltaProps($delta)] : [])
            + ($trend !== null ? ['trend' => array_map(fn (mixed $point) => $this->number($point, 'trend 的值'), $trend)] : []);
    }

    /** @return array<string, mixed> */
    private function deltaProps(mixed $delta): array
    {
        if (! is_array($delta)) {
            return ['value' => $this->number($delta, 'delta')];
        }
        if (! array_key_exists('value', $delta)) {
            throw $this->badData('delta 陣列必須含 value。');
        }
        $good = $delta['good'] ?? null;
        if ($good !== null && ! in_array($good, self::GOOD, true)) {
            throw $this->badData('delta 的 good 只能是 up、down 或 none。');
        }

        $format = isset($delta['format']) ? $this->dataIntl($delta['format']) : null;

        return ['value' => $this->number($delta['value'], 'delta 的 value')]
            + ($format !== null ? ['format' => $format] : [])
            + (isset($delta['period']) ? ['period' => $this->text($delta['period'], 'delta 的 period')] : [])
            + ($good !== null ? ['good' => $good] : []);
    }

    /** @return array<string, string|int|float|bool>|null */
    private function dataIntl(mixed $format): ?array
    {
        if (! is_array($format)) {
            throw $this->badData('delta 的 format 必須是 Intl 格式選項的陣列。');
        }

        return $this->intl($format, 'delta format');
    }
}
