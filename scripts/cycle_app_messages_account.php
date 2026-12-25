<?php
/*
 * Cycle of the "Messages" module: Telegram account (modules/app_messages/account). While the account is off it exits at once.
 * MajorDoMo starts it with any PHP; it continues in a suitable one, see account/runtime.inc.php. Must stay valid for PHP 7.1.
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
include_once(DIR_MODULES . 'app_messages/account/runtime.inc.php');
include_once(DIR_MODULES . 'app_messages/account/cycle.inc.php');

echo date("H:i:s") . " running " . basename(__FILE__) . ", PHP " . PHP_VERSION . PHP_EOL;

messagesAccountCycle(__FILE__);
$db->Disconnect();
