<?php

namespace Brume\Widgets;

use InvalidArgumentException;
use Stringable;

/** A static table: header and rows, cells plain text or a badge or link. No sorting, no paging. */
class Table implements DisplayWidget
{
    use IsDisplayWidget;

    /** @var list<array<string, mixed>> */
    protected array $columns = [];

    /** @var list<array<string, string|array<string, mixed>>> */
    protected array $rows = [];

    protected ?string $empty = null;

    protected bool $striped = false;

    protected ?int $page = null;

    protected ?bool $hasMore = null;

    /** @var array<string, true> bad link URLs already reported in this process */
    private static array $reportedLinks = [];

    /**
     * @param  array<string, string>  $headers  column key => label
     * @param  list<array<array-key, mixed>>  $rows  each a list of cells in header order, or key => cell
     */
    final public function __construct(array $headers, array $rows)
    {
        foreach ($headers as $key => $label) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Table 的表頭必須是「欄位 key => 標題」的陣列，key 要是字串。');
            }
            $this->columns[] = ['key' => $key, 'label' => (string) $label];
        }
        $keys = array_column($this->columns, 'key');
        foreach ($rows as $position => $row) {
            $this->rows[] = $this->row($keys, (array) $row, $position + 1);
        }
    }

    /**
     * @param  array<string, string>  $headers
     * @param  list<array<array-key, mixed>>  $rows
     */
    public static function make(array $headers, array $rows): static
    {
        return new static($headers, $rows);
    }

    /** A badge cell. */
    public static function badge(string $text, string $tone = 'neutral'): array
    {
        return ['type' => 'badge', 'text' => $text, 'tone' => Guard::tone('Table', $tone)];
    }

    /**
     * A link cell. Link cells are often record data, so a URL the renderer would refuse throws in the
     * `local` environment only; elsewhere it is report()ed (once per URL and process, the set is reset every 100 URLs) and the cell
     * degrades to its plain text.
     *
     * @return array<string, mixed>|string
     */
    public static function link(string $text, string $url, bool $newTab = false): array|string
    {
        try {
            $href = Guard::href('Table', $url);
        } catch (InvalidArgumentException $e) {
            if (app()->environment('local')) {
                throw $e;
            }
            if (! isset(self::$reportedLinks[$url])) {
                // Bounded: when full, start over so new bad URLs keep being reported.
                count(self::$reportedLinks) >= 100 && self::$reportedLinks = [];
                self::$reportedLinks[$url] = true;
                report($e);
            }

            return $text;
        }

        return ['type' => 'link', 'text' => $text, 'href' => $href] + ($newTab ? ['newTab' => true] : []);
    }

    /** @internal for tests: forget which bad link URLs were reported */
    public static function forgetReportedLinks(): void
    {
        self::$reportedLinks = [];
    }

    /**
     * Paging of a Table answered from a DialogTable route: this is page $page (1-based) and the server
     * has $hasMore after it. Without it the dialog shows no pager. Ignored in a page body. In a route use `->page(Fragment::requestedPage(), ...)`, which never fails on a bad `?page=`.
     */
    public function page(int $page, bool $hasMore): static
    {
        if ($page < 1) {
            throw new InvalidArgumentException("Table 的頁碼從 1 起算，收到 {$page}。");
        }
        $this->page = $page;
        $this->hasMore = $hasMore;

        return $this;
    }

    /** As the answer of a DialogTable route: a Fragment of this one node, with the page() paging. */
    public function toResponse($request)
    {
        $fragment = Fragment::make($this);

        return ($this->page !== null ? $fragment->paginate($this->page, (bool) $this->hasMore) : $fragment)->toResponse($request);
    }

    /** @param 'start'|'center'|'end' $align */
    public function align(string $key, string $align): static
    {
        if (! in_array($align, ['start', 'center', 'end'], true)) {
            throw new InvalidArgumentException("Table 的對齊「{$align}」不存在，請改用 start、center 或 end。");
        }
        $column = &$this->column($key);
        $column['align'] = $align;

        return $this;
    }

    public function tooltip(string $key, string $text): static
    {
        $column = &$this->column($key);
        $column['tooltip'] = $text;

        return $this;
    }

    /** What to show when there are no rows. */
    public function empty(string $text): static
    {
        $this->empty = $text;

        return $this;
    }

    public function striped(bool $on = true): static
    {
        $this->striped = $on;

        return $this;
    }

    public function node(): array
    {
        return ['type' => 'table', 'columns' => $this->columns, 'rows' => $this->rows]
            + ($this->empty !== null ? ['empty' => $this->empty] : [])
            + ($this->striped ? ['striped' => true] : []);
    }

    /** @return array<string, mixed> */
    private function &column(string $key): array
    {
        foreach ($this->columns as $i => $column) {
            if ($column['key'] === $key) {
                return $this->columns[$i];
            }
        }

        throw new InvalidArgumentException("Table 沒有 key 為「{$key}」的欄位。");
    }

    /**
     * @param  list<string>  $keys
     * @param  array<array-key, mixed>  $row
     * @return array<string, string|array<string, mixed>>
     */
    private function row(array $keys, array $row, int $position): array
    {
        if (count($row) !== count($keys)) {
            throw new InvalidArgumentException("Table 第 {$position} 列有 ".count($row).' 個儲存格，但表頭有 '.count($keys).' 欄。');
        }
        if (! array_is_list($row)) {
            $unknown = array_values(array_diff(array_keys($row), $keys));
            if ($unknown !== []) {
                throw new InvalidArgumentException("Table 第 {$position} 列的 key「{$unknown[0]}」不在表頭裡。");
            }
        } else {
            $row = array_combine($keys, $row);
        }

        return array_map(fn (mixed $cell) => $this->cell($cell, $position), $row);
    }

    /** @return string|array<string, mixed> */
    private function cell(mixed $cell, int $position): string|array
    {
        if (is_array($cell)) {
            $type = $cell['type'] ?? null;
            if (($type === 'badge' || $type === 'link') && is_string($cell['text'] ?? null)) {
                return $type === 'badge'
                    ? self::badge($cell['text'], $cell['tone'] ?? 'neutral')
                    : self::link($cell['text'], (string) ($cell['href'] ?? ''), (bool) ($cell['newTab'] ?? false));
            }

            throw new InvalidArgumentException("Table 第 {$position} 列有不認得的儲存格；請用字串、Table::badge() 或 Table::link()。");
        }
        if ($cell === null || is_scalar($cell) || $cell instanceof Stringable) {
            return (string) $cell;
        }

        throw new InvalidArgumentException("Table 第 {$position} 列有不認得的儲存格；請用字串、Table::badge() 或 Table::link()。");
    }
}
