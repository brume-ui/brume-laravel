<?php

namespace Brume\Metrics;

/**
 * A bar chart (brume-react BarChart). Declare categoryKey() and series(); the data closure returns
 * the rows, e.g. [['category' => '書籍', 'revenue' => 1200], ...].
 */
class BarCard extends SeriesCard
{
    protected const ROW_KEY_METHOD = 'categoryKey';

    protected ?string $categoryKey = null;

    protected ?string $orientation = null;

    protected ?string $layout = null;

    /** The row key of the category label. */
    public function categoryKey(string $key): static
    {
        $this->categoryKey = $key;

        return $this;
    }

    /** vertical or horizontal bars. */
    public function orientation(string $orientation): static
    {
        $this->orientation = $this->oneOf($orientation, ['vertical', 'horizontal'], 'orientation');

        return $this;
    }

    /** grouped or stacked series. */
    public function layout(string $layout): static
    {
        $this->layout = $this->oneOf($layout, ['grouped', 'stacked'], 'layout');

        return $this;
    }

    protected function kind(): string
    {
        return 'bar';
    }

    protected function rowKey(): ?string
    {
        return $this->categoryKey;
    }

    protected function props(mixed $data): array
    {
        return ['data' => $this->rows($data), 'categoryKey' => $this->categoryKey, 'series' => $this->series]
            + ($this->orientation !== null ? ['orientation' => $this->orientation] : [])
            + ($this->layout !== null ? ['layout' => $this->layout] : [])
            + $this->sharedProps();
    }
}
