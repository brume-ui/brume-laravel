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

    /**
     * A link's url: only http://, https:// or a single leading slash; no whitespace or control characters (browsers drop some,
     * which could turn "/\t/x" into "//x"). The editor validates with it and MenuBuilder drops stored links that fail it.
     */
    public const URL_PATTERN = '^(?:[Hh][Tt][Tt][Pp][Ss]?://[^\s\x00-\x1F\x7F]+|/(?![/\\\\])[^\s\x00-\x1F\x7F]*)$';

    /** Whether $url passes URL_PATTERN, checked the way the editor's validation checks it. */
    public static function isSafeUrl(string $url): bool
    {
        return preg_match('~'.self::URL_PATTERN.'~uD', $url) === 1;
    }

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
