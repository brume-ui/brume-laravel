<?php

namespace Brume\Permissions;

use InvalidArgumentException;

/**
 * `->permission('refund')` on an action, an editable column or a widget: the node is left out of the
 * page for a user who lacks the permission, and its endpoint refuses them. A name without a dot is
 * relative: the key of the route that serves the page is put in front (`refund` on `orders` is
 * `orders.refund`). A name with a dot is used as is.
 */
trait HasPermission
{
    protected ?string $permission = null;

    public function permission(string $name): static
    {
        if (preg_match(KeyDeriver::ABILITY, $name) !== 1 && preg_match(KeyDeriver::NAME, $name) !== 1) {
            throw new InvalidArgumentException("權限名稱「{$name}」格式不對：相對名稱是一段小寫英文開頭的字（例如 refund，會補上所在路由的資源 key），完整名稱是 key.ability（例如 orders.refund）。");
        }
        $this->permission = $name;

        return $this;
    }

    /** @internal the name given to permission(), as given, or null when none was */
    public function requiredPermission(): ?string
    {
        return $this->permission;
    }
}
