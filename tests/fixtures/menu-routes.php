<?php

// Host routes for the menu tests: the route authorization fixture plus a keyed plain route whose url needs a second
// permission besides its key's view (a page item must check what brume.authorize checks, not only <key>.view).

use Illuminate\Support\Facades\Route;

require __DIR__.'/permission-routes.php';

Route::get('sales', fn () => 'sales ok')->permissionKey('sales')->label('銷售')->brumePermission('sales.export')->name('brume.sales');
