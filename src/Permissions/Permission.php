<?php

namespace Brume\Permissions;

use Attribute;

/**
 * A custom ability on a resource controller: #[Permission('refund', '退款')] adds `<key>.refund`
 * to the catalog, after the built-in abilities.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Permission
{
    public function __construct(public string $ability, public string $label) {}
}
