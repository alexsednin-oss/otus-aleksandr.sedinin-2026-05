<?php
/**
 * Тест: Автоматическая заявка на закупку при нулевом остатке
 *
 * Проверяет сценарий ТЗ изолированно, без внешнего сервиса остатков:
 * запрос на 10 единиц, уведомление закупщикам, остаток 10, заявка сразу
 * в «Выполнено» без согласования. Убирает за собой заявку и возвращает
 * остаток, поэтому не мешает остальным тестам и повторным прогонам.
 *
 * Запускается через tools/tests/run.php или страницу администрирования.
 * Счётчики и вывод берутся из bootstrap.php: check() и report().
 */

CModule::IncludeModule('crm');
CModule::IncludeModule('catalog');
CModule::IncludeModule('im');
CModule::IncludeModule('alex.autoservice');

use Alex\Autoservice\Service\Access;
use Alex\Autoservice\Service\PartsCatalog;
use Alex\Autoservice\Service\Purchase;
use Alex\Autoservice\Service\PurchaseFlow;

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
 * @param int $productId
 *
 * @return int[]
 */
$autoIds = static function (int $productId): array {
    $ids = [];

    foreach (Purchase::getFactory()->getItems([
        'select' => ['ID'],
        'filter' => ['=UF_PURCHASE_PRODUCT' => $productId, '=UF_PURCHASE_AUTO' => 1],
    ]) as $item) {
        $ids[] = (int) $item->getId();
    }

    return $ids;
};

$factory  = Purchase::getFactory();
$created  = [];
$part     = null;
$original = 0;

echo "=== [1] выбор запчасти ===\n";

// Защита от повторов не даёт создать вторую автозаявку по запчасти в
// течение 20 часов. Берём позицию, по которой её сейчас нет
foreach (PartsCatalog::getParts() as $candidate) {
    if (!Purchase::hasRecentAuto((int) $candidate['ID'])) {
        $part = $candidate;
        break;
    }
}

check('есть запчасть без недавней автозаявки', $part !== null,
    $part ? $part['NAME'] . ', ID = ' . $part['ID'] : 'по всем позициям были автозаявки за последние 20 часов');

if (!$part) {
    return;
}

$productId = (int) $part['ID'];
$original  = PartsCatalog::getQuantity($productId);
$before    = $autoIds($productId);

echo '  исходный остаток: ' . $original . "\n";

try {
    echo "\n=== [2] остаток обнулился — автозакупка ===\n";

    PartsCatalog::setQuantity($productId, 0);
    $part['QUANTITY'] = 0;

    $auto = Purchase::createAuto($part);

    if ($auto['ID'] > 0) {
        $created[] = $auto['ID'];
    }

    check('заявка создана', $auto['ID'] > 0 && !$auto['SKIPPED'], 'ID = ' . $auto['ID']);
    check('остаток стал 10', PartsCatalog::getQuantity($productId) === Purchase::AUTO_QUANTITY,
        'остаток: ' . PartsCatalog::getQuantity($productId));

    $item = $auto['ID'] ? $factory->getItem($auto['ID']) : null;

    check('заявка читается', $item !== null);

    if (!$item) {
        return;
    }

    echo "\n=== [3] заявка без согласования ===\n";

    check('стадия сразу «Выполнено»', (string) $item->get('STAGE_ID') === Purchase::stageId('SUCCESS'),
        (string) $item->get('STAGE_ID'));
    check('помечена автоматической', (int) $item->get('UF_PURCHASE_AUTO') === 1);
    check('помечена обработанной', (int) $item->get('UF_PURCHASE_PROCESSED') === 1);
    check('согласующий не назначался', (int) $item->get('UF_PURCHASE_APPROVER') === 0);
    check('связана с запчастью', (int) $item->get('UF_PURCHASE_PRODUCT') === $productId);

    echo "\n=== [4] товарная позиция ===\n";

    $rows = (array) \CCrmProductRow::LoadRows(
        \CCrmOwnerTypeAbbr::ResolveByTypeID(Purchase::getEntityTypeId()),
        $auto['ID']
    );

    check('одна позиция', count($rows) === 1, 'позиций: ' . count($rows));
    check('та самая запчасть', (int) ($rows[0]['PRODUCT_ID'] ?? 0) === $productId,
        (string) ($rows[0]['PRODUCT_NAME'] ?? ''));
    check('количество 10', (float) ($rows[0]['QUANTITY'] ?? 0) === (float) Purchase::AUTO_QUANTITY,
        'количество: ' . ($rows[0]['QUANTITY'] ?? '—'));

    echo "\n=== [5] уведомление закупщикам ===\n";

    $recipients = Purchase::getBuyers();

    echo '  получатели: ' . implode(', ', $recipients) . "\n";

    foreach ($recipients as $userId) {
        $messages = $notices($userId, 'auto-purchase-' . $productId);
        $text     = $messages[0] ?? '';

        check('  пользователь ' . $userId . ' получил уведомление',
            mb_strpos($text, (string) $part['NAME']) !== false
            && mb_strpos($text, (string) Purchase::AUTO_QUANTITY) !== false,
            $text !== '' ? $text : 'уведомления нет');
    }

    check('начальник отдела закупок среди получателей',
        in_array((int) (Access::getUsersByRole(Access::ROLE_PURCH_HEAD)[0] ?? 0), $recipients, true));

    echo "\n=== [6] агент согласования не трогает автозаявку ===\n";

    report(PurchaseFlow::process());

    $item = $factory->getItem($auto['ID']);

    check('стадия не изменилась', (string) $item->get('STAGE_ID') === Purchase::stageId('SUCCESS'));
    check('склад не пополнен второй раз', PartsCatalog::getQuantity($productId) === Purchase::AUTO_QUANTITY,
        'остаток: ' . PartsCatalog::getQuantity($productId));

    echo "\n=== [7] защита от повторов ===\n";

    PartsCatalog::setQuantity($productId, 0);
    $part['QUANTITY'] = 0;

    $again = Purchase::createAuto($part);

    if ($again['ID'] > 0) {
        $created[] = $again['ID'];
    }

    check('повторная заявка не создаётся', $again['SKIPPED'] === true && $again['ID'] === 0);
    check('новых заявок по запчасти ровно одна',
        count(array_diff($autoIds($productId), $before)) === 1,
        'новых: ' . count(array_diff($autoIds($productId), $before)));
    check('остаток при пропуске не меняется', PartsCatalog::getQuantity($productId) === 0,
        'остаток: ' . PartsCatalog::getQuantity($productId));
} finally {
    echo "\n=== [8] уборка ===\n";

    foreach ($created as $id) {
        $item = $factory->getItem($id);

        if (!$item) {
            continue;
        }

        $operation = $factory->getDeleteOperation($item);

        foreach (['disableRecycleBin', 'disableBizProc', 'disableCheckAccess'] as $method) {
            if (method_exists($operation, $method)) {
                $operation->$method();
            }
        }

        $operation->launch();
    }

    PartsCatalog::setQuantity($productId, $original);

    echo '  удалено заявок: ' . count($created) . ', остаток возвращён: ' . $original . "\n";

    check('после уборки защита от повторов снята', !Purchase::hasRecentAuto($productId));
}
