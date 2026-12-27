<?php
/*
 * Cycle of the "Messages" module: one subscription to the MQTT broker for all open "MQTT" chats (modules/app_messages/messages_mqtt_hub.inc.php).
 * While nobody looks at the chat it is not connected. If the chat is off or gets messages in another way, it exits at once.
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

$config = messagesMqttConfig();
if (messagesMqttWay($config) != 'cycle' || messagesMqttAccess($config) == 'off' || !messagesMqttBroker($config)) {
    echo date("H:i:s") . " The MQTT chat does not need the cycle" . PHP_EOL;
    $db->Disconnect();
    exit;
}

$heartbeat = $checked = 0;
$go = true;
messagesMqttCycle(function () use ($cycle, &$heartbeat, &$checked, &$go) {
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
