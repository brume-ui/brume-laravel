<?php

// Host routes for the route authorization tests, loaded inside the Brume project group.

use Brume\Tests\Support\Controllers\AuthzOrderResource;
use Brume\Tests\Support\Controllers\OrderGridController;
use Illuminate\Support\Facades\Route;

Route::brumeResource('orders', AuthzOrderResource::class)->names('brume.orders');
// A grid that grants only view: its update-level endpoints need a name the catalog does not have.
Route::brumeGrid('ledger', OrderGridController::class)->name('brume.ledger');

Route::get('reports', fn () => 'reports ok')->name('brume.reports');
Route::get('order-stats', fn () => 'stats ok')->permission('orders.view')->name('brume.order-stats');
Route::get('refunds', fn () => 'refunds ok')->permission('orders.refund')->name('brume.refunds');
Route::get('audit', fn () => 'audit ok')->permissionKey('audit')->label('稽核')->name('brume.audit');
Route::get('nightly', fn () => 'nightly ok')->permission('nightly.update')->name('brume.nightly');
