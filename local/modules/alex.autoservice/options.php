<?php

declare(strict_types=1);

use Alex\Autoservice\Service\Log;
use Alex\Autoservice\Service\PartsCatalog;
use Alex\Autoservice\Service\PartsSync;
use Alex\Autoservice\Service\Purchase;
use Alex\Autoservice\Service\PurchaseFlow;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

/**
 * Настройки модуля: /bitrix/admin/settings.php?mid=alex.autoservice
 *
 * @var CMain $APPLICATION
 * @var CUser $USER
 */

$moduleId = 'alex.autoservice';

Loc::loadMessages(__FILE__);

if (!$USER->IsAdmin()) {
    return;
}

if (!Loader::includeModule($moduleId) || !Loader::includeModule('crm')) {
    CAdminMessage::ShowMessage(Loc::getMessage('ALEX_AUTOSERVICE_OPT_NO_MODULE'));

    return;
}

$request = Context::getCurrent()->getRequest();
$pageUrl = $APPLICATION->GetCurPage() . '?mid=' . urlencode($moduleId) . '&lang=' . LANGUAGE_ID;
$report  = [];
$itemUrl = '';
$error   = '';

/**
 * @param int $productId
 *
 * @return array{lines: string[], url: string}
 */
$runAuto = static function (int $productId): array {
    $parts = array_column(PartsCatalog::getParts(), null, 'ID');

    if (!isset($parts[$productId])) {
        return ['lines' => [Loc::getMessage('ALEX_AUTOSERVICE_OPT_AUTO_NO_PART')], 'url' => ''];
    }

    $part     = $parts[$productId];
    $previous = PartsCatalog::getQuantity($productId);

    PartsCatalog::setQuantity($productId, 0);
    $part['QUANTITY'] = 0;

    $lines = [Loc::getMessage('ALEX_AUTOSERVICE_OPT_AUTO_ZEROED', [
        '#NAME#' => $part['NAME'],
        '#FROM#' => $previous,
    ])];

    $auto = Purchase::createAuto($part);

    if ($auto['SKIPPED']) {
        // Заявку не создали — склад не должен остаться пустым из-за проверки
        PartsCatalog::setQuantity($productId, $previous);

        $lines[] = Loc::getMessage('ALEX_AUTOSERVICE_OPT_AUTO_SKIPPED', ['#FROM#' => $previous]);

        return ['lines' => $lines, 'url' => ''];
    }

    $lines[] = Loc::getMessage('ALEX_AUTOSERVICE_OPT_AUTO_CREATED', [
        '#ID#'       => $auto['ID'],
        '#QUANTITY#' => $auto['QUANTITY'],
        '#STOCK#'    => PartsCatalog::getQuantity($productId),
    ]);

    $url = Container::getInstance()->getRouter()->getItemDetailUrl(Purchase::getEntityTypeId(), $auto['ID']);

    return ['lines' => $lines, 'url' => $url ? (string) $url : ''];
};

if ($request->isPost() && check_bitrix_sessid()) {
    try {
        if ($request->getPost('save') !== null) {
            Option::set($moduleId, PurchaseFlow::OPTION_TIMEOUT,
                (string) max(1, (int) $request->getPost('approval_timeout_minutes')));
            Option::set($moduleId, PartsSync::OPTION_URL, trim((string) $request->getPost('parts_sync_url')));
            Option::set($moduleId, Log::OPTION_NAME, $request->getPost('log_enabled') === 'Y' ? 'Y' : 'N');

            LocalRedirect($pageUrl . '&saved=Y');
        }

        switch ((string) $request->getPost('run')) {
            case 'auto':
                $result  = $runAuto((int) $request->getPost('product_id'));
                $report  = $result['lines'];
                $itemUrl = $result['url'];
                break;

            case 'sync':
                $report = PartsSync::run();
                break;

            case 'approval':
                $report = PurchaseFlow::process();
                break;

            case 'health':
                $report = [];

                foreach (\Alex\Autoservice\Service\HealthCheck::run() as $row) {
                    $report[] = ($row['ok'] ? '✓ ' : '✗ ') . $row['title']
                        . ($row['detail'] !== '' ? ' — ' . $row['detail'] : '');
                }
                break;
        }
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
}

if ($request->get('saved') === 'Y') {
    CAdminMessage::ShowNote(Loc::getMessage('ALEX_AUTOSERVICE_OPT_SAVED'));
}

if ($error !== '') {
    CAdminMessage::ShowMessage(Loc::getMessage('ALEX_AUTOSERVICE_OPT_ERROR', ['#ERROR#' => $error]));
}

if ($report) {
    $details = implode('<br>', array_map('htmlspecialcharsbx', $report));

    if ($itemUrl !== '') {
        $details .= '<br><a href="' . htmlspecialcharsbx($itemUrl) . '" target="_blank">'
            . Loc::getMessage('ALEX_AUTOSERVICE_OPT_OPEN_ITEM') . '</a>';
    }

    CAdminMessage::ShowMessage([
        'MESSAGE' => Loc::getMessage('ALEX_AUTOSERVICE_OPT_REPORT'),
        'DETAILS' => $details,
        'TYPE'    => 'OK',
        'HTML'    => true,
    ]);
}

$timeout    = PurchaseFlow::getTimeout();
$syncUrl    = (string) Option::get($moduleId, PartsSync::OPTION_URL, '');
$logEnabled = Log::isEnabled();
$parts      = PartsCatalog::getParts();

$tabControl = new CAdminTabControl('alex_autoservice_options', [
    [
        'DIV'   => 'settings',
        'TAB'   => Loc::getMessage('ALEX_AUTOSERVICE_OPT_TAB_SETTINGS'),
        'TITLE' => Loc::getMessage('ALEX_AUTOSERVICE_OPT_TAB_SETTINGS_TITLE'),
    ],
    [
        'DIV'   => 'check',
        'TAB'   => Loc::getMessage('ALEX_AUTOSERVICE_OPT_TAB_CHECK'),
        'TITLE' => Loc::getMessage('ALEX_AUTOSERVICE_OPT_TAB_CHECK_TITLE'),
    ],
]);

?>
<form method="post" action="<?= htmlspecialcharsbx($pageUrl) ?>">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->Begin(); ?>
    <?php $tabControl->BeginNextTab(); ?>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_PURCHASE') ?></td>
    </tr>
    <tr>
        <td width="40%"><label for="approval_timeout_minutes"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_TIMEOUT') ?></label></td>
        <td width="60%">
            <input type="number" min="1" id="approval_timeout_minutes" name="approval_timeout_minutes"
                   value="<?= $timeout ?>" size="8">
        </td>
    </tr>
    <tr>
        <td><label for="parts_sync_url"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_SYNC_URL') ?></label></td>
        <td>
            <input type="text" id="parts_sync_url" name="parts_sync_url" size="70"
                   value="<?= htmlspecialcharsbx($syncUrl) ?>"
                   placeholder="<?= htmlspecialcharsbx(PartsSync::getUrl()) ?>">
        </td>
    </tr>
    <tr>
        <td></td>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_SYNC_URL_HINT') ?></td>
    </tr>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_LOG') ?></td>
    </tr>
    <tr>
        <td><label for="log_enabled"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_LOG') ?></label></td>
        <td>
            <input type="checkbox" id="log_enabled" name="log_enabled" value="Y"<?= $logEnabled ? ' checked' : '' ?>>
            <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_LOG_HINT') ?>
        </td>
    </tr>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_ENTITIES') ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_SERVICE_CATEGORY') ?></td>
        <td><?= (int) Option::get($moduleId, 'service_category_id', 0) ?: '—' ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_PURCHASE_TYPE') ?></td>
        <td><?= Purchase::getEntityTypeId() ?: '—' ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_PARTS_SECTION') ?></td>
        <td><?= PartsCatalog::getSectionId() ?: '—' ?></td>
    </tr>

    <?php $tabControl->BeginNextTab(); ?>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_HEALTH') ?></td>
    </tr>
    <tr>
        <td width="40%"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEALTH') ?></td>
        <td width="60%">
            <button type="submit" name="run" value="health" class="adm-btn">
                <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_HEALTH') ?>
            </button>
        </td>
    </tr>
    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_AUTO') ?></td>
    </tr>
    <tr>
        <td width="40%"><label for="product_id"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_PART') ?></label></td>
        <td width="60%">
            <?php if ($parts): ?>
                <select id="product_id" name="product_id">
                    <?php foreach ($parts as $part): ?>
                        <option value="<?= (int) $part['ID'] ?>">
                            <?= htmlspecialcharsbx($part['NAME']) ?>
                            (<?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_STOCK', ['#QUANTITY#' => (int) $part['QUANTITY']]) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" name="run" value="auto" class="adm-btn">
                    <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_AUTO') ?>
                </button>
            <?php else: ?>
                <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_NO_PARTS') ?>
            <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td></td>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_AUTO_HINT') ?></td>
    </tr>

    <tr class="heading">
        <td colspan="2"><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_HEADING_AGENTS') ?></td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_SYNC') ?></td>
        <td>
            <button type="submit" name="run" value="sync" class="adm-btn">
                <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_SYNC') ?>
            </button>
            <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_SYNC_HINT') ?>
        </td>
    </tr>
    <tr>
        <td><?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_APPROVAL') ?></td>
        <td>
            <button type="submit" name="run" value="approval" class="adm-btn">
                <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_APPROVAL') ?>
            </button>
            <?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_RUN_APPROVAL_HINT') ?>
        </td>
    </tr>

    <?php $tabControl->Buttons(); ?>
    <input type="submit" name="save" value="<?= Loc::getMessage('ALEX_AUTOSERVICE_OPT_SAVE') ?>" class="adm-btn-save">
    <?php $tabControl->End(); ?>
</form>
