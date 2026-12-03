<?php

$MESS['ALEX_AUTOSERVICE_OPT_NO_MODULE'] = 'Модуль alex.autoservice или модуль CRM не подключается';
$MESS['ALEX_AUTOSERVICE_OPT_SAVED']     = 'Настройки сохранены';
$MESS['ALEX_AUTOSERVICE_OPT_ERROR']     = 'Ошибка: #ERROR#';
$MESS['ALEX_AUTOSERVICE_OPT_REPORT']    = 'Результат';
$MESS['ALEX_AUTOSERVICE_OPT_OPEN_ITEM'] = 'Открыть заявку';
$MESS['ALEX_AUTOSERVICE_OPT_SAVE']      = 'Сохранить';

$MESS['ALEX_AUTOSERVICE_OPT_TAB_SETTINGS']       = 'Настройки';
$MESS['ALEX_AUTOSERVICE_OPT_TAB_SETTINGS_TITLE'] = 'Параметры автоматизации сервисного центра';
$MESS['ALEX_AUTOSERVICE_OPT_TAB_CHECK']          = 'Проверка';
$MESS['ALEX_AUTOSERVICE_OPT_TAB_CHECK_TITLE']    = 'Ручной запуск автоматических процессов';

$MESS['ALEX_AUTOSERVICE_OPT_HEADING_PURCHASE'] = 'Заявки на закупку';
$MESS['ALEX_AUTOSERVICE_OPT_TIMEOUT']          = 'Срок согласования до эскалации, мин.';
$MESS['ALEX_AUTOSERVICE_OPT_SYNC_URL']         = 'Адрес сервиса остатков';
$MESS['ALEX_AUTOSERVICE_OPT_SYNC_URL_HINT']    = 'Пусто — используется random.org. #COUNT# заменяется на число позиций.';

$MESS['ALEX_AUTOSERVICE_OPT_HEADING_LOG'] = 'Журнал';
$MESS['ALEX_AUTOSERVICE_OPT_LOG']         = 'Вести журнал';
$MESS['ALEX_AUTOSERVICE_OPT_LOG_HINT']    = 'в /local/logs/autoservice_ДД.ММ.ГГГГ.log';

$MESS['ALEX_AUTOSERVICE_OPT_HEADING_ENTITIES'] = 'Созданные сущности';
$MESS['ALEX_AUTOSERVICE_OPT_SERVICE_CATEGORY'] = 'Воронка «Сервисное обслуживание», ID';
$MESS['ALEX_AUTOSERVICE_OPT_PURCHASE_TYPE']    = 'Смарт-процесс «Заявки на закупку», ENTITY_TYPE_ID';
$MESS['ALEX_AUTOSERVICE_OPT_PARTS_SECTION']    = 'Раздел каталога «Запчасти», ID';

$MESS['ALEX_AUTOSERVICE_OPT_HEADING_AUTO']  = 'Автоматическая заявка на закупку';
$MESS['ALEX_AUTOSERVICE_OPT_PART']          = 'Запчасть';
$MESS['ALEX_AUTOSERVICE_OPT_STOCK']         = 'остаток #QUANTITY#';
$MESS['ALEX_AUTOSERVICE_OPT_NO_PARTS']      = 'В разделе «Запчасти» нет позиций';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_AUTO']      = 'Обнулить остаток';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_AUTO_HINT'] = 'Создаёт настоящую заявку: 10 шт., сразу «Выполнено», уведомление закупщикам, остаток 10. По одной запчасти — не чаще раза в 20 часов.';
$MESS['ALEX_AUTOSERVICE_OPT_AUTO_NO_PART']  = 'Запчасть не найдена в разделе «Запчасти»';
$MESS['ALEX_AUTOSERVICE_OPT_AUTO_ZEROED']   = 'Остаток «#NAME#»: #FROM# → 0';
$MESS['ALEX_AUTOSERVICE_OPT_AUTO_SKIPPED']  = 'Автозаявка не создана: по этой запчасти она уже была за последние 20 часов. Остаток возвращён: #FROM#';
$MESS['ALEX_AUTOSERVICE_OPT_AUTO_CREATED']  = 'Создана заявка ID #ID# на #QUANTITY# шт., остаток на складе: #STOCK#';

$MESS['ALEX_AUTOSERVICE_OPT_HEADING_AGENTS']     = 'Агенты';
$MESS['ALEX_AUTOSERVICE_OPT_SYNC']               = 'Синхронизация остатков';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_SYNC']           = 'Запустить сейчас';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_SYNC_HINT']      = 'то же, что ежедневный агент: остатки всех запчастей из сервиса, автозаявки по нулевым';
$MESS['ALEX_AUTOSERVICE_OPT_APPROVAL']           = 'Согласование заявок';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_APPROVAL']       = 'Запустить сейчас';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_APPROVAL_HINT']  = 'то же, что агент раз в 5 минут: назначение, эскалация, одобрение и отказ';
$MESS['ALEX_AUTOSERVICE_OPT_HEADING_HEALTH']     = 'Самопроверка';
$MESS['ALEX_AUTOSERVICE_OPT_HEALTH']             = 'Сущности, стадии, поля и агенты модуля';
$MESS['ALEX_AUTOSERVICE_OPT_RUN_HEALTH']         = 'Проверить';
