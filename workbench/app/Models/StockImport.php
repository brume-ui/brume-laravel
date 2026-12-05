<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

/** Workbench demo model behind Grid 示範's 「匯入庫存」: one uploaded CSV of `sku,stock` lines and what it changed. */
class StockImport extends Model
{
    protected $table = 'stock_imports';

    protected $guarded = [];

    protected $casts = ['updated_count' => 'integer', 'skipped_count' => 'integer'];
}
