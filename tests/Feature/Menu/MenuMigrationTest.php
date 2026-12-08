<?php

use Brume\Menu\MenuImporter;
use Brume\Models\MenuItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

const MENU_MIGRATION = __DIR__.'/../../../database/migrations/2026_12_08_000001_create_brume_menu_table.php';

function runMenuMigration(): void
{
    (require MENU_MIGRATION)->up();
}

beforeEach(fn () => Schema::drop('brume_menu'));

it('logs each import warning on migrate', function () {
    config(['brume.menu' => [
        ['title' => 'G', 'children' => [['title' => 'deep', 'children' => [['title' => 'x', 'url' => '/x']]]]],
    ]]);
    Log::spy();

    runMenuMigration();

    expect(MenuItem::query()->where('title', 'G')->exists())->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'deep'))->once();
});

it('logs and reports a failed import, keeping the table', function () {
    app()->bind(MenuImporter::class, fn () => throw new RuntimeException('boom'));
    Exceptions::fake();
    Log::spy();

    runMenuMigration();

    expect(Schema::hasTable('brume_menu'))->toBeTrue();
    Exceptions::assertReported(RuntimeException::class);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'boom') && str_contains($message, 'brume:menu-import'))->once();
});

it('imports into the connection the migration runs on', function () {
    // `php artisan migrate --database=other`: Laravel makes the migration's connection the default while up() runs, so the
    // rows land next to the table, never in the app's usual connection.
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);

    $this->artisan('migrate', ['--database' => 'other', '--path' => realpath(MENU_MIGRATION), '--realpath' => true])->assertExitCode(0);

    expect(DB::connection('other')->table('brume_menu')->count())->toBeGreaterThan(0)
        ->and(Schema::hasTable('brume_menu'))->toBeFalse()
        ->and(config('database.default'))->not->toBe('other');
});
