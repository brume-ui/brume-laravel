<?php

namespace Brume\Tests\Support\Make;

use Illuminate\Database\Eloquent\Model;

/**
 * An existing model with an existing table (tests/database/migrations), as brume:make expects.
 */
class MakeItem extends Model
{
    protected $guarded = [];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'status' => MakeStatus::class,
            'released_on' => 'date',
            'published_at' => 'datetime',
            'meta' => 'array',
            'password' => 'hashed',
        ];
    }
}
