<?php
/**
 * Тест: Согласование ручных заявок и эскалация
 *
 * Запускается через tools/tests/run.php или страницу администрирования.
 * Счётчики и вывод берутся из bootstrap.php: check() и report().
 *
 * Решения по заявкам принимаются от имени конкретных сотрудников через
 * контекст операции CRM: из консоли пользователя нет, со страницы
 * администрирования это админ, и в обоих случаях проверка согласующего
 * в PurchaseFlow::finalize() была бы пропущена.
 */

CModule::IncludeModule('crm');
CModule::IncludeModule('catalog');
CModule::IncludeModule('alex.autoservice');

use Alex\Autoservice\Service\PartsCatalog;
use Alex\Autoservice\Service\Purchase;
use Alex\Autoservice\Service\PurchaseFlow;

echo "=== [1] миграция ===\n";

report(\Alex\Autoservice\Migration\Manager::up());

$entityTypeId = Purchase::getEntityTypeId();
$ufEntity     = \Alex\Autoservice\Service\SmartProcess::getUserFieldEntityId($entityTypeId);

foreach (['UF_PURCHASE_APPROVER', 'UF_PURCHASE_APPROVAL_AT', 'UF_PURCHASE_ESCALATED', 'UF_PURCHASE_PROCESSED'] as $field) {
    check('поле ' . str_pad($field, 26),
        \Alex\Autoservice\Service\UserField::getId($ufEntity, $field) > 0);
}

check('агент согласования зарегистрирован',
    (bool) \CAgent::GetList([], ['NAME' => \Alex\Autoservice\Agent\PurchaseAgent::NAME])->Fetch());

echo "\n=== [2] уборка прошлых прогонов ===\n";

$factory = Purchase::getFactory();
$removed = 0;

foreach ($factory->getItems(['select' => ['ID']]) as $leftover) {
    $operation = $factory->getDeleteOperation($leftover);

    foreach (['disableRecycleBin', 'disableBizProc', 'disableCheckAccess'] as $method) {
        if (method_exists($operation, $method)) {
            $operation->$method();
        }
    }

    if ($operation->launch()->isSuccess()) {
        $removed++;
    }
}

echo '  удалено заявок: ' . $removed . "\n";

/**
 * @param \Bitrix\Crm\Item $item
 * @param int              $userId
 *
 * @return bool
 */
$saveAs = static function ($item, int $userId) use ($factory): bool {
    $context = clone \Bitrix\Crm\Service\Container::getInstance()->getContext();
    $context->setUserId($userId);

    $operation = $factory->getUpdateOperation($item, $context);

    if (method_exists($operation, 'disableCheckAccess')) {
        $operation->disableCheckAccess();
    }

    return $operation->launch()->isSuccess();
};

/**
 * @param int    $userId
 * @param string $tag
 *
 * @return string[]
 */
$notices = static function (int $userId, string $tag): array {
    $connection = \Bitrix\Main\Application::getConnection();
    $sql        = $connection->getSqlHelper();

    $rows = $connection->query(
        "SELECT M.MESSAGE FROM b_im_message M"
        . " INNER JOIN b_im_relation R ON R.CHAT_ID = M.CHAT_ID AND R.MESSAGE_TYPE = 'S'"
        . " WHERE M.NOTIFY_TAG = '" . $sql->forSql('alex.autoservice|' . $tag) . "'"
        . " AND R.USER_ID = " . $userId
        . " ORDER BY M.ID DESC"
    )->fetchAll();

    return array_map(static fn(array $row): string => (string) $row['MESSAGE'], $rows);
};

/**
 * @param string[] $messages
 * @param string   $needle
 *
 * @return bool
 */
$hasNotice = static function (array $messages, string $needle): bool {
    foreach ($messages as $message) {
        if (mb_strpos($message, $needle) !== false) {
            return true;
        }
    }

    return false;
};

echo "\n=== [2а] уведомления пишутся в мессенджер ===\n";

$connection = \Bitrix\Main\Application::getConnection();

check('модуль im подключён', \Bitrix\Main\Loader::includeModule('im'));

foreach (['b_im_message' => ['CHAT_ID', 'MESSAGE', 'NOTIFY_TAG'], 'b_im_relation' => ['CHAT_ID', 'USER_ID', 'MESSAGE_TYPE']] as $table => $columns) {
    $fields  = $connection->isTableExists($table) ? $connection->getTableFields($table) : [];
    $missing = array_diff($columns, array_keys($fields));

    check('таблица ' . $table, !$missing, $missing ? 'нет колонок: ' . implode(', ', $missing) : '');
}

echo "\n=== [3] ручная заявка ===\n";

$parts = PartsCatalog::getParts();
check('в каталоге есть запчасти', count($parts) > 0,
    'раздел ' . PartsCatalog::getSectionId() . ' пуст — запустите DemoData::seed()');

if (!$parts) {
    return;
}
$part  = $parts[0];
$users = (array) \Bitrix\Main\Web\Json::decode(
    (string) \Bitrix\Main\Config\Option::get('alex.autoservice', 'structure_users', '{}')
);

$initiator = (int) ($users['MECHANIC'][0] ?? 1);
$buyers    = array_map('intval', (array) ($users['BUYER'] ?? []));
$head      = (int) ($users['PURCH_HEAD'][0] ?? 0);

echo '  инициатор: ' . $initiator . ', закупщики: ' . implode(', ', $buyers) . ', начальник: ' . $head . "\n";

$requestId = Purchase::createManual(
    [['ID' => $part['ID'], 'NAME' => $part['NAME'], 'PRICE' => $part['PRICE'], 'QUANTITY' => 4]],
    $initiator,
    'Тестовая заявка ' . date('H:i:s')
);

check('заявка создана', $requestId > 0, 'ID = ' . $requestId);

$item = $factory->getItem($requestId);

check('  стадия «Новая»',
    (string) $item->get('STAGE_ID') === Purchase::stageId('NEW'));
check('  инициатор записан', (int) $item->get('UF_PURCHASE_INITIATOR') === $initiator);

echo "\n=== [4] назначение согласующего ===\n";

report(PurchaseFlow::process());

$item = $factory->getItem($requestId);

check('стадия «На одобрении»',
    (string) $item->get('STAGE_ID') === Purchase::stageId('APPROVAL'),
    (string) $item->get('STAGE_ID'));
check('назначен закупщик', in_array((int) $item->get('UF_PURCHASE_APPROVER'), $buyers, true),
    'назначен ' . $item->get('UF_PURCHASE_APPROVER'));
check('отметка времени проставлена', !empty($item->get('UF_PURCHASE_APPROVAL_AT')));

echo "\n=== [5] эскалация по таймауту ===\n";

// Отматываем время постановки на согласование за пределы срока
$timeout = PurchaseFlow::getTimeout();

$item->set('UF_PURCHASE_APPROVAL_AT',
    (new \Bitrix\Main\Type\DateTime())->add('-' . ($timeout + 5) . ' minutes'));

$factory->getUpdateOperation($item)->launch();

echo '  срок согласования: ' . $timeout . " мин., время отмотано назад\n";

report(PurchaseFlow::process());

$item = $factory->getItem($requestId);

check('согласующий сменился на начальника',
    (int) $item->get('UF_PURCHASE_APPROVER') === $head,
    'стало ' . $item->get('UF_PURCHASE_APPROVER'));
check('отметка эскалации', (int) $item->get('UF_PURCHASE_ESCALATED') === 1);

report(PurchaseFlow::process());

$item = $factory->getItem($requestId);

check('повторная эскалация не происходит', (int) $item->get('UF_PURCHASE_ESCALATED') === 1);

echo "\n=== [6] отказ без причины (решает начальник) ===\n";

$item->set('STAGE_ID', Purchase::stageId('FAIL'));
$saveAs($item, $head);

report(PurchaseFlow::process());

$item = $factory->getItem($requestId);

check('заявка не считается обработанной', (int) $item->get('UF_PURCHASE_PROCESSED') !== 1,
    'ждём заполнения причины');
check('согласующему ушло напоминание указать причину',
    $hasNotice($notices($head, 'purchase-reason-' . $requestId), 'Причина отказа'));
check('инициатору результат пока не отправлен',
    !$notices($initiator, 'purchase-result-' . $requestId));

echo "\n=== [7] отказ с причиной ===\n";

$item->set('UF_PURCHASE_REASON', 'Закупка отложена до следующего квартала');
$saveAs($item, $head);

$quantityBefore = PartsCatalog::getQuantity((int) $part['ID']);

report(PurchaseFlow::process());

$item = $factory->getItem($requestId);

check('заявка обработана', (int) $item->get('UF_PURCHASE_PROCESSED') === 1);
check('остаток не изменился',
    PartsCatalog::getQuantity((int) $part['ID']) === $quantityBefore);

$rejected = $notices($initiator, 'purchase-result-' . $requestId);

check('инициатору ушло уведомление об отказе', $hasNotice($rejected, 'отклонена'),
    $rejected ? $rejected[0] : 'уведомления нет');
check('  в нём причина от отдела закупок',
    $hasNotice($rejected, 'Закупка отложена до следующего квартала'));

echo "\n=== [8] одобрение (решает назначенный закупщик) ===\n";

$secondId = Purchase::createManual(
    [['ID' => $part['ID'], 'NAME' => $part['NAME'], 'PRICE' => $part['PRICE'], 'QUANTITY' => 7]],
    $initiator,
    'Тестовая заявка на одобрение ' . date('H:i:s')
);

PurchaseFlow::process();

$second   = $factory->getItem($secondId);
$approver = (int) $second->get('UF_PURCHASE_APPROVER');

$second->set('STAGE_ID', Purchase::stageId('SUCCESS'));
$saveAs($second, $approver);

check('стадию сменил закупщик',
    (int) $factory->getItem($secondId)->get('UPDATED_BY') === $approver,
    'UPDATED_BY = ' . $factory->getItem($secondId)->get('UPDATED_BY') . ', ожидался ' . $approver);

$before = PartsCatalog::getQuantity((int) $part['ID']);

report(PurchaseFlow::process());

$after = PartsCatalog::getQuantity((int) $part['ID']);

check('остаток пополнен на 7', $after === $before + 7, $before . ' → ' . $after);
check('заявка помечена обработанной',
    (int) $factory->getItem($secondId)->get('UF_PURCHASE_PROCESSED') === 1);

$approved = $notices($initiator, 'purchase-result-' . $secondId);

check('инициатору ушло уведомление об одобрении', $hasNotice($approved, 'одобрена'),
    $approved ? $approved[0] : 'уведомления нет');
check('  в нём пополненная запчасть', $hasNotice($approved, (string) $part['NAME']));

echo "\n=== [9] повторный проход ничего не меняет ===\n";

report(PurchaseFlow::process());

check('остаток не пополнился повторно',
    PartsCatalog::getQuantity((int) $part['ID']) === $after,
    'идемпотентность обработки');

echo "\n=== [10] самоодобрение инициатором ===\n";

$thirdId = Purchase::createManual(
    [['ID' => $part['ID'], 'NAME' => $part['NAME'], 'PRICE' => $part['PRICE'], 'QUANTITY' => 5]],
    $initiator,
    'Тестовая заявка на самоодобрение ' . date('H:i:s')
);

PurchaseFlow::process();

$third = $factory->getItem($thirdId);

$third->set('STAGE_ID', Purchase::stageId('SUCCESS'));
$saveAs($third, $initiator);

// Без этой проверки тест мог бы пройти вхолостую: при нулевом
// UPDATED_BY finalize() проверку согласующего пропускает
check('стадию сменил сам механик',
    (int) $factory->getItem($thirdId)->get('UPDATED_BY') === $initiator,
    'UPDATED_BY = ' . $factory->getItem($thirdId)->get('UPDATED_BY') . ', ожидался ' . $initiator);

$before = PartsCatalog::getQuantity((int) $part['ID']);

report(PurchaseFlow::process());

$third = $factory->getItem($thirdId);

check('заявка возвращена «На одобрение»',
    (string) $third->get('STAGE_ID') === Purchase::stageId('APPROVAL'),
    (string) $third->get('STAGE_ID'));
check('заявка не помечена обработанной', (int) $third->get('UF_PURCHASE_PROCESSED') !== 1);
check('механику объяснили, почему заявка вернулась',
    $hasNotice($notices($initiator, 'purchase-denied-' . $thirdId), 'только отдел закупок'));
check('остаток не изменился', PartsCatalog::getQuantity((int) $part['ID']) === $before,
    $before . ' → ' . PartsCatalog::getQuantity((int) $part['ID']));

echo "\n=== [11] после возврата заявку одобряет закупщик ===\n";

$approver = (int) $third->get('UF_PURCHASE_APPROVER');

$third->set('STAGE_ID', Purchase::stageId('SUCCESS'));
$saveAs($third, $approver);

report(PurchaseFlow::process());

check('остаток пополнен на 5',
    PartsCatalog::getQuantity((int) $part['ID']) === $before + 5,
    $before . ' → ' . PartsCatalog::getQuantity((int) $part['ID']));
check('заявка помечена обработанной',
    (int) $factory->getItem($thirdId)->get('UF_PURCHASE_PROCESSED') === 1);

echo "\n=== [12] откат ===\n";

$journalBefore = count(\Alex\Autoservice\Migration\Manager::getApplied());

// Manager::down() без аргументов откатывает последнюю применённую
// миграцию, а последняя давно не эта. Зовём свою по версии: журнал
// остаётся нетронутым, а следующий блок возвращает всё на место
$migration = \Alex\Autoservice\Migration\Manager::get('20261115090000');

$migration->down();

report($migration->getReport());

check('агент снят',
    !\CAgent::GetList([], ['NAME' => \Alex\Autoservice\Agent\PurchaseAgent::NAME])->Fetch());
check('поля сняты',
    \Alex\Autoservice\Service\UserField::getId($ufEntity, 'UF_PURCHASE_APPROVER') === 0);

$migration = \Alex\Autoservice\Migration\Manager::get('20261115090000');

$migration->up();

report($migration->getReport());
