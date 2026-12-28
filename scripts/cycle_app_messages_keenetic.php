<?php
/*
 * Cycle of the "Messages" module: speeds and load of Keenetic routers for the charts (modules/app_messages/messages_keenetic_log.inc.php).
 * If the writing is off (by default) or there is no router, it exits at once.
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

if (!messagesKeeneticEnabled() || !messagesKeeneticLogOn(messagesKeeneticLogConfig())) {
    echo date("H:i:s") . " Writing of Keenetic charts is off" . PHP_EOL;
    $db->Disconnect();
    exit;
}

$heartbeat = $checked = 0;
$go = true;
messagesKeeneticLogLoop(function () use ($cycle, &$heartbeat, &$checked, &$go) {
    if (time() - $heartbeat >= 10) {
        $heartbeat = time();
        setGlobal($cycle . 'Run', time(), 1);
    }
    if (time() - $checked >= 2) {
        $checked = time();
        $control = getGlobal($cycle . 'Control');
        $go = !file_exists('./reboot') && $control != 'stop' && $control != 'restart' && !isset($_GET['onetime']);
    }
    return $go;
});
$db->Disconnect();
