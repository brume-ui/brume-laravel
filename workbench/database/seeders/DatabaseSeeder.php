<?php

namespace Workbench\Database\Seeders;

use Brume\Models\User;
use Carbon\CarbonImmutable;
use Faker\Factory as Faker;
use Faker\Generator;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Workbench\App\Models\Order;
use Workbench\App\Models\ShowcaseItem;

/**
 * Demo data for the workbench and the e2e suite. Faker is seeded, so every run produces the
 * same admins and orders in the same order (stable assertions and screenshots).
 */
class DatabaseSeeder extends Seeder
{
    public const FAKE_ADMINS = 35;

    public const ORDERS = 60;

    public const SHOWCASE_ITEMS = 60;

    /** The newest order; the dashboard reports the months up to this one. */
    public const LAST_ORDER_AT = '2026-10-27 18:00:00';

    public function run(): void
    {
        $faker = Faker::create('zh_TW');
        $faker->seed(20261027);

        $start = CarbonImmutable::parse('2026-01-05 09:00:00');

        User::query()->forceCreate([
            'username' => 'admin',
            'password' => 'admin1234',
            'name' => '系統管理員',
            'is_super' => true,
            'created_at' => $start,
            'updated_at' => $start,
        ]);

        // One hash for every fake admin keeps seeding fast; nobody logs in as them.
        $password = Hash::make('password');

        for ($i = 1; $i <= self::FAKE_ADMINS; $i++) {
            $createdAt = $start->addDays($i * 7)->addMinutes($faker->numberBetween(0, 8 * 60));

            User::query()->forceCreate([
                'username' => sprintf('%s%02d', $faker->unique()->userName(), $i),
                'password' => $password,
                'name' => $faker->name(),
                'is_super' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        $this->call(CompositionSeeder::class);
        $this->seedOrders();
        $this->seedShowcaseItems();

        // Last, so the Faker streams above (and the rows they make) stay exactly as before.
        $this->call(CatalogSeeder::class);
        $this->call(OrderingSeeder::class);
        $this->call(PermissionSeeder::class);
        $this->call(PartnerApplicationSeeder::class);
    }

    /**
     * Grid 示範: one item a day up to LAST_ORDER_AT, each owned by one of the first six admins.
     */
    private function seedShowcaseItems(): void
    {
        app(Generator::class, ['locale' => 'zh_TW'])->seed(20261030);

        $last = CarbonImmutable::parse(self::LAST_ORDER_AT);

        ShowcaseItem::factory()
            ->count(self::SHOWCASE_ITEMS)
            ->state(new Sequence(function (Sequence $sequence) use ($last) {
                $createdAt = $last->subDays(self::SHOWCASE_ITEMS - 1 - $sequence->index);

                return [
                    'owner_id' => $sequence->index % 6 + 1,
                    'is_featured' => $sequence->index % 5 === 0,
                    'secret_note' => '內部採購備註',
                    'contact_email' => 'shop@example.test',
                    'starts_at' => '2026-11-01',
                    'ends_at' => '2026-11-30',
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            }))
            ->create();

        // Fixed demo numbers (no Faker draws): a landline with an extension, a bracketed area code and an international prefix.
        $ids = ShowcaseItem::query()->orderBy('id')->limit(3)->pluck('id');
        foreach (['02-2345-6789#123', '(04)2345-6789', '+886 2 8765 4321'] as $index => $tel) {
            ShowcaseItem::query()->whereKey($ids[$index])->update(['contact_tel' => $tel]);
        }

        // Fixed values for the small input fields on the same three items.
        $small = [
            ['server_ip' => '192.168.10.21', 'discount_rate' => '12.50', 'volume' => 35, 'weight_min' => '1.25', 'weight_max' => '3.50', 'icon' => 'package', 'opens_at' => '09:00:00', 'closes_at' => '18:30:00', 'reminder_at' => '08:45:00', 'birth_month' => 3, 'founded_year' => 1998, 'timezone' => 'Asia/Taipei'],
            ['server_ip' => '2001:db8::8a2e:370:7334', 'discount_rate' => '5.00', 'volume' => 70, 'weight_min' => '0.50', 'weight_max' => '0.50', 'icon' => 'lamp', 'opens_at' => '22:00:00', 'closes_at' => '06:00:00', 'reminder_at' => '21:30:00', 'birth_month' => 11, 'founded_year' => 2005, 'timezone' => 'Europe/Berlin'],
            ['server_ip' => '10.0.0.5', 'discount_rate' => '0.00', 'volume' => 0, 'weight_min' => '10.00', 'weight_max' => '25.75', 'icon' => 'coffee', 'opens_at' => '07:30:00', 'closes_at' => '15:00:00', 'reminder_at' => '07:00:00', 'birth_month' => 12, 'founded_year' => 2020, 'timezone' => 'America/New_York'],
        ];
        foreach ($small as $index => $values) {
            ShowcaseItem::query()->whereKey($ids[$index])->update($values);
        }

        // Fixed values for the structural fields on the same three items (all three shipping branches).
        $structural = [
            [
                'specs' => ['材質' => '陶瓷', '容量' => '350 毫升', '產地' => '台灣'],
                'selling_points' => ['霧面釉不留指紋', '可微波、可洗碗機', '附贈木質杯墊'],
                'size_chart' => [
                    ['size' => 'S', 'chest' => 92, 'length' => 64, 'shoulder' => 40, 'fit' => 'regular'],
                    ['size' => 'M', 'chest' => 98, 'length' => 67, 'shoulder' => 42, 'fit' => 'loose', 'ease' => '下擺略寬'],
                ],
                'shipping_method' => 'home', 'delivery_slot' => 'afternoon',
                'related_categories' => ['3', '4'], 'badges' => ['hot', 'gift'], 'brand' => '霧島生活',
                'internal_code' => 'K-0301', 'warranty_months' => 12,
            ],
            [
                'specs' => ['材質' => '亞麻', '尺寸' => '45 × 30 公分'],
                'selling_points' => ['天然纖維', '耐洗不縮水'],
                'size_chart' => [['size' => 'F', 'chest' => 0, 'length' => 45, 'shoulder' => 0, 'fit' => 'regular']],
                'shipping_method' => 'store', 'store_chain' => 'family',
                'related_categories' => ['7'], 'badges' => ['eco'], 'brand' => '織田布行',
            ],
            [
                'specs' => new \stdClass, // stored as {}
                'selling_points' => [],
                'size_chart' => [],
                'shipping_method' => 'pickup', 'pickup_note' => '週末下午到店',
                'related_categories' => [], 'badges' => [], 'brand' => null,
            ],
        ];
        foreach ($structural as $index => $values) {
            ShowcaseItem::query()->findOrFail($ids[$index])->forceFill($values)->save(); // through the model: the JSON casts
        }

        // Markdown text and map points on the same three items: a full document, a short one and none;
        // two points (the first with trailing zeros, as a decimal(10,7) column returns them) and none.
        $markdown = [
            [
                'description_md' => implode("\n", [
                    '## 霧島手作馬克杯',
                    '',
                    '每只杯子都由師傅**手工拉坯**、施釉後以 1250 度高溫燒製，*每一只的紋理都略有不同*。',
                    '',
                    '| 容量 | 重量 | 適用 |',
                    '| --- | --- | --- |',
                    '| 350 毫升 | 320 公克 | 微波、洗碗機 |',
                    '',
                    '出貨前檢查：',
                    '',
                    '- [x] 外觀檢查',
                    '- [x] 容量測試',
                    '- [ ] 禮盒包裝（需另購）',
                    '',
                    '更多保養方式請見 https://example.test/care 。~~舊款釉色已停產~~',
                ]),
                'store_lat' => '25.0339000', 'store_lng' => '121.5645000',
            ],
            ['description_md' => "亞麻桌巾，**天然纖維**，可機洗。\n", 'store_lat' => '22.6273000', 'store_lng' => '120.3014000'],
            ['description_md' => null, 'store_lat' => null, 'store_lng' => null],
        ];
        foreach ($markdown as $index => $values) {
            ShowcaseItem::query()->whereKey($ids[$index])->update($values);
        }
    }

    /**
     * One order every three days for the ~6 months before LAST_ORDER_AT, oldest first. Public for the e2e-only
     * /admin/_demo/orders/reset route, which puts these orders back after other specs shipped, deleted and added some.
     */
    public function seedOrders(): void
    {
        // OrderFactory draws from this shared zh_TW Faker instance; seed it for stable data.
        app(Generator::class, ['locale' => 'zh_TW'])->seed(20261028);

        $last = CarbonImmutable::parse(self::LAST_ORDER_AT);

        // Categories come from their own engine, not Faker: seeding a Faker reseeds PHP's global
        // mt_rand, which would change every other order field (customers, amounts, statuses).
        $categories = new Randomizer(new Mt19937(20261029));

        Order::factory()
            ->count(self::ORDERS)
            ->state(new Sequence(function (Sequence $sequence) use ($last, $categories) {
                $createdAt = $last
                    ->subDays((self::ORDERS - 1 - $sequence->index) * 3)
                    ->subMinutes(($sequence->index * 97) % 480);

                return [
                    'number' => sprintf('BR-%s-%03d', $createdAt->format('Ymd'), $sequence->index + 1),
                    'category' => Order::CATEGORIES[$categories->getInt(0, count(Order::CATEGORIES) - 1)],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            }))
            ->create();
    }
}
