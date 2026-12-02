<?php

declare(strict_types=1);

namespace Alex\Autoservice\Migrations;

use Alex\Autoservice\Migration\AbstractMigration;
use Bitrix\Crm\Security\Role\Model\RolePermissionTable;
use Bitrix\Crm\Security\Role\Model\RoleRelationTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\GroupTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

/**
 * Снятие с группы «Сотрудники» ролей CRM, открывающих всех клиентов и все сделки.
 */
class Migration20261202090000EmployeesCrmAdmin extends AbstractMigration
{
    private const MODULE_ID = 'alex.autoservice';

    /** Снятые связи для отката: ID роли => коды доступа */
    private const OPTION_REMOVED = 'employees_crm_roles_removed';

    /** Роли проекта: их не трогаем, даже если связи совпадут */
    private const OPTION_PROJECT_ROLES = 'crm_roles';

    /** Сущности, чтение всех записей которых ломает матрицу прав ТЗ */
    private const WIDE_ENTITIES = ['CONTACT', 'DEAL'];

    /**
     * @return string
     */
    public function getDescription(): string
    {
        return (string) Loc::getMessage('ALEX_AUTOSERVICE_MIGRATION_EMPLOYEES_CRM_ADMIN_DESCRIPTION');
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function up(): void
    {
        $this->requireModules('crm');

        $codes = self::getEmployeesCodes();

        if (!$codes) {
            $this->fail(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_CRM_ADMIN_NO_GROUP'));
        }

        $removed = $this->readOption(self::OPTION_REMOVED);

        foreach (self::findWideRoles($codes, $this->getProjectRoleIds()) as $roleId) {
            $relations = self::getRelations($roleId);
            $dropped   = array_values(array_intersect($relations, $codes));

            RoleRelationTable::updateForRole($roleId, array_values(array_diff($relations, $codes)));

            $removed[$roleId] = array_values(array_unique(array_merge($removed[$roleId] ?? [], $dropped)));

            Option::set(self::MODULE_ID, self::OPTION_REMOVED, Json::encode($removed));

            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_CRM_ADMIN_REMOVED', [
                '#ROLE#'  => $roleId,
                '#CODES#' => implode(', ', $dropped),
            ]));
        }

        if (!$removed) {
            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_CRM_ADMIN_NOTHING'));
        }

        self::clearCrmCache();
    }

    /**
     * @return void
     */
    public function down(): void
    {
        $this->requireModules('crm');

        foreach ($this->readOption(self::OPTION_REMOVED) as $roleId => $codes) {
            $roleId    = (int) $roleId;
            $relations = array_values(array_unique(array_merge(self::getRelations($roleId), (array) $codes)));

            RoleRelationTable::updateForRole($roleId, $relations);

            $this->note(Loc::getMessage('ALEX_AUTOSERVICE_EMPLOYEES_CRM_ADMIN_RESTORED', [
                '#ROLE#'  => $roleId,
                '#CODES#' => implode(', ', (array) $codes),
            ]));
        }

        Option::delete(self::MODULE_ID, ['name' => self::OPTION_REMOVED]);

        self::clearCrmCache();
    }

    /**
     * Коды доступа групп сотрудников портала: G12 и т. п.
     *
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
     * Роли, назначенные сотрудникам и дающие чтение всех контактов и сделок.
     *
     * @param string[] $codes
     * @param int[]    $exclude
     *
     * @return int[]
     */
    private static function findWideRoles(array $codes, array $exclude): array
    {
        $roleIds = array_unique(array_map('intval', array_column(RoleRelationTable::getList([
            'select' => ['ROLE_ID'],
            'filter' => ['@RELATION' => $codes],
        ])->fetchAll(), 'ROLE_ID')));

        $roleIds = array_values(array_diff($roleIds, $exclude));

        if (!$roleIds) {
            return [];
        }

        $wide = [];

        foreach (RolePermissionTable::getList([
            'select' => ['ROLE_ID', 'ENTITY'],
            'filter' => [
                '@ROLE_ID'   => $roleIds,
                '@ENTITY'    => self::WIDE_ENTITIES,
                '=PERM_TYPE' => 'READ',
                '=FIELD'     => '-',
                '=ATTR'      => \CCrmPerms::PERM_ALL,
            ],
        ])->fetchAll() as $row) {
            $wide[(int) $row['ROLE_ID']][$row['ENTITY']] = true;
        }

        // Широкой считаем роль, которая открывает и контакты, и сделки целиком
        return array_keys(array_filter(
            $wide,
            static fn(array $entities): bool => count($entities) === count(self::WIDE_ENTITIES)
        ));
    }

    /**
     * @param int $roleId
     *
     * @return string[]
     */
    private static function getRelations(int $roleId): array
    {
        return array_column(RoleRelationTable::getList([
            'select' => ['RELATION'],
            'filter' => ['=ROLE_ID' => $roleId],
        ])->fetchAll(), 'RELATION');
    }

    /**
     * @return int[]
     */
    private function getProjectRoleIds(): array
    {
        return array_map('intval', array_values($this->readOption(self::OPTION_PROJECT_ROLES)));
    }

    /**
     * @return void
     */
    private static function clearCrmCache(): void
    {
        (new \CPHPCache())->CleanDir('/crm/list_crm_roles/');

        \CCrmRole::ClearCache();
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
