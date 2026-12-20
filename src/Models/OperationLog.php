<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of the operation log (`brume_operation_logs`, spec §7), written by OperationLogger. Rows are never updated, so there
 * is no updated_at. `php artisan model:prune` removes rows older than `brume.operation_log.retention_days`.
 */
final class OperationLog extends Model
{
    use MassPrunable;

    /** The events Brume itself writes; Brume::log() also accepts a project's own event names. */
    public const EVENTS = ['login', 'login_failed', 'logout', 'create', 'update', 'delete', 'action', 'cell', 'quick_create', 'reorder', 'export'];

    public const UPDATED_AT = null;

    protected $table = 'brume_operation_logs';

    protected $fillable = ['operation_id', 'user_id', 'username', 'event', 'permission', 'resource', 'record_key', 'changes', 'ip', 'user_agent'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'user_id' => 'integer'];
    }

    /** @return Builder<OperationLog> rows past the retention; none when the retention is null or 0 (keep forever) */
    public function prunable(): Builder
    {
        $days = (int) config('brume.operation_log.retention_days');

        return $days > 0
            ? self::query()->where('created_at', '<', now()->subDays($days))
            : self::query()->whereRaw('1 = 0');
    }
}
