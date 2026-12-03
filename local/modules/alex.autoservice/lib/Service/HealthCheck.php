<?php

declare(strict_types=1);

namespace Alex\Autoservice\Service;

use Alex\Autoservice\Agent\PartsAgent;
use Alex\Autoservice\Agent\PurchaseAgent;
use Alex\Autoservice\Model\CarTable;
use Bitrix\Crm\Model\Dynamic\TypeTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class HealthCheck
{
    private const MODULE_ID = 'alex.autoservice';

    private const SERVICE_STAGES  = ['NEW', 'DIAGNOSTICS', 'WAITING_PARTS', 'REPAIR', 'CHECK', 'WON', 'LOSE'];
    private const PURCHASE_STAGES = ['NEW', 'APPROVAL', 'SUCCESS', 'FAIL'];
    private const PURCHASE_FIELDS = [
        'UF_PURCHASE_INITIATOR', 'UF_PURCHASE_REASON', 'UF_PURCHASE_AUTO', 'UF_PURCHASE_PRODUCT',
        'UF_PURCHASE_APPROVER', 'UF_PURCHASE_APPROVAL_AT', 'UF_PURCHASE_ESCALATED', 'UF_PURCHASE_PROCESSED',
    ];

    /**
     * @return array<int, array{title: string, ok: bool, detail: string}>
     */
    public static function run(): array
    {
        if (!Loader::includeModule('crm')) {
            return [self::row('HC_CRM', false)];
        }

        $carTable = CarTable::getTableName();

        return array_merge(
            [self::row('HC_CAR_TABLE', Application::getConnection()->isTableExists($carTable), $carTable)],
            self::checkFunnel(),
            self::checkPurchase(),
            self::checkAgents(),
            self::checkParts()
        );
    }

    /**
     * @param array $rows
     *
     * @return bool
     */
    public static function isHealthy(array $rows): bool
    {
        foreach ($rows as $row) {
            if (!$row['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array
     */
    private static function checkFunnel(): array
    {
        $categoryId = (int) Option::get(self::MODULE_ID, 'service_category_id', 0);
        $rows       = [self::row('HC_FUNNEL', $categoryId > 0, 'ID = ' . $categoryId)];

        if (!$categoryId) {
            return $rows;
        }

        $factory = Container::getInstance()->getFactory(\CCrmOwnerType::Deal);
        $factory->purgeStagesCache();

        $stages = $factory->getStages($categoryId)->getStatusIdList();

        foreach (self::SERVICE_STAGES as $code) {
            $statusId = 'C' . $categoryId . ':' . $code;
            $rows[]   = self::row('HC_STAGE', in_array($statusId, $stages, true), $statusId);
        }

        $rows[] = self::row(
            'HC_FIELD',
            UserField::getId('CRM_DEAL', CarCrudService::DEAL_CAR_FIELD) > 0,
            CarCrudService::DEAL_CAR_FIELD
        );

        return $rows;
    }

    /**
     * @return array
     */
    private static function checkPurchase(): array
    {
        $entityTypeId = Purchase::getEntityTypeId();

        $type = $entityTypeId
            ? TypeTable::query()
                ->setSelect(['ID', 'TABLE_NAME', 'IS_INITIALIZED'])
                ->where('ENTITY_TYPE_ID', $entityTypeId)
                ->setLimit(1)
                ->fetch()
            : null;

        $rows = [self::row('HC_PURCHASE_TYPE', (bool) $type, 'ENTITY_TYPE_ID = ' . $entityTypeId)];

        if (!$type) {
            return $rows;
        }

        $rows[] = self::row('HC_PURCHASE_INIT', in_array($type['IS_INITIALIZED'], [true, 'Y'], true));

        $connection = Application::getConnection();

        foreach (['', '_index', '_fields_context'] as $suffix) {
            $table  = $type['TABLE_NAME'] . $suffix;
            $rows[] = self::row('HC_TABLE', $connection->isTableExists($table), $table);
        }

        $factory = Purchase::getFactory();
        $factory->purgeStagesCache();

        $stages = $factory->getStages(Purchase::getCategoryId())->getStatusIdList();

        foreach (self::PURCHASE_STAGES as $code) {
            $statusId = Purchase::stageId($code);
            $rows[]   = self::row('HC_STAGE', in_array($statusId, $stages, true), $statusId);
        }

        $ufEntity = SmartProcess::getUserFieldEntityId($entityTypeId);

        foreach (self::PURCHASE_FIELDS as $field) {
            $rows[] = self::row('HC_FIELD', UserField::getId($ufEntity, $field) > 0, $field);
        }

        return $rows;
    }

    /**
     * @return array
     */
    private static function checkAgents(): array
    {
        $rows = [];

        foreach ([PartsAgent::NAME, PurchaseAgent::NAME] as $name) {
            $found  = \CAgent::GetList([], ['NAME' => $name, 'MODULE_ID' => self::MODULE_ID])->Fetch();
            $rows[] = self::row('HC_AGENT', $found !== false, $name);
        }

        return $rows;
    }

    /**
     * @return array
     */
    private static function checkParts(): array
    {
        $sectionId = PartsCatalog::getSectionId();

        if (!$sectionId) {
            return [self::row('HC_PARTS_SECTION', false)];
        }

        // Пустой раздел — не ошибка: номенклатуру заводит сервисный центр
        return [self::row('HC_PARTS_SECTION', true, Loc::getMessage('ALEX_AUTOSERVICE_HC_PARTS_COUNT', [
            '#ID#'    => $sectionId,
            '#COUNT#' => count(PartsCatalog::getParts()),
        ]))];
    }

    /**
     * @param string $code
     * @param bool $ok
     * @param string $detail
     *
     * @return array{title: string, ok: bool, detail: string}
     */
    private static function row(string $code, bool $ok, string $detail = ''): array
    {
        return [
            'title'  => (string) Loc::getMessage('ALEX_AUTOSERVICE_' . $code),
            'ok'     => $ok,
            'detail' => $detail,
        ];
    }
}
