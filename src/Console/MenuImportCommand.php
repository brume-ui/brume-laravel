<?php

namespace Brume\Console;

use Brume\Menu\MenuImporter;
use Brume\Models\MenuItem;
use Illuminate\Console\Command;

class MenuImportCommand extends Command
{
    protected $signature = 'brume:menu-import {--force : Replace the stored menu even when it already has rows}';

    protected $description = 'Import the menu from config(brume.menu) into the brume_menu table';

    public function handle(MenuImporter $importer): int
    {
        if (! $this->option('force') && MenuItem::query()->exists()) {
            $this->components->error(__('brume::menu.import_refused'));

            return self::FAILURE;
        }

        $warnings = $importer->import();
        foreach ($warnings as $warning) {
            $this->components->warn($warning);
        }
        $this->components->info(__('brume::menu.imported', ['count' => MenuItem::query()->count()]));

        return self::SUCCESS;
    }
}
