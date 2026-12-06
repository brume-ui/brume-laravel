<?php

namespace Brume\Metrics;

/**
 * One to four concentric progress rings (brume-react RadialChart); with one ring the percentage
 * stands in the middle. The data closure returns the rings: [['label' => '達成率', 'value' => 72],
 * ...], each optionally with 'max' (default 100).
 */
class RadialCard extends Metric
{
    public const MAX_RINGS = 4;

    /** @var array<string, string|int|float|bool>|null */
    protected ?array $valueFormat = null;

    protected int|float|null $height = null;

    /** `Intl.NumberFormatOptions` of the values. */
    public function valueFormat(array $intl): static
    {
        $this->valueFormat = $this->intl($intl, 'valueFormat');

        return $this;
    }

    /** Height (and width) of the plot in px. */
    public function height(int $px): static
    {
        $this->height = $this->positive($px, 'height');

        return $this;
    }

    protected function kind(): string
    {
        return 'radial';
    }

    protected function props(mixed $data): array
    {
        $rings = $this->records($data, '圓環');
        if ($rings === [] || count($rings) > self::MAX_RINGS) {
            throw $this->badData('圓環必須有 1 到 '.self::MAX_RINGS.' 個，收到 '.count($rings).' 個。');
        }

        return ['rings' => array_map(fn (array $ring) => ['label' => $this->text($ring['label'] ?? null, '圓環的 label'), 'value' => $this->number($ring['value'] ?? null, '圓環的 value')]
            + (isset($ring['max']) ? ['max' => $this->number($ring['max'], '圓環的 max')] : []), $rings)]
            + ($this->valueFormat !== null ? ['valueFormat' => $this->valueFormat] : [])
            + ($this->height !== null ? ['height' => $this->height] : []);
    }
}
