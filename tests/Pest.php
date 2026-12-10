<?php

use Brume\Models\Role;
use Brume\Models\User;
use Brume\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Workbench\App\Http\Controllers\ProductCategoryController;
use Workbench\App\Http\Controllers\ShowcaseStockController;
use Workbench\App\Http\Controllers\StockImportController;

uses(TestCase::class)->in('Feature');
uses(RefreshDatabase::class)->in('Feature');

/** A signed-in-capable admin. Super by default, so "logged in = everything"; `super: false` for a role-bound user. */
function brumeUser(array $attributes = [], bool $super = true): User
{
    return User::query()->forceCreate([
        'username' => 'admin',
        'password' => 'secret-password',
        'name' => '管理員',
        'is_super' => $super,
        ...$attributes,
    ]);
}

/**
 * A non-super admin holding exactly $permissions through one role of their own.
 *
 * @param  list<string>  $permissions
 */
function brumeUserWith(array $permissions, array $attributes = []): User
{
    $slug = 'role-'.Str::random(8);
    $user = brumeUser(['username' => $slug, ...$attributes], super: false);
    $role = Role::query()->forceCreate(['name' => $slug, 'slug' => $slug]);
    $role->syncPermissions($permissions);
    $user->roles()->attach($role);

    return $user;
}

/**
 * The routes Grid 示範's list tools point at (toolbar link and dialogs, the row form), for a test that registers
 * Grid 示範 on its own. Call it inside the test's `admin` route group.
 */
function gridShowcaseToolRoutes(): void
{
    Route::brumeResource('product-categories', ProductCategoryController::class)->names('brume.product-categories');
    Route::brumeResource('stock-imports', StockImportController::class)->names('brume.stock-imports');
    Route::brumeResource('showcase-stock', ShowcaseStockController::class)->names('brume.showcase-stock');
    Route::get('fragments/stock-imports', [StockImportController::class, 'log'])->name('brume.fragments.stock-imports');
}

/**
 * The message of the exception $fn throws. Fails when nothing is thrown, so a test that asserts on
 * the text can never pass silently.
 */
function thrownMessage(Closure $fn, string $class = InvalidArgumentException::class): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($class);

        return $e->getMessage();
    }

    throw new AssertionFailedError("Expected {$class} to be thrown, nothing was.");
}

/** JSON object property order is driver-defined (MySQL reorders keys); list order is kept. */
function jsonKeysSorted(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $value = get_object_vars($value);
    }
    if (! is_array($value)) {
        return $value;
    }
    $value = array_map(jsonKeysSorted(...), $value);
    if (! array_is_list($value)) {
        ksort($value);
    }

    return $value;
}

/**
 * JSON text with every object's keys sorted, so a column compares the same on drivers that keep
 * the written bytes (SQLite) and on those that re-serialise native JSON (MySQL, Postgres).
 * Objects stay objects and lists stay lists. Non-JSON text is returned unchanged.
 */
function jsonNorm(?string $json): ?string
{
    if ($json === null) {
        return null;
    }
    $decoded = json_decode($json);
    if ($decoded === null && strtolower(trim($json)) !== 'null') {
        return $json;
    }
    $sort = function (mixed $value) use (&$sort): mixed {
        if ($value instanceof stdClass) {
            $vars = array_map($sort, get_object_vars($value));
            ksort($vars, SORT_STRING);

            return (object) $vars;
        }

        return is_array($value) ? array_map($sort, $value) : $value;
    };

    return json_encode($sort($decoded));
}

/** Registers routes under the admin prefix and refreshes the name lookups (menu tests). */
function menuRoutes(Closure $routes): void
{
    Illuminate\Support\Facades\Route::prefix('admin')->group($routes);
    Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
}
