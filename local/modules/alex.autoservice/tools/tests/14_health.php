<?php
/**
 * Тест: самопроверка установки
 */

CModule::IncludeModule('crm');
CModule::IncludeModule('alex.autoservice');

echo "=== [1] самопроверка ===\n";

foreach (\Alex\Autoservice\Service\HealthCheck::run() as $row) {
    check($row['title'], $row['ok'], $row['detail']);
}
