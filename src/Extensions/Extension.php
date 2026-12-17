<?php

namespace Brume\Extensions;

/** Trusted application code. Register routes here, and keep data changes in up/down. */
abstract class Extension
{
    abstract public function version(): int;

    abstract public function routes(): void;

    /** Apply exactly one revision, starting at 1. */
    abstract public function up(int $revision): void;

    /** Undo exactly one revision. */
    abstract public function down(int $revision): void;

    /** @return array<string, string> permission key to menu title */
    public function menu(): array
    {
        return [];
    }
}
