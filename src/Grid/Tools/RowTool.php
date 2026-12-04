<?php

namespace Brume\Grid\Tools;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * What a Button, Modal, DialogForm or DialogTable needs to sit among a Grid's rowActions(): a key,
 * exposed(), and a URL that may be a per-row Closure, fn (Model $row): ?string. Outside
 * rowActions() the key and exposed() are ignored and a Closure URL is a declaration error.
 *
 * The using class names itself in WIDGET, holds $label, $icon and $tooltip, and says where its URL
 * is and which rule checks it (rowToolUrlSource(), checkUrl()).
 */
trait RowTool
{
    protected ?string $rowKey = null;

    protected bool $exposed = false;

    /**
     * The key of this tool among the Grid's row actions, in rowOrder and `_meta.tools`. It defaults
     * to "<kind>-<n>" (link, modal, dialogForm or dialogTable; n the position among all the grid's
     * rowActions() entries, from 0) and must differ from every row action and tool key. Ignored
     * outside rowActions().
     */
    public function key(string $key): static
    {
        if ($key === '') {
            throw new InvalidArgumentException(static::WIDGET."「{$this->label}」的 key 不能是空字串。");
        }
        $this->rowKey = $key;

        return $this;
    }

    /**
     * Show the tool as a button on the row instead of only in the ⋯ menu (two exposed row actions
     * and tools at most). Ignored outside rowActions().
     */
    public function exposed(bool $on = true): static
    {
        $this->exposed = $on;

        return $this;
    }

    /** @internal the key given with key(), or null for the default */
    public function rowToolKey(): ?string
    {
        return $this->rowKey;
    }

    /** @internal */
    public function isExposedRowTool(): bool
    {
        return $this->exposed;
    }

    /** @internal the widget's class name for messages: Button, Modal, DialogForm or DialogTable */
    public function widgetName(): string
    {
        return static::WIDGET;
    }

    /** @internal */
    public function toolLabel(): string
    {
        return $this->label;
    }

    /** @internal whether the URL is a per-row Closure (allowed in rowActions() only) */
    public function hasRowUrl(): bool
    {
        return $this->rowToolUrlSource() instanceof Closure;
    }

    /**
     * The URL for $row before it is checked: the fixed string, or what the Closure returns (null:
     * not on this row). Whatever the Closure throws is passed on.
     *
     * @internal
     */
    public function rowUrlFor(Model $row): mixed
    {
        $source = $this->rowToolUrlSource();

        return $source instanceof Closure ? $source($row) : $source;
    }

    /**
     * $url checked by the rule of this widget (Guard::href for a link, Guard::path for the fetching
     * kinds); throws InvalidArgumentException when it is refused.
     *
     * @internal
     */
    public function checkRowUrl(mixed $url): string
    {
        if (! is_string($url)) {
            throw new InvalidArgumentException(static::WIDGET."「{$this->label}」的網址 Closure 必須回傳字串或 null，收到 ".get_debug_type($url).'。');
        }

        return $this->checkUrl($url);
    }

    /** A Closure URL outside rowActions() fails here, from toNode(). */
    protected function refuseRowUrl(): void
    {
        if ($this->hasRowUrl()) {
            throw new InvalidArgumentException(static::WIDGET."「{$this->label}」的網址是 Closure：只有 Grid 的 rowActions() 能依每一列決定網址。這裡請改用固定的網址字串。");
        }
    }

    /**
     * The RowToolDef's common part: key, kind, label, icon, tooltip, exposed.
     *
     * @return array<string, mixed>
     */
    protected function rowToolBase(string $key): array
    {
        return ['key' => $key, 'kind' => $this->rowToolKind(), 'label' => $this->label]
            + ($this->icon !== null ? ['icon' => $this->icon] : [])
            + ($this->tooltip !== null ? ['tooltip' => $this->tooltip] : [])
            + ($this->exposed ? ['exposed' => true] : []);
    }

    /** @internal link, modal, dialogForm or dialogTable */
    abstract public function rowToolKind(): string;

    /**
     * @internal the RowToolDef under $key
     *
     * @return array<string, mixed>
     */
    abstract public function rowToolDef(string $key): array;

    abstract protected function rowToolUrlSource(): string|Closure|null;

    abstract protected function checkUrl(string $url): string;
}
