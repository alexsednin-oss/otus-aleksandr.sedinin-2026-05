<?php

declare(strict_types=1);

namespace Alex\Autoservice\Migrations;

use Alex\Autoservice\Migration\AbstractMigration;
use Bitrix\Catalog\Access\Permission\PermissionDictionary;
use Bitrix\Catalog\Access\Role\RoleRelationTable;
use Bitrix\Catalog\Access\Role\RoleTable;
use Bitrix\Catalog\Access\Service\RolePermissionService;
use Bitrix\Catalog\Access\ShopGroupAssistant;
use Bitrix\Main\Config\Option;
use Bitrix\Main\GroupTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

/**
 * Просмотр товарного каталога для всех сотрудников: без него не подать заявку на закупку.
 */
class Migration20261202100000CatalogAccess extends AbstractMigration
{
    private const MODULE_ID = 'alex.autoservice';

    /** Карта ролей, созданная миграцией оргструктуры */
    private const OPTION_USERS = 'structure_users';

    /** ID роли каталога */
    private const OPTION_ROLE = 'catalog_role_id';

    /** Пары, добавленные в группы магазина: [[ID пользователя, ID группы], …] */
    private const OPTION_SHOP_GROUPS = 'catalog_shop_groups_added';

    /**
     * @return string
     */
    public function getDescription(): string
    {
        return (string) Loc::getMessage('ALEX_AUTOSERVICE_MIGRATION_CATALOG_ACCESS_DESCRIPTION');
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function up(): void
    {
        $this->requireModules('catalog', 'crm');

        $groupCodes = self::getEmployeesCodes();

        if (!$groupCodes) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_NO_GROUP'));
        }

        $rights = [];

        foreach (self::getPermissions() as $permissionId) {
            $rights[] = [
                'id'    => $permissionId,
                'value' => PermissionDictionary::getDefaultPermissionValue($permissionId),
            ];
        }

        // Роль ищется по названию: повторное применение её не дублирует
        $saved = (new RolePermissionService())->saveRolePermissions([[
            'id'           => (int) Option::get(self::MODULE_ID, self::OPTION_ROLE, 0),
            'title'        => Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_ROLE'),
            'accessRights' => $rights,
            'accessCodes'  => array_fill_keys($groupCodes, 'groups'),
        ]]);

        $roleId = (int) ($saved[0]['id'] ?? 0);

        if ($roleId <= 0) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_ROLE_ERROR'));
        }

        Option::set(self::MODULE_ID, self::OPTION_ROLE, (string) $roleId);

        self::ensureRelations($roleId, $groupCodes);

        $this->note(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_ROLE_SAVED', [
            '#ID#'    => $roleId,
            '#CODES#' => implode(', ', $groupCodes),
        ]));

        // Права на товары ядро выдаёт через группы магазина фоновым шагом.
        // Не ждём его: включаем сотрудников сразу тем же методом ядра
        $added = $this->readOption(self::OPTION_SHOP_GROUPS);

        foreach ($this->readOption(self::OPTION_USERS) as $ids) {
            foreach ((array) $ids as $userId) {
                $userId = (int) $userId;
                $before = self::getGroups($userId);

                ShopGroupAssistant::addShopAccess($userId);

                foreach (array_diff(self::getGroups($userId), $before) as $groupId) {
                    $added[] = [$userId, (int) $groupId];
                }

                self::refreshAccessCodes($userId);
            }
        }

        Option::set(self::MODULE_ID, self::OPTION_SHOP_GROUPS, Json::encode($added));

        $this->note(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_SHOP_GROUPS', ['#COUNT#' => count($added)]));
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function down(): void
    {
        $this->requireModules('catalog');

        $roleId = (int) Option::get(self::MODULE_ID, self::OPTION_ROLE, 0);

        if ($roleId > 0 && RoleTable::getById($roleId)->fetch()) {
            (new RolePermissionService())->deleteRole($roleId);

            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_ROLE_DELETED', ['#ID#' => $roleId]));
        }

        $user = new \CUser();

        foreach ($this->readOption(self::OPTION_SHOP_GROUPS) as [$userId, $groupId]) {
            $userId = (int) $userId;
            $groups = self::getGroups($userId);

            if (!in_array((int) $groupId, $groups, true)) {
                continue;
            }

            if (!$user->Update($userId, ['GROUP_ID' => array_values(array_diff($groups, [(int) $groupId]))])) {
                $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_CATALOG_ACCESS_GROUP_ERROR', [
                    '#USER#'  => $userId,
                    '#ERROR#' => strip_tags((string) $user->LAST_ERROR),
                ]));
            }

            self::refreshAccessCodes($userId);
        }

        Option::delete(self::MODULE_ID, ['name' => self::OPTION_ROLE]);
        Option::delete(self::MODULE_ID, ['name' => self::OPTION_SHOP_GROUPS]);
    }

    /**
     * @return int[]
     */
    private static function getPermissions(): array
    {
        return [
            PermissionDictionary::CATALOG_PRODUCT_VIEW,
            PermissionDictionary::CATALOG_PRODUCT_READ,
        ];
    }

    /**
     * @param int      $roleId
     * @param string[] $codes
     *
     * @return void
     */
    private static function ensureRelations(int $roleId, array $codes): void
    {
        $existing = array_column(RoleRelationTable::getList([
            'select' => ['RELATION'],
            'filter' => ['=ROLE_ID' => $roleId],
        ])->fetchAll(), 'RELATION');

        foreach (array_diff($codes, $existing) as $code) {
            RoleRelationTable::add(['ROLE_ID' => $roleId, 'RELATION' => $code]);
        }
    }

    /**
     * @return string[]
     */
    private static function getEmployeesCodes(): array
    {
        $rows = GroupTable::getList([
            'select' => ['ID'],
            'filter' => [
                'LOGIC' => 'OR',
                ['=STRING_ID' => 'employees'],
                ['%=STRING_ID' => 'EMPLOYEES_%'],
            ],
        ])->fetchAll();

        return array_map(static fn(array $row): string => 'G' . (int) $row['ID'], $rows);
    }

    /**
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
