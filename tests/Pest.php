<?php

use Brume\Models\Role;
use Brume\Models\User;
use Brume\Tests\Support\Accounts\Account;
use Brume\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use Workbench\App\Http\Controllers\ProductCategoryController;
use Workbench\App\Http\Controllers\ShowcaseStockController;
use Workbench\App\Http\Controllers\StockImportController;

uses(TestCase::class)->in('Feature');
uses(RefreshDatabase::class)->in('Feature');

// The Go parity fixtures are written from SQLite (the tests use SQLite-only SQL), so they run on SQLite only.
uses()->beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Go parity fixtures are written from SQLite');
    }
})->in('Feature/GoParity');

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
    Route::prefix('admin')->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

/** Custom-table mode (spec §6.2): Brume signs in rows of the shared `accounts` fixture table by email. */
function useOwnAccountsTable(): void
{
    config([
        'brume.auth.model' => Account::class,
        'brume.auth.table' => 'accounts',
        'brume.auth.username' => 'email',
        'auth.providers.brume.model' => Account::class,
    ]);
    Auth::forgetGuards();
}

/** A row of the shared accounts table: a super staff member by default, `is_staff: false` for a customer. */
function account(array $attributes = []): Account
{
    return Account::query()->forceCreate([
        'email' => 'staff@example.test',
        'name' => '員工',
        'password' => 'secret-password',
        'is_staff' => true,
        'is_super' => true,
        ...$attributes,
    ]);
}

/** Physical fixtures must exercise the same server as RefreshDatabase. */
function brumeServerDriver(): ?string
{
    $driver = getenv('BRUME_TEST_DB');

    return in_array($driver, ['mysql', 'pgsql'], true) ? $driver : null;
}

/**
 * Runs $steps while `brume_operation_logs` is missing, and puts it back afterwards.
 *
 * The table is renamed away, never dropped inside the test: on MySQL any DDL commits the RefreshDatabase
 * transaction, and every savepoint the request under test takes afterwards is void. A server driver renames it
 * through a second connection, so the test transaction stays open as it is. In-memory SQLite has one connection,
 * and its DDL is transactional.
 */
function withoutOperationLogTable(Closure $steps): void
{
    $default = config('database.default');
    $server = DB::connection()->getDriverName() !== 'sqlite';
    if ($server) {
        config(['database.connections.oplog_ddl' => config("database.connections.$default")]);
        // The test transaction must not hold the table yet. Fail instead of waiting if it does.
        DB::connection('oplog_ddl')->statement(DB::connection()->getDriverName() === 'pgsql' ? "set lock_timeout = '5s'" : 'set session lock_wait_timeout = 5');
    }
    $schema = Schema::connection($server ? 'oplog_ddl' : $default);
    $schema->rename('brume_operation_logs', 'brume_operation_logs_away');
    try {
        $steps();
    } finally {
        $schema->rename('brume_operation_logs_away', 'brume_operation_logs');
        if ($server) {
            DB::purge('oplog_ddl');
        }
    }
}

/**
 * Runs $steps against a scratch connection of their own (a new SQLite file, or a server test database under a
 * random table prefix), then drops what they made. The suite's own tables are never touched.
 */
function onScratchConnection(Closure $steps): void
{
    $original = config('database.default');
    $driver = brumeServerDriver();
    $prefix = 'scratch'.bin2hex(random_bytes(3)).'_';
    $file = storage_path("framework/testing/{$prefix}accounts.sqlite");
    if ($driver === null) {
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        touch($file);
    }
    config(['database.connections.scratch' => $driver
        ? [...config("database.connections.$driver"), 'prefix' => $prefix]
        : ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
    try {
        $steps(DB::connection('scratch'), Schema::connection('scratch'));
    } finally {
        if ($driver) {
            $schema = Schema::connection('scratch');
            if ($driver === 'mysql') {
                $schema->disableForeignKeyConstraints();
            } else {
                // PostgreSQL checks FK dependencies on DROP even with deferred constraints.
                $schema->dropIfExists('brume_role_permissions');
                $schema->dropIfExists('brume_role_user');
            }
            foreach ($schema->getTables() as $table) {
                if (str_starts_with($table['name'], $prefix)) {
                    $schema->drop(substr($table['name'], strlen($prefix)));
                }
            }
            if ($driver === 'mysql') {
                $schema->enableForeignKeyConstraints();
            }
        }
        DB::setDefaultConnection($original);
        DB::purge('scratch');
        if (is_file($file)) {
            unlink($file);
        }
    }
}
