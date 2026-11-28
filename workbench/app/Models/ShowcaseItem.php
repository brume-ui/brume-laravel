<?php

namespace Workbench\App\Models;

use Brume\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Workbench\Database\Factories\ShowcaseItemFactory;

/**
 * Workbench demo model behind Grid 示範: a product with a column for every Grid feature.
 *
 * @property string $name
 * @property string $sku
 * @property list<string> $tags TAGS keys
 * @property list<string> $channels CHANNELS keys
 * @property array{color: string} $meta
 */
class ShowcaseItem extends Model
{
    /** @use HasFactory<ShowcaseItemFactory> */
    use HasFactory;

    public const CATEGORIES = ['stationery' => '文具', 'kitchen' => '廚房', 'textile' => '布品', 'lighting' => '燈具'];

    /** Same codes as Order::STATUSES; the cell is the registered OrderStatus component. */
    public const STATUSES = ['pending' => '待付款', 'paid' => '已付款', 'shipped' => '已出貨', 'completed' => '已完成', 'cancelled' => '已取消'];

    public const WAREHOUSES = ['taipei' => '台北', 'taichung' => '台中', 'kaohsiung' => '高雄'];

    public const RATINGS = [1 => '1 星', 2 => '2 星', 3 => '3 星', 4 => '4 星', 5 => '5 星'];

    public const TAGS = ['gift' => '禮品', 'eco' => '環保', 'limited' => '限量', 'handmade' => '手作'];

    public const SHIPPING_METHODS = ['home' => '宅配到府', 'store' => '超商取貨', 'pickup' => '門市自取'];

    public const DELIVERY_SLOTS = ['morning' => '上午（9–12 時）', 'afternoon' => '下午（12–17 時）', 'evening' => '晚上（17–20 時）'];

    public const STORE_CHAINS = ['seven' => '7-ELEVEN', 'family' => '全家', 'hilife' => '萊爾富', 'ok' => 'OK mart'];

    public const BADGES = ['new' => '新品', 'hot' => '熱銷', 'limited' => '限量', 'eco' => '環保標章', 'handmade' => '職人手作', 'gift' => '送禮首選'];

    public const BRANDS = ['霧島生活', '森野工房', '白川器物', '港町雜貨', '山居日常', '半畝設計', '澄光燈飾', '織田布行'];

    /** Related-category tree rows: id, name, parent_id (0 = top level). */
    public const CATEGORY_TREE = [
        ['id' => 1, 'name' => '廚房用品', 'parent_id' => 0],
        ['id' => 2, 'name' => '餐具', 'parent_id' => 1],
        ['id' => 3, 'name' => '杯盤', 'parent_id' => 2],
        ['id' => 4, 'name' => '刀叉匙', 'parent_id' => 2],
        ['id' => 5, 'name' => '烹調器具', 'parent_id' => 1],
        ['id' => 6, 'name' => '居家布品', 'parent_id' => 0],
        ['id' => 7, 'name' => '桌巾與餐墊', 'parent_id' => 6],
        ['id' => 8, 'name' => '抱枕與毯子', 'parent_id' => 6],
        ['id' => 9, 'name' => '文具', 'parent_id' => 0],
        ['id' => 10, 'name' => '燈具', 'parent_id' => 0],
    ];

    public const CHANNELS = ['web' => '官網', 'store' => '門市', 'app' => 'App'];

    /** meta->color values and the swatch color the image route draws. */
    public const COLORS = [
        'teal' => ['青', '#0e7490'],
        'sand' => ['沙', '#b08d57'],
        'slate' => ['灰', '#64748b'],
        'rose' => ['玫瑰', '#be4b62'],
    ];

    protected $hidden = ['secret_note'];

    // Values for Grid-only columns that are intentionally absent from the product form.
    protected $attributes = [
        'description' => '', 'warehouse' => 'taipei', 'progress' => 0, 'views' => 0,
        'channels' => '[]', 'images' => '[]', 'attachments' => '[]', 'variants' => '[]',
        'meta' => '{"color":"teal"}', 'tags' => '[]', 'is_featured' => false, 'is_new' => true,
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'stock' => 'integer',
            'progress' => 'integer',
            'rating' => 'decimal:1',
            'views' => 'integer',
            'channels' => 'array',
            'tags' => 'array',
            'gallery' => 'array',
            'documents' => 'array',
            'starts_at' => 'date',
            'ends_at' => 'date',
            'meta' => 'array',
            'images' => 'array',
            'attachments' => 'array',
            'variants' => 'array',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_new' => 'boolean',
            'released_at' => 'date',
            'discount_rate' => 'decimal:2',
            'weight_min' => 'decimal:2',
            'weight_max' => 'decimal:2',
            'volume' => 'integer',
            'birth_month' => 'integer',
            'founded_year' => 'integer',
            'specs' => 'array',
            'selling_points' => 'array',
            'size_chart' => 'array',
            'related_categories' => 'array',
            'badges' => 'array',
            'warranty_months' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    protected static function newFactory(): ShowcaseItemFactory
    {
        return ShowcaseItemFactory::new();
    }
}
