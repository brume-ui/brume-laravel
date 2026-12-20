<?php

use Illuminate\Support\Facades\DB;

it('converts existing showcase tag strings into JSON arrays and back on a scratch database', function () {
    onScratchConnection(function ($db, $schema) {
        $schema->create('orders', fn ($table) => $table->id());
        $schema->create('showcase_items', function ($table) {
            $table->id();
            $table->string('tags');
            $table->unsignedInteger('price');
            $table->unsignedTinyInteger('rating');
        });
        $original = ['特價,0,new', ''];
        foreach ($original as $tags) {
            $db->table('showcase_items')->insert(['tags' => $tags, 'price' => 10, 'rating' => 3]);
        }
        DB::usingConnection('scratch', function () use ($db, $original) {
            $migration = require __DIR__.'/../../../workbench/database/migrations/2026_10_29_100000_add_form_columns_to_showcase_items_table.php';
            $read = fn () => $db->table('showcase_items')->orderBy('id')->pluck('tags');
            $migration->up();
            expect($read()->map(fn ($tags) => json_decode($tags, true, flags: JSON_THROW_ON_ERROR))->all())->toBe([['特價', '0', 'new'], []]);
            $migration->down();
            expect($read()->all())->toBe($original);
        });
    });
});
