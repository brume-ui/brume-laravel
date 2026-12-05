<?php

namespace Workbench\Database\Seeders;

use Illuminate\Database\Seeder;
use Workbench\App\Models\ShowcaseItem;
use Workbench\App\Models\StockImport;

/**
 * The e2e list-tools rows (not part of DatabaseSeeder, so Grid 示範 keeps its 60 items): 41 Grid 示範 items
 * `LT-001`…`LT-041` with fixed values, priced 110…510 in steps of 10 and stocked 51…91, so a search for
 * `LT-` with 20 rows a page ends on a third page holding exactly one row. Run again, it puts them back as
 * they were and forgets the stock imports. The workbench-only `_demo/list-tools/reset` route runs it.
 */
class ListToolsSeeder extends Seeder
{
    public const COUNT = 41;

    public function run(): void
    {
        ShowcaseItem::query()->where('sku', 'like', 'LT-%')->delete();
        StockImport::query()->delete();

        $categories = array_keys(ShowcaseItem::CATEGORIES);
        for ($i = 1; $i <= self::COUNT; $i++) {
            ShowcaseItem::factory()->create([
                'name' => sprintf('列表工具 %02d', $i),
                'sku' => sprintf('LT-%03d', $i),
                'slogan' => '放在桌上剛剛好',
                'note' => null,
                'description' => '手工製作，每一件的紋路都略有不同，適合日常使用也適合送禮。',
                'category' => $categories[$i % count($categories)],
                'status' => 'paid',
                'warehouse' => 'taipei',
                'price' => 100 + $i * 10,
                'stock' => 50 + $i,
                'progress' => 50,
                'rating' => 1 + $i % 5,
                'views' => 1000 + $i,
                'tags' => ['gift'],
                'channels' => ['web'],
                'meta' => ['color' => 'teal'],
                'images' => ['/admin/_demo/swatch/teal.svg'],
                'attachments' => [['url' => '/admin/_demo/swatch/teal.svg?download=1', 'name' => '色票.svg']],
                'variants' => [['size' => 'S', 'stock' => 5], ['size' => 'M', 'stock' => 8]],
                'is_active' => true,
                'is_featured' => false,
                'is_new' => false,
                'released_at' => '2026-06-01',
            ]);
        }
    }
}
