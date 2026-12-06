<?php

namespace Brume\Metrics;

use InvalidArgumentException;

/**
 * A donut chart (brume-react DonutChart). The data closure returns the slices:
 * [['label' => '已付款', 'value' => 12], ...], each optionally with 'key' and 'color' (1-based
 * palette slot).
 */
class DonutCard extends Metric
{
    protected ?string $centerLabel = null;

    protected ?int $maxSlices = null;

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $valueFormat = null;

    protected int|float|null $size = null;

    protected ?string $emptyMessage = null;

    /** Under the total in the middle (「筆訂單」). */
    public function centerLabel(string $text): static
    {
        $this->centerLabel = $text;

        return $this;
    }

    /** At most this many slices; the rest are merged into one. */
    public function maxSlices(int $n): static
    {
        if ($n < 1) {
            throw new InvalidArgumentException("{$this->label()}的 maxSlices() 必須是 1 以上的整數，收到 {$n}。");
        }
        $this->maxSlices = $n;

        return $this;
    }

    /** `Intl.NumberFormatOptions` of the values. */
    public function valueFormat(array $intl): static
    {
        $this->valueFormat = $this->intl($intl, 'valueFormat');

        return $this;
    }

    /** Diameter in px. */
    public function size(int $px): static
    {
        $this->size = $this->positive($px, 'size');

        return $this;
    }

    /** Shown instead of the chart when there are no slices. */
    public function emptyMessage(string $text): static
    {
        $this->emptyMessage = $text;

        return $this;
    }

    protected function kind(): string
    {
        return 'donut';
    }

    protected function props(mixed $data): array
    {
        $slices = array_map(function (array $slice) {
            if (isset($slice['color']) && (! is_int($slice['color']) || $slice['color'] < 1)) {
                throw $this->badData('扇形的 color 必須是 1 以上的整數。');
            }

            return ['label' => $this->text($slice['label'] ?? null, '扇形的 label'), 'value' => $this->number($slice['value'] ?? null, '扇形的 value')]
                + (isset($slice['key']) ? ['key' => $this->text($slice['key'], '扇形的 key')] : [])
                + (isset($slice['color']) ? ['color' => $slice['color']] : []);
        }, $this->records($data, '扇形'));

        return ['data' => $slices]
            + ($this->centerLabel !== null ? ['centerLabel' => $this->centerLabel] : [])
            + ($this->maxSlices !== null ? ['maxSlices' => $this->maxSlices] : [])
            + ($this->valueFormat !== null ? ['valueFormat' => $this->valueFormat] : [])
            + ($this->size !== null ? ['size' => $this->size] : [])
            + ($this->emptyMessage !== null ? ['emptyMessage' => $this->emptyMessage] : []);
    }
}
