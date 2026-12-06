<?php

namespace Brume\Metrics;

/**
 * A line or area chart (brume-react LineChart). Declare xKey() and series(); the data closure
 * returns the rows, e.g. [['week' => '2026-11-02', 'revenue' => 1200], ...].
 */
class LineCard extends SeriesCard
{
    protected const ROW_KEY_METHOD = 'xKey';

    protected ?string $xKey = null;

    protected ?string $xType = null;

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $xFormat = null;

    protected bool $area = false;

    protected ?string $curve = null;

    protected bool $includeZero = false;

    /** The row key of the x value. */
    public function xKey(string $key): static
    {
        $this->xKey = $key;

        return $this;
    }

    /** time (ISO dates) or category. */
    public function xType(string $type): static
    {
        $this->xType = $this->oneOf($type, ['time', 'category'], 'xType');

        return $this;
    }

    /** `Intl.DateTimeFormatOptions` (time) or number format of the x labels. */
    public function xFormat(array $intl): static
    {
        $this->xFormat = $this->intl($intl, 'xFormat');

        return $this;
    }

    /** Fill the area under the lines. */
    public function area(bool $on = true): static
    {
        $this->area = $on;

        return $this;
    }

    /** smooth or linear. */
    public function curve(string $curve): static
    {
        $this->curve = $this->oneOf($curve, ['smooth', 'linear'], 'curve');

        return $this;
    }

    /** Start the value axis at zero. */
    public function includeZero(bool $on = true): static
    {
        $this->includeZero = $on;

        return $this;
    }

    protected function kind(): string
    {
        return 'line';
    }

    protected function rowKey(): ?string
    {
        return $this->xKey;
    }

    protected function props(mixed $data): array
    {
        return ['data' => $this->rows($data), 'xKey' => $this->xKey]
            + ($this->xType !== null ? ['xType' => $this->xType] : [])
            + ($this->xFormat !== null ? ['xFormat' => $this->xFormat] : [])
            + ['series' => $this->series]
            + ($this->area ? ['area' => true] : [])
            + ($this->curve !== null ? ['curve' => $this->curve] : [])
            + ($this->includeZero ? ['includeZero' => true] : [])
            + $this->sharedProps();
    }
}
