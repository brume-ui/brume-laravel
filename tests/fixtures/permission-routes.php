<?php

// Host routes for the route authorization tests, loaded inside the Brume project group.

use Brume\Grid\Grid;
use Brume\Tests\Support\Controllers\AuthzOrderResource;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;

Route::brumeResource('orders', AuthzOrderResource::class)->names('brume.orders');
// A grid that grants only view: its update-level endpoints (an unmarked editable column needs
// ledger.update) need a name the catalog does not have.
Route::brumeGrid('ledger', function () {
    $grid = Grid::make(Order::class)->title('Ledger');
    $grid->column('number');
    $grid->column('customer')->editable();

    return $grid;
})->name('brume.ledger');

Route::get('reports', fn () => 'reports ok')->name('brume.reports');
Route::get('order-stats', fn () => 'stats ok')->brumePermission('orders.view')->name('brume.order-stats');
Route::get('refunds', fn () => 'refunds ok')->brumePermission('orders.refund')->name('brume.refunds');
Route::get('audit', fn () => 'audit ok')->permissionKey('audit')->label('稽核')->name('brume.audit');
Route::get('nightly', fn () => 'nightly ok')->brumePermission('nightly.update')->name('brume.nightly');
