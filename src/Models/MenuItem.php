<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row of the stored menu (`brume_menu`). A `page` targets a resource key, a `link` a url (optionally behind a permission),
 * a `group` only holds children. Titles are stored as given, so a translation key keeps following the locale.
 */
final class MenuItem extends Model
{
    public const TYPES = ['page', 'link', 'group'];

    protected $table = 'brume_menu';

    protected $fillable = ['parent_id', 'order', 'type', 'title', 'icon', 'target', 'permission', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'order' => 'integer', 'parent_id' => 'integer'];
    }

    /** @return BelongsTo<MenuItem, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<MenuItem, $this> children in order, rows without an order last */
    public function children(): HasMany
    {
        $order = $this->getConnection()->getQueryGrammar()->wrap('order');

        return $this->hasMany(self::class, 'parent_id')->orderByRaw($order.' is null')->orderBy('order')->orderBy('id');
    }
}
