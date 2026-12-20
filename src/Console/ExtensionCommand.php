<?php

namespace Brume\Console;

use Brume\Extensions\Registry;
use Illuminate\Console\Command;
use LogicException;

class ExtensionCommand extends Command
{
    protected $signature = 'brume:extension {action : install, update, enable, disable, menu, rollback or uninstall} {key}';

    protected $description = 'Manage a configured Brume extension';

    public function handle(Registry $registry): int
    {
        try {
            $registry->change($this->argument('key'), $this->argument('action'));
        } catch (LogicException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Extension state updated.');

        return self::SUCCESS;
    }
}
