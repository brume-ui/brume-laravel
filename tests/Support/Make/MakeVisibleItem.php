<?php

namespace Brume\Tests\Support\Make;

use Illuminate\Database\Eloquent\Model;

/** make_items through a `$visible` whitelist, with the supplier key hidden. */
class MakeVisibleItem extends Model
{
    protected $table = 'make_items';

    protected $visible = ['id', 'code', 'name', 'make_supplier_id', 'created_at'];

    protected $hidden = ['make_supplier_id'];
}
