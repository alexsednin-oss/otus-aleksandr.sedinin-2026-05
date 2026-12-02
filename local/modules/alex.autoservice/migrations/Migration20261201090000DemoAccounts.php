<?php

declare(strict_types=1);

namespace Alex\Autoservice\Migrations;

use Alex\Autoservice\Migration\AbstractMigration;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

/**
 * Демо-учётки: роль в фамилии сотрудника и общий пароль из опции demo_password.
 */
class Migration20261201090000DemoAccounts extends AbstractMigration
{
    private const MODULE_ID = 'alex.autoservice';

    /** Карта ролей, созданная миграцией оргструктуры */
    private const OPTION_USERS = 'structure_users';

    /** Общий пароль демо-учёток, задаётся перед применением */
    private const OPTION_PASSWORD = 'demo_password';

    /** Исходные фамилии для отката: ID пользователя => фамилия */
    private const OPTION_ORIGINALS = 'demo_last_names';

    /**
     * @return string
     */
    public function getDescription(): string
    {
        return (string) Loc::getMessage('ALEX_AUTOSERVICE_MIGRATION_DEMO_ACCOUNTS_DESCRIPTION');
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function up(): void
    {
        $password = (string) Option::get(self::MODULE_ID, self::OPTION_PASSWORD, '');

        // Без пароля только переименовываем: миграцию переприменяют тесты,
        // а опция после первого применения уже удалена
        if ($password === '') {
            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_NO_PASSWORD'));
        }

        $users = $this->readOption(self::OPTION_USERS);

        if (!$users) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_NO_STRUCTURE'));
        }

        $originals = $this->readOption(self::OPTION_ORIGINALS);
        $user      = new \CUser();

        foreach ($users as $role => $ids) {
            $label = Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_ROLE_' . $role);

            if ($label === null) {
                $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_ROLE_UNKNOWN', ['#ROLE#' => $role]));

                continue;
            }

            foreach ((array) $ids as $id) {
                $id  = (int) $id;
                $row = UserTable::query()
                    ->setSelect(['ID', 'LOGIN', 'NAME', 'LAST_NAME'])
                    ->where('ID', $id)
                    ->setLimit(1)
                    ->fetch();

                if (!$row) {
                    $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_USER_MISSING', ['#ID#' => $id]));

                    continue;
                }

                $original = (string) ($originals[$id] ?? $row['LAST_NAME']);
                $lastName = $original . ' (' . $label . ')';

                $fields = ['LAST_NAME' => $lastName];

                if ($password !== '') {
                    $fields['PASSWORD']         = $password;
                    $fields['CONFIRM_PASSWORD'] = $password;
                }

                if (!$user->Update($id, $fields)) {
                    $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_UPDATE_ERROR', [
                        '#LOGIN#' => $row['LOGIN'],
                        '#ERROR#' => strip_tags((string) $user->LAST_ERROR),
                    ]));
                }

                $originals[$id] = $original;

                // Карту сохраняем после каждого сотрудника: если портал откажет
                // на середине, откат вернёт фамилии уже переименованным
                Option::set(self::MODULE_ID, self::OPTION_ORIGINALS, Json::encode($originals));

                $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_USER_UPDATED', [
                    '#LOGIN#' => $row['LOGIN'],
                    '#NAME#'  => trim($row['NAME'] . ' ' . $lastName),
                ]));
            }
        }

        Option::delete(self::MODULE_ID, ['name' => self::OPTION_PASSWORD]);

        $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_PASSWORD_REMOVED'));
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function down(): void
    {
        $originals = $this->readOption(self::OPTION_ORIGINALS);
        $user      = new \CUser();

        foreach ($originals as $id => $lastName) {
            $fields = ['LAST_NAME' => (string) $lastName];

            if (!$user->Update((int) $id, $fields)) {
                $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_RESTORE_ERROR', [
                    '#ID#'    => $id,
                    '#ERROR#' => strip_tags((string) $user->LAST_ERROR),
                ]));
            }

            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_USER_RESTORED', [
                '#ID#'   => $id,
                '#NAME#' => $lastName,
            ]));
        }

        Option::delete(self::MODULE_ID, ['name' => self::OPTION_ORIGINALS]);

        $this->note(Loc::getMessage('ALEX_AUTOSERVICE_DEMO_ACCOUNTS_PASSWORDS_KEPT'));
    }

    /**
     * @param string $option
     *
     * @return array
     */
    private function readOption(string $option): array
    {
        $raw = (string) Option::get(self::MODULE_ID, $option, '');

        if ($raw === '') {
            return [];
        }

        try {
            return (array) Json::decode($raw);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
