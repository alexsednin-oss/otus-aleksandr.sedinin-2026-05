<?php

declare(strict_types=1);

namespace Alex\Autoservice\Migrations;

use Alex\Autoservice\Migration\AbstractMigration;
use Bitrix\Main\Config\Option;
use Bitrix\Main\GroupTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

/**
 * Сотрудники оргструктуры в группе «Сотрудники» портала.
 */
class Migration20261201100000EmployeesGroup extends AbstractMigration
{
    private const MODULE_ID = 'alex.autoservice';

    /** Карта ролей, созданная миграцией оргструктуры */
    private const OPTION_USERS = 'structure_users';

    /** Добавленные этой миграцией пары для отката: [[ID пользователя, ID группы], …] */
    private const OPTION_ADDED = 'employees_group_added';

    /** Текст последней ошибки CUser::Update() */
    private static string $lastError = '';

    /**
     * @return string
     */
    public function getDescription(): string
    {
        return (string) Loc::getMessage('ALEX_AUTOSERVICE_MIGRATION_EMPLOYEES_GROUP_DESCRIPTION');
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function up(): void
    {
        $groups = self::findEmployeesGroups();

        if (!$groups) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_NOT_FOUND'));
        }

        $users = $this->readOption(self::OPTION_USERS);

        if (!$users) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_NO_STRUCTURE'));
        }

        $added = $this->readOption(self::OPTION_ADDED);

        foreach ($users as $ids) {
            foreach ((array) $ids as $userId) {
                $userId = (int) $userId;

                foreach ($groups as $groupId) {
                    if (self::isMember($userId, $groupId)) {
                        continue;
                    }

                    if (!self::setGroups($userId, array_merge(self::getGroups($userId), [$groupId]))) {
                        $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_ADD_ERROR', [
                            '#USER#'  => $userId,
                            '#GROUP#' => $groupId,
                            '#ERROR#' => self::$lastError,
                        ]));
                    }

                    $added[] = [$userId, $groupId];

                    Option::set(self::MODULE_ID, self::OPTION_ADDED, Json::encode($added));

                    $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_ADDED', [
                        '#USER#'  => $userId,
                        '#GROUP#' => $groupId,
                    ]));
                }

                self::refreshAccessCodes($userId);
            }
        }

        if (!$added) {
            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_NOTHING'));
        }
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function down(): void
    {
        foreach ($this->readOption(self::OPTION_ADDED) as [$userId, $groupId]) {
            $userId  = (int) $userId;
            $groupId = (int) $groupId;

            if (!self::isMember($userId, $groupId)) {
                continue;
            }

            if (!self::setGroups($userId, array_diff(self::getGroups($userId), [$groupId]))) {
                $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_REMOVE_ERROR', [
                    '#USER#'  => $userId,
                    '#GROUP#' => $groupId,
                    '#ERROR#' => self::$lastError,
                ]));
            }

            self::refreshAccessCodes($userId);

            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_GROUP_REMOVED', [
                '#USER#'  => $userId,
                '#GROUP#' => $groupId,
            ]));
        }

        Option::delete(self::MODULE_ID, ['name' => self::OPTION_ADDED]);
    }

    /**
     * @return int[]
     */
    public static function findEmployeesGroups(): array
    {
        $rows = GroupTable::getList([
            'select' => ['ID'],
            'filter' => [
                'LOGIC' => 'OR',
                ['=STRING_ID' => 'employees'],
                ['%=STRING_ID' => 'EMPLOYEES_%'],
            ],
        ])->fetchAll();

        return array_map(static fn(array $row): int => (int) $row['ID'], $rows);
    }

    /**
     * @param int $userId
     * @param int $groupId
     *
     * @return bool
     */
    private static function isMember(int $userId, int $groupId): bool
    {
        return (bool) UserGroupTable::getList([
            'select' => ['USER_ID'],
            'filter' => ['=USER_ID' => $userId, '=GROUP_ID' => $groupId],
            'limit'  => 1,
        ])->fetch();
    }

    /**
     * Группы из таблицы связей, без неявной группы 2 и мимо кэша CUser::GetUserGroup().
     *
     * @param int $userId
     *
     * @return int[]
     */
    private static function getGroups(int $userId): array
    {
        $rows = UserGroupTable::getList([
            'select' => ['GROUP_ID'],
            'filter' => ['=USER_ID' => $userId],
        ])->fetchAll();

        return array_values(array_diff(array_map(static fn(array $row): int => (int) $row['GROUP_ID'], $rows), [2]));
    }

    /**
     * @param int   $userId
     * @param int[] $groups
     *
     * @return bool
     */
    private static function setGroups(int $userId, array $groups): bool
    {
        $user = new \CUser();

        if ($user->Update($userId, ['GROUP_ID' => array_values(array_unique($groups))])) {
            return true;
        }

        self::$lastError = strip_tags((string) $user->LAST_ERROR);

        return false;
    }

    /**
     * Пересчёт кодов доступа (b_user_access) после смены групп.
     *
     * Портал проверяет права по этим кодам; ни запись в UserGroupTable,
     * ни CUser::Update() на этой сборке их сразу не пересчитывают.
     *
     * @param int $userId
     *
     * @return void
     */
    private static function refreshAccessCodes(int $userId): void
    {
        if (class_exists('CGroupAuthProvider')) {
            \CAccess::RecalculateForUser($userId, \CGroupAuthProvider::ID);
        }

        \CAccess::ClearCache($userId);

        (new \CAccess())->UpdateCodes(['USER_ID' => $userId]);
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
