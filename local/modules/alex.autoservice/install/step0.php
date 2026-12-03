<?php

use Bitrix\Main\Localization\Loc;

/** @var CMain $APPLICATION */

Loc::loadMessages(__FILE__);

?>
<form action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>" method="post">
    <?= bitrix_sessid_post() ?>
    <input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">
    <input type="hidden" name="id" value="alex.autoservice">
    <input type="hidden" name="install" value="Y">
    <input type="hidden" name="step" value="2">

    <p><?= Loc::getMessage('ALEX_AUTOSERVICE_STEP0_INTRO') ?></p>
    <p>
        <label for="demo_password"><?= Loc::getMessage('ALEX_AUTOSERVICE_STEP0_PASSWORD') ?></label><br>
        <input type="password" id="demo_password" name="demo_password" size="30" autocomplete="new-password">
    </p>
    <p><?= Loc::getMessage('ALEX_AUTOSERVICE_STEP0_PASSWORD_HINT') ?></p>

    <input type="submit" name="inst" value="<?= Loc::getMessage('ALEX_AUTOSERVICE_STEP0_SUBMIT') ?>">
</form>
