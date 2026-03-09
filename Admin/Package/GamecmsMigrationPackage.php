<?php

namespace Flute\Modules\GamecmsMigration\Admin\Package;

use Flute\Admin\Support\AbstractAdminPackage;

class GamecmsMigrationPackage extends AbstractAdminPackage
{
    public function initialize(): void
    {
        parent::initialize();

        $this->loadRoutesFromFile('routes.php');
        $this->loadViews('Resources/views', 'admin-gamecms-migration');
    }

    public function getPermissions(): array
    {
        return ['admin', 'admin.boss'];
    }

    public function getMenuItems(): array
    {
        return [
            [
                'title' => __('Миграция из GameCMS'),
                'icon' => 'ph.bold.database-bold',
                'permission' => 'admin.boss',
                'url' => url('/admin/gamecms/migration'),
            ],
        ];
    }

    public function getPriority(): int
    {
        return 115;
    }
}
