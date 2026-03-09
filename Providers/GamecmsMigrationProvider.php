<?php

namespace Flute\Modules\GamecmsMigration\Providers;

use Flute\Core\Support\ModuleServiceProvider;
use Flute\Modules\GamecmsMigration\Admin\Package\GamecmsMigrationPackage;

class GamecmsMigrationProvider extends ModuleServiceProvider
{
    public function boot(\DI\Container $container): void
    {
        $this->bootstrapModule();

        $this->loadPackage(new GamecmsMigrationPackage());
    }

    public function register(\DI\Container $container): void
    {
        $this->loadTranslations();
    }
}
