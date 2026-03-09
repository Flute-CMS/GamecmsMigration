<?php

use Flute\Core\Router\Router;
use Flute\Modules\GamecmsMigration\Admin\Package\Screens\MigrationScreen;

Router::screen('/admin/gamecms/migration', MigrationScreen::class);
