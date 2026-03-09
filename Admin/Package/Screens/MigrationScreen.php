<?php

namespace Flute\Modules\GamecmsMigration\Admin\Package\Screens;

use Carbon\Carbon;
use Cycle\Database\Config\DatabaseConfig as CycleDatabaseConfig;
use Cycle\Database\Config\MySQL\TcpConnectionConfig;
use Cycle\Database\Config\MySQLDriverConfig;
use Cycle\Database\DatabaseInterface;
use Cycle\Database\DatabaseManager as CycleDatabaseManager;
use Flute\Admin\Platform\Actions\Button;
use Flute\Admin\Platform\Fields\Input;
use Flute\Admin\Platform\Fields\Select;
use Flute\Admin\Platform\Layouts\LayoutFactory;
use Flute\Admin\Platform\Screen;
use Flute\Admin\Platform\Support\Color;
use Flute\Core\Database\Entities\SocialNetwork;
use Flute\Core\Database\Entities\User;
use Flute\Core\Database\Entities\UserSocialNetwork;
use Illuminate\Support\Str;

class MigrationScreen extends Screen
{
    public ?string $name = 'Миграция из GameCMS';
    public ?string $description = 'Импорт пользователей из базы GameCMS. Только добавление; дубликаты пропускаются.';
    public ?string $permission = 'admin.boss';

    public array $enabledSocials = [];

    public function mount(): void
    {
        breadcrumb()
            ->add(__('def.admin_panel'), url('/admin'))
            ->add('GameCMS Migration');

        $this->enabledSocials = SocialNetwork::query()
            ->where(['enabled' => true])
            ->andWhere(fn($query) => $query->where('key', 'Steam')->orWhere('key', 'Discord'))
            ->fetchAll();
    }

    public function commandBar(): array
    {
        return [
            Button::make(__('Проверить соединение'))
                ->type(Color::OUTLINE_PRIMARY)
                ->icon('ph.bold.plug-bold')
                ->method('testConnection')
                ->setVisible(!empty($this->enabledSocials)),
            Button::make(__('Запустить миграцию'))
                ->type(Color::PRIMARY)
                ->icon('ph.bold.database-bold')
                ->confirm(__('Запустить миграцию? Существующие пользователи не будут перезаписаны.'))
                ->method('runMigration')
                ->setVisible(!empty($this->enabledSocials)),
        ];
    }

    public function layout(): array
    {
        if (empty($this->enabledSocials)) {
            return [
                LayoutFactory::view('admin-gamecms-migration::disabled'),
            ];
        }

        $socialOptions = [];
        foreach ($this->enabledSocials as $sn) {
            $socialOptions[$sn->id] = $sn->key;
        }

        return [
            LayoutFactory::block([
                LayoutFactory::columns([
                    LayoutFactory::blank([
                        LayoutFactory::field(
                            Input::make('db_host')
                                ->placeholder('Хост БД (напр. 127.0.0.1)')
                                ->value('localhost')
                        )->label('Хост')->required(),

                        LayoutFactory::field(
                            Input::make('db_port')
                                ->type('number')
                                ->placeholder('3306')
                                ->value('3306')
                        )->label('Порт')->required(),

                        LayoutFactory::field(
                            Input::make('db_name')
                                ->placeholder('gamecms_db')
                        )->label('База данных')->required(),

                        LayoutFactory::field(
                            Input::make('db_user')
                                ->placeholder('user')
                        )->label('Пользователь')->required(),

                        LayoutFactory::field(
                            Input::make('db_pass')
                                ->type('password')
                                ->placeholder('password')
                        )->label('Пароль'),
                    ]),

                    LayoutFactory::blank([
                        LayoutFactory::field(
                            Select::make('social_id')
                                ->options($socialOptions)
                                ->value(request()->input('social_id', 0))
                                ->placeholder('Выберите соцсеть для привязки')
                                ->single()
                        )->label('Соцсеть для привязки')->required(),

                        LayoutFactory::field(
                            Input::make('table_name')
                                ->placeholder('users')
                                ->value('users')
                        )->label('Таблица-источник')->required(),

                        LayoutFactory::field(
                            Input::make('limit')
                                ->type('number')
                                ->placeholder('Размер пакета')
                                ->value('500')
                        )->label('Размер пакета'),
                    ]),
                ]),
            ])->title('Настройки'),
        ];
    }

    public function testConnection(): void
    {
        $validate = $this->validate([
            'db_host' => 'required|string|max-str-len:255',
            'db_port' => 'required|integer|min:1|max:65535',
            'db_name' => 'required|string|max-str-len:255',
            'db_user' => 'required|string|max-str-len:255',
            'db_pass' => 'nullable|string|max-str-len:255',
            'table_name' => 'required|string|max-str-len:255',
            'social_id' => 'required|integer|min:1',
        ], request()->input());

        if (!$validate) {
            return;
        }

        try {
            [$db, $table] = $this->makeExternalDb();
            $db->query('SELECT 1')->fetchAll();
            $this->flashMessage('Соединение успешно.', 'success');
        } catch (\Throwable $e) {
            $this->flashMessage('Соединение не удалось: ' . $e->getMessage(), 'error');
        }
    }

    public function runMigration(): void
    {
        $input = request()->input();

        $socialId = (int) ($input['social_id'] ?? 0);
        $social = $socialId ? SocialNetwork::findByPK($socialId) : null;
        if (!$social) {
            $this->flashMessage('Выберите соцсеть для привязки.', 'error');

            return;
        }

        $validate = $this->validate([
            'db_host' => 'required|string|max-str-len:255',
            'db_port' => 'required|integer|min:1|max:65535',
            'db_name' => 'required|string|max-str-len:255',
            'db_user' => 'required|string|max-str-len:255',
            'db_pass' => 'nullable|string|max-str-len:255',
            'table_name' => 'required|string|max-str-len:255',
            'social_id' => 'required|integer|min:1',
        ], request()->input());

        if (!$validate) {
            return;
        }

        try {
            [$db, $table] = $this->makeExternalDb();
        } catch (\Throwable $e) {
            $this->flashMessage('Соединение не удалось: ' . $e->getMessage(), 'error');

            return;
        }

        $limit = max(1, (int) ($input['limit'] ?? 500));

        $inserted = 0;
        $skipped = 0;
        $preventRoleAdding = false;

        try {
            $rows = $db->select('*')->from($table)->fetchAll();

            foreach ($rows as $row) {
                $email = $row['email'] ?? null;
                $login = $row['login'] ?? null;
                $name = ($row['nick'] ?? $row['name'] ?? ($login ?: ''));
                $steamIdRaw = $row['steam_api'] ?? ($row['steam_id'] ?? null);
                $balance = (float) ($row['shilings'] ?? 0);
                $created = $row['regdate'] ?? null;
                $lastActivity = $row['last_activity'] ?? null;
                $route = isset($row['route']) && $row['route'] !== '' ? trim($row['route']) : null;

                if ($route !== null && preg_match('/^\d+$/', $route) === 1) {
                    $route = null;
                }

                if (!$name) {
                    $name = $email ?: 'User ' . Str::random(6);
                }

                $existing = null;
                if ($email) {
                    $existing = User::query()->where(['email' => $email])->fetchOne();
                }
                $isSteam = $this->isSteamNetwork($social->key ?? '');
                $steam64 = $isSteam ? $this->toSteam64($steamIdRaw ? (string) $steamIdRaw : null) : null;
                if (!$existing && $isSteam && $steam64) {
                    $existingSocial = UserSocialNetwork::query()
                        ->where(['value' => $steam64])
                        ->load('user')
                        ->fetchOne();

                    if ($existingSocial) {
                        $skipped++;

                        continue;
                    }
                }

                $existingByUri = false;

                if (!$existing && $route) {
                    $existingByUri = User::query()->where(['uri' => $route])->fetchOne();
                }

                if ($existing) {
                    $skipped++;

                    continue;
                }

                $user = new User();
                $user->name = mb_substr($name, 0, 255);
                $user->email = $email ?: null;
                $user->login = null;

                if (!$existingByUri) {
                    $user->uri = $route ?: null;
                }

                $user->avatar = config('profile.default_avatar');
                $user->banner = config('profile.default_banner');
                $user->verified = true;
                $user->balance = round($balance, 2);

                if ($created) {
                    $createdDt = $this->parseDate($created);
                    if ($createdDt) {
                        $user->createdAt = $createdDt;
                    }
                }

                $user->last_logged = null;
                if ($lastActivity) {
                    $lastDt = $this->parseDate($lastActivity);
                    if ($lastDt) {
                        $user->last_logged = $lastDt;
                    }
                }

                $defaultRoleId = config('auth.default_role');
                if (!$preventRoleAdding) {
                    $role = null;

                    if ($defaultRoleId) {
                        $role = \Flute\Core\Database\Entities\Role::findByPK($defaultRoleId);
                    }

                    if ($role) {
                        $user->addRole($role);
                    } else {
                        $preventRoleAdding = true;
                    }
                }

                $entities = [$user];

                if ($isSteam && !empty($steam64)) {
                    $usn = new UserSocialNetwork();
                    $usn->value = $steam64;
                    $usn->url = 'https://steamcommunity.com/profiles/' . $steam64;
                    $usn->name = $user->name;
                    $usn->user = $user;
                    $managedSocial = SocialNetwork::findByPK($socialId);
                    $usn->socialNetwork = $managedSocial ?? $social;
                    $entities[] = $usn;
                }

                try {
                    transaction($entities, 'persistState')->run();
                    $inserted++;
                } catch (\Cycle\Database\Exception\StatementException\ConstrainException $e) {
                    if (is_debug()) {
                        throw $e;
                    }

                    $skipped++;
                } catch (\Throwable $e) {
                    if (is_debug()) {
                        throw $e;
                    }

                    $skipped++;
                }

                if (($inserted + $skipped) % $limit === 0) {
                    orm()->getHeap()->clean();
                    $social = SocialNetwork::findByPK($socialId);
                }
            }

            $this->flashMessage("Миграция завершена. Добавлено: {$inserted}, пропущено: {$skipped}.", 'success');
        } catch (\Throwable $e) {
            $this->flashMessage('Ошибка миграции: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * @return array{0: DatabaseInterface, 1: string}
     */
    private function makeExternalDb(): array
    {
        $input = request()->input();
        $host = trim((string) ($input['db_host'] ?? 'localhost'));
        $port = (int) ($input['db_port'] ?? 3306);
        $name = trim((string) ($input['db_name'] ?? ''));
        $user = trim((string) ($input['db_user'] ?? ''));
        $pass = (string) ($input['db_pass'] ?? '');
        $table = trim((string) ($input['table_name'] ?? 'users'));

        if ($name === '' || $user === '' || $table === '') {
            throw new \InvalidArgumentException('Не все поля заполнены.');
        }

        $conn = new TcpConnectionConfig(
            user: $user,
            password: $pass,
            host: $host,
            port: $port,
            database: $name,
            options: [
                \PDO::ATTR_STRINGIFY_FETCHES => false,
            ],
            charset: 'utf8mb4'
        );

        $driverConfig = new MySQLDriverConfig(
            connection: $conn,
            queryCache: false,
        );

        $config = new CycleDatabaseConfig([
            'default' => 'gamecms',
            'databases' => [
                'gamecms' => [
                    'connection' => 'gamecms',
                    'prefix' => '',
                ],
            ],
            'connections' => [
                'gamecms' => $driverConfig,
            ],
        ]);

        $manager = new CycleDatabaseManager($config);

        return [$manager->database('gamecms'), $table];
    }

    private function isSteamNetwork(string $key): bool
    {
        $lower = strtolower($key);

        return $lower === 'steam' || $lower === 'httpssteam';
    }

    private function toSteam64(?string $source): ?string
    {
        if (!$source) {
            return null;
        }

        try {
            $steam = steam()->steamid($source);

            return $steam->ConvertToUInt64();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if (!$value) {
            return null;
        }

        $value = trim($value);

        // check if date is valid
        if (!Carbon::canBeCreatedFromFormat($value, 'Y-m-d H:i:s')) {
            return null;
        }

        return Carbon::parse($value)->toDateTimeImmutable();
    }
}
