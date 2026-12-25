<?php
/*
 * Cycle of the "Messages" module: Telegram bot (messages_telegram.inc.php) and Google notifications of the Android app
 * (messages_push.inc.php). Without both it exits at once.
 */
// not from a browser: some systems start cycles with php-cgi, so the request is checked too
if (PHP_SAPI != 'cli' && !empty($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}
chdir(dirname(__FILE__) . '/../');
include_once("./config.php");
include_once("./lib/loader.php");
include_once("./lib/threads.php");
set_time_limit(0);

$db = new mysql(DB_HOST, '', DB_USER, DB_PASSWORD, DB_NAME);

include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");
$ctl = new control_modules();
include_once(DIR_MODULES . 'app_messages/app_messages.class.php');

$cycle = str_replace('.php', '', basename(__FILE__));
echo date("H:i:s") . " running " . basename(__FILE__) . PHP_EOL;

if (!messagesTelegramEnabled() && !messagesPushEnabled()) {
    echo date("H:i:s") . " Neither Telegram bot nor Google notifications are configured" . PHP_EOL;
    $db->Disconnect();
    exit;
}

messagesAccountEnsure();

$heartbeat = 0;
$tick = function () use ($cycle, &$heartbeat) {
    if (time() - $heartbeat >= 10) {
        $heartbeat = time();
        setGlobal($cycle . 'Run', time(), 1);
    }
    $control = getGlobal($cycle . 'Control');
    return !file_exists('./reboot') && $control != 'stop' && $control != 'restart' && !isset($_GET['onetime']);
};
if (messagesTelegramEnabled()) {
    messagesTelegramLoop($tick);
} else {
    messagesPushLoop($tick);
}
$db->Disconnect();
