<?php

declare(strict_types=1);

namespace Alex\Autoservice\Migrations;

use Alex\Autoservice\Migration\AbstractMigration;
use Alex\Autoservice\Service\DemoData;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Демо-данные: запчасти с остатками, клиенты, автомобили и наряды.
 * Применяется последней: нужны воронка, каталог, сотрудники и роли.
 */
class Migration20261203090000DemoData extends AbstractMigration
{
    /**
     * @return string
     */
    public function getDescription(): string
    {
        return (string) Loc::getMessage('ALEX_AUTOSERVICE_MIGRATION_DEMO_DATA_DESCRIPTION');
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function up(): void
    {
        $this->requireModules('crm', 'iblock', 'catalog');

        foreach (DemoData::seed() as $line) {
            $this->note($line);
        }
    }

    /**
     * @throws \RuntimeException
     *
     * @return void
     */
    public function down(): void
    {
        $this->requireModules('crm', 'iblock', 'catalog');

        foreach (DemoData::clear() as $line) {
            $this->note($line);
        }
    }
}
