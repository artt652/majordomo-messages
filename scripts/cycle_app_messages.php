<?php
/*
 * Cycle of the "Messages" module: Telegram bot (messages_telegram.inc.php). Without a bot token it exits at once.
 */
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

if (!messagesTelegramEnabled()) {
    echo date("H:i:s") . " Telegram bot is not configured" . PHP_EOL;
    $db->Disconnect();
    exit;
}

messagesAccountEnsure();

$heartbeat = 0;
messagesTelegramLoop(function () use ($cycle, &$heartbeat) {
    if (time() - $heartbeat >= 10) {
        $heartbeat = time();
        setGlobal($cycle . 'Run', time(), 1);
    }
    $control = getGlobal($cycle . 'Control');
    return !file_exists('./reboot') && $control != 'stop' && $control != 'restart' && !isset($_GET['onetime']);
});
$db->Disconnect();
