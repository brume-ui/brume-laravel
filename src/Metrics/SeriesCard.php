<?php

namespace Brume\Metrics;

use Brume\Page\PageContext;
use InvalidArgumentException;

/**
 * What LineCard and BarCard share: the series drawn from each row, the value and axis formats, the
 * height and the empty message. Their data is the list of rows.
 */
abstract class SeriesCard extends Metric
{
    /** @var list<array{key: string, label: string, color?: int}> */
    protected array $series = [];

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $valueFormat = null;

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $axisFormat = null;

    protected int|float|null $height = null;

    protected ?string $emptyMessage = null;

    /** The setter of rowKey(), named by the declaration error when it was not called. */
    protected const ROW_KEY_METHOD = '';

    /** The row key that names each point (line x / bar category). */
    abstract protected function rowKey(): ?string;

    /**
     * The lines or bars: each `['key' => row key, 'label' => legend text]`, optionally with
     * `'color' => n` (1-based palette slot).
     *
     * @param  list<array{key: string, label: string, color?: int}>  $series
     */
    public function series(array $series): static
    {
        foreach ($series as $one) {
            if (! is_array($one) || ! is_string($one['key'] ?? null) || ! is_string($one['label'] ?? null)
                || (isset($one['color']) && (! is_int($one['color']) || $one['color'] < 1))
                || array_diff(array_keys($one), ['key', 'label', 'color']) !== []) {
                throw new InvalidArgumentException("{$this->label()}的 series() 每一項必須是 ['key' => 字串, 'label' => 字串]，可加 'color' => 1 以上的整數。");
            }
        }
        $this->series = array_values(array_map(fn (array $one) => ['key' => $one['key'], 'label' => $one['label']] + (isset($one['color']) ? ['color' => $one['color']] : []), $series));

        return $this;
    }

    /** `Intl.NumberFormatOptions` of the values in tooltips. */
    public function valueFormat(array $intl): static
    {
        $this->valueFormat = $this->intl($intl, 'valueFormat');

        return $this;
    }

    /** `Intl.NumberFormatOptions` of the value axis ticks. */
    public function axisFormat(array $intl): static
    {
        $this->axisFormat = $this->intl($intl, 'axisFormat');

        return $this;
    }

    /** Plot height in px. */
    public function height(int $px): static
    {
        $this->height = $this->positive($px, 'height');

        return $this;
    }

    /** Shown instead of the chart when there are no rows. */
    public function emptyMessage(string $text): static
    {
        $this->emptyMessage = $text;

        return $this;
    }

    protected function checkSettings(PageContext $context): void
    {
        if ($this->rowKey() === null) {
            throw $context->metricError($this->key, '沒有設定 '.static::ROW_KEY_METHOD.'()。');
        }
        if ($this->series === []) {
            throw $context->metricError($this->key, '沒有設定 series()。');
        }
    }

    /**
     * The rows, each a string-keyed array; a series value is a finite number, a numeric string or
     * null (a gap).
     *
     * @return list<array<string, mixed>>
     */
    protected function rows(mixed $data): array
    {
        $rows = $this->records($data, '資料列');
        foreach ($rows as $i => $row) {
            foreach ($this->series as $one) {
                if (isset($row[$one['key']])) {
                    $this->number($row[$one['key']], '第 '.($i + 1)." 列的 {$one['key']}");
                }
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    protected function sharedProps(): array
    {
        return ($this->valueFormat !== null ? ['valueFormat' => $this->valueFormat] : [])
            + ($this->axisFormat !== null ? ['axisFormat' => $this->axisFormat] : [])
            + ($this->height !== null ? ['height' => $this->height] : [])
            + ($this->emptyMessage !== null ? ['emptyMessage' => $this->emptyMessage] : []);
    }
}
