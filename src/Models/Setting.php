<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One stored setting (`brume_settings`): a full dotted key (e.g. 'brume.name') and its JSON value. Written and read only
 * through Brume\Settings\SettingsStore, on the default connection.
 */
final class Setting extends Model
{
    public const CREATED_AT = null;

    protected $table = 'brume_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
