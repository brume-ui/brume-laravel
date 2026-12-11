<?php

namespace Brume\Settings;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use LogicException;

/**
 * The settings page form's record: the stored settings undotted into nested attributes ('shop.phone' becomes
 * `shop => ['phone' => …]`), so a field named by its full setting key reads its value like any nested path. Never saved:
 * SettingsSaver writes through SettingsStore, one row per key.
 */
final class SettingsRecord extends Model
{
    protected $table = 'brume_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /** @param  array<string, mixed>  $settings  flat dotted key => value, as SettingsStore::all() returns them */
    public static function fromSettings(array $settings): self
    {
        $record = new self;
        $record->setRawAttributes(Arr::undot($settings), true);
        $record->exists = true;

        return $record;
    }

    /** The form's record id (page.record.id); the attributes are the settings, so it is not read from them. */
    public function getKey(): string
    {
        return SettingsForm::ID;
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('SettingsRecord 只用來顯示設定頁的表單，不能儲存；請改用 SettingsStore::put()。');
    }
}
