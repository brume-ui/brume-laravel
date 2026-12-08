<?php

namespace Brume\Admin;

use Brume\Facades\Brume;
use Brume\Grid\Content;
use Brume\Grid\Grid;
use Brume\Models\OperationLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Lang;

/**
 * 操作紀錄 (`brume.logs`, route brume.auth.logs.index), spec §7: the operation log, newest first, read only. The grid declares
 * no create, edit, delete, export, actions or editable cells, so every `_brume` endpoint that would write answers 404. 修改內容
 * opens the stored `changes`: a before/after table for a field diff, key and value otherwise.
 */
class OperationLogPage
{
    public function __invoke(): Grid
    {
        $resources = [];
        $resourceLabel = function (?string $key) use (&$resources): ?string {
            if ($key === null || $key === '') {
                return null;
            }

            return $resources[$key] ??= Brume::permissions()->resource($key)['label'] ?? $key;
        };

        // The tie-break on id keeps rows written in the same second newest first too (the grid's own ends on id ascending).
        $grid = Grid::make(OperationLog::query()->orderByDesc('created_at')->orderByDesc('id'))->title(__('brume::menu.logs'));

        $grid->column('created_at', __('brume::oplog.columns.created_at'))
            ->display(fn (?CarbonInterface $at) => $at?->format('Y-m-d H:i:s'));
        $grid->column('username', __('brume::oplog.columns.username'))->primary();
        $grid->column('event', __('brume::oplog.columns.event'))->display(fn (?string $event) => self::eventLabel((string) $event));
        $grid->column('resource', __('brume::oplog.columns.resource'))->display(fn (?string $key) => $resourceLabel($key));
        $grid->column('permission', __('brume::oplog.columns.permission'));
        $grid->column('record_key', __('brume::oplog.columns.record_key'))->limit(40);
        $grid->column('ip', __('brume::oplog.columns.ip'));
        // The cell itself shows only the 查看 button: the changes go out once, in the dialog's content.
        $grid->column('changes', __('brume::oplog.columns.changes'))
            ->display(fn () => null)
            ->modal(fn (OperationLog $log) => self::changesTable($log->changes), __('brume::oplog.dialog.title'));

        $filters = $grid->filters();
        $filters->like('username', __('brume::oplog.filters.username'));
        $filters->between('created_at', __('brume::oplog.filters.created_at'))->date(withTime: true);
        $present = OperationLog::query()->whereNotNull('resource')->distinct()->orderBy('resource')->pluck('resource');
        if ($present->isNotEmpty()) {
            // Left out while no row has a resource: a select needs options, and there is nothing to narrow.
            $filters->equal('resource', __('brume::oplog.filters.resource'))
                ->select($present->mapWithKeys(fn (string $key) => [$key => $resourceLabel($key)])->all());
        }
        $filters->equal('event', __('brume::oplog.filters.event'))
            ->select(array_combine(OperationLog::EVENTS, array_map(self::eventLabel(...), OperationLog::EVENTS)));

        return $grid;
    }

    /** A Brume event in the request's locale; a project's own event name (Brume::log()) as it is. */
    protected static function eventLabel(string $event): string
    {
        return Lang::has('brume::oplog.events.'.$event) ? __('brume::oplog.events.'.$event) : $event;
    }

    /**
     * The dialog for $changes: 欄位/修改前/修改後 when every entry is exactly {old, new} (create, update, quick_create, cell),
     * key and value otherwise (action, export, a project's own shape); null when there is nothing to show.
     *
     * @param  array<array-key, mixed>|null  $changes
     */
    protected static function changesTable(?array $changes): ?Content
    {
        if ($changes === null || $changes === []) {
            return null;
        }

        // Not array_all(): PHP 8.3 is supported.
        $isDiff = collect($changes)->every(fn (mixed $entry) => is_array($entry) && count($entry) === 2 && array_key_exists('old', $entry) && array_key_exists('new', $entry));
        if ($isDiff) {
            $rows = [];
            foreach ($changes as $field => $entry) {
                $rows[] = ['field' => (string) $field, 'old' => self::text($entry['old']), 'new' => self::text($entry['new'])];
            }

            return Content::table([
                'field' => __('brume::oplog.dialog.field'),
                'old' => __('brume::oplog.dialog.old'),
                'new' => __('brume::oplog.dialog.new'),
            ], $rows);
        }

        $rows = [];
        foreach ($changes as $key => $value) {
            $rows[] = ['key' => (string) $key, 'value' => self::text($value)];
        }

        return Content::table(['key' => __('brume::oplog.dialog.field'), 'value' => __('brume::oplog.dialog.value')], $rows);
    }

    /** A stored value as a cell: a string or number as it is, null as an empty cell, anything else as pretty JSON. */
    protected static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_string($value), is_int($value), is_float($value) => (string) $value,
            default => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }
}
