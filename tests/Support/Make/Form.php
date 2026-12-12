<?php

namespace Brume\Tests\Support\Make;

use Illuminate\Database\Eloquent\Model;

/** A model whose short name clashes with Brume\Form\Form in a generated file. */
class Form extends Model
{
    protected $table = 'make_suppliers';

    public $timestamps = false;
}
