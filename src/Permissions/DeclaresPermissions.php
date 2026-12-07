<?php

namespace Brume\Permissions;

use Illuminate\Routing\Route;

/** The permission modifiers shared by the Grid and Resource registrars; they apply to every route the registrar made. */
trait DeclaresPermissions
{
    /** @return list<Route> */
    abstract protected function permissionRoutes(): array;

    /** Merge into this resource key instead of the one derived from the uri. */
    public function permissionKey(string $key): static
    {
        RouteMeta::set($this->permissionRoutes(), [CatalogBuilder::KEY => $key]);

        return $this;
    }

    /** The resource's label in the permission matrix. */
    public function label(string $label): static
    {
        RouteMeta::set($this->permissionRoutes(), [CatalogBuilder::LABEL => $label]);

        return $this;
    }

    /**
     * Custom abilities, `['refund' => '退款']`, listed after the built-in ones.
     *
     * @param  array<string, string>  $abilityToLabel
     */
    public function permissions(array $abilityToLabel): static
    {
        RouteMeta::set($this->permissionRoutes(), [CatalogBuilder::CUSTOM => RouteMeta::custom($abilityToLabel)]);

        return $this;
    }

    /** Whether the menu lists this page. Stored only; the menu reads it in a later batch. */
    public function menu(bool $listed = true): static
    {
        RouteMeta::set($this->permissionRoutes(), [CatalogBuilder::MENU => $listed]);

        return $this;
    }

    /** Marks the routes as the package's own, which may use the reserved `brume.` keys. Internal. */
    public function package(): static
    {
        RouteMeta::set($this->permissionRoutes(), [CatalogBuilder::PACKAGE => true]);

        return $this;
    }
}
