<?php
/*
 * A Telegram account as the second channel of "Messages" (MTProto, the MadelineProto library).
 *
 * This file is the common part: state, settings, users of the channel. The account itself lives in the cycle
 * cycle_app_messages_account, see the directory account. Everything else is the code of the bot (messages_telegram.inc.php): in
 * that cycle its Bot API calls go to the "transport" (messagesAccountClient).
 * A user may be linked through the bot (messages_telegram.BOT_CHAT), the account (ACCOUNT_CHAT) or both; CHANNEL - the preferred one
 * ('' - bot, 'account'), CHAT_ID - the chat there. If the account does not work, the bot sends instead, see messagesTelegramRoute().
 * Differences from the bot: no buttons (/chat is a numbered list), read marks of Telegram work in both directions.
 *
 * messages_account (one row): STATE - off, starting, need_files, installing, wait, need_phone, need_code, need_password, connected,
 * error; LOGGED - there is a session; ACTION and VALUE - a request of the settings page, the cycle takes and clears them.
 */

define('MESSAGES_ACCOUNT_MAX_OUT', 2000 * 1024 * 1024);
define('MESSAGES_ACCOUNT_MAX_IN', 500 * 1024 * 1024);

// Set by the cycle of the account; null - the bot
function messagesTelegramTransport($new = null)
{
    static $transport = null;
    if ($new !== null) {
        $transport = $new ? $new : null;
    }
    return $transport;
}

function messagesTelegramChannel()
{
    return messagesTelegramTransport() ? 'account' : '';
}

// The columns appear after dbInstall(); files may be updated without reinstalling the module
function messagesAccountReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = SQLSelectOne("SHOW TABLES LIKE 'messages_account'") && SQLSelectOne("SHOW COLUMNS FROM messages_telegram_map LIKE 'CHANNEL'")
            && SQLSelectOne("SHOW COLUMNS FROM messages_account LIKE 'FAILED_AT'");
    }
    return $ready;
}

function messagesAccountEnsure()
{
    static $tried = false;
    if (!$tried && !messagesAccountReady()) {
        $tried = true;
        $module = new app_messages();
        $module->dbInstall('');
    }
}

// Column of messages_telegram with the chat of the channel; without arguments - of the current process
function messagesTelegramField($channel = null)
{
    return (($channel === null ? messagesTelegramChannel() : $channel) == 'account') ? 'ACCOUNT_CHAT' : 'BOT_CHAT';
}

// The user who writes from this chat of the current channel; CHAT_ID of the result is this chat
function messagesTelegramByChat($chat_id)
{
    messagesAccountEnsure();
    $row = ((string)$chat_id != '') ? SQLSelectOne("SELECT m.* FROM messages_telegram m JOIN users u ON u.ID=m.USER_ID WHERE m." . messagesTelegramField() . "='" . DBSafe((string)$chat_id) . "'") : array();
    return !empty($row['ID']) ? array('CHAT_ID' => (string)$chat_id) + $row : array();
}

// The account can send now: logged in, the cycle is alive and Telegram answers it
function messagesAccountHealthy()
{
    $row = messagesAccountRow();
    if (!(int)$row['LOGGED'] || $row['STATE'] != 'connected' || ((int)$row['FAILED_AT'] && (int)$row['FAILED_AT'] < time() - 30)) {
        return false;
    }
    return messagesTelegramTransport() || (int)getGlobal('cycle_app_messages_accountRun') > time() - 120;
}

// The channel that sends to the user now: the preferred one, instead of a broken account - the bot.
// $healthy - messagesAccountHealthy(), the bot and the account must come to the same answer
function messagesTelegramRoute($row, $healthy)
{
    if ($row['CHANNEL'] != 'account' || $healthy || $row['BOT_CHAT'] == '' || !messagesTelegramEnabled()) {
        return $row['CHANNEL'];
    }
    return '';
}

function messagesTelegramPrefer($row, $channel)
{
    $chat = $row[messagesTelegramField($channel)];
    if ($chat == '') {
        return;
    }
    // the notice with a button is for the bot only
    SQLExec("UPDATE messages_telegram SET CHANNEL='" . DBSafe($channel) . "', CHAT_ID='" . DBSafe($chat) . "'" . ($channel == 'account' ? ', MODE=IF(MODE=3, 1, MODE)' : '')
        . " WHERE ID=" . (int)$row['ID']);
}

// The user has blocked the channel: go on with the other one, without it sending is switched off
function messagesTelegramBlocked($user_id, $channel, $error)
{
    $row = messagesTelegramUser($user_id);
    if (!count($row)) {
        return;
    }
    $other = ($channel == 'account') ? '' : 'account';
    DebMes('Telegram: user:' . (int)$user_id . ' is unreachable through the ' . ($channel == 'account' ? 'account' : 'bot') . ': ' . $error, 'app_messages');
    $error = DBSafe(mb_substr($error, 0, 250, 'UTF-8'));
    if ($row[messagesTelegramField($other)] != '') {
        messagesTelegramPrefer($row, $other);
        SQLExec("UPDATE messages_telegram SET " . messagesTelegramField($channel) . "='', ERROR='$error' WHERE ID=" . (int)$row['ID']);
        SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID=" . (int)$user_id . " AND REACTION!='' AND CHANNEL='" . ($channel == 'account' ? 'account' : 'bot') . "'");
        return;
    }
    SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID=" . (int)$user_id);
    SQLExec("UPDATE messages_telegram SET MODE=0, ERROR='$error' WHERE ID=" . (int)$row['ID']);
}

function messagesAccountConfig($reload = false)
{
    $rec = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='app_messages'");
    $data = !empty($rec['DATA']) ? @unserialize($rec['DATA']) : array();
    $config = messagesTelegramConfig($reload); // the proxy is common with the bot
    foreach (array('api_id', 'api_hash', 'mtproxy', 'php', 'key') as $k) {
        $name = 'ACCOUNT_' . strtoupper($k);
        $config[$k] = (is_array($data) && isset($data[$name])) ? trim((string)$data[$name]) : '';
    }
    return $config;
}

// Link tg://proxy?server=…&port=…&secret=… (or https://t.me/proxy?…) as settings of the library; array() - not a link
function messagesAccountMtproxy($link)
{
    if (!preg_match('#^(tg://proxy|https?://(www\.)?t\.me/proxy)\?(.+)$#i', trim($link), $m)) {
        return array();
    }
    parse_str($m[3], $q);
    if (empty($q['server']) || empty($q['port']) || empty($q['secret']) || !is_string($q['server']) || !is_string($q['secret']) || !preg_match('/^[\w+\/=-]{16,}$/', str_replace(' ', '+', $q['secret']))) {
        return array();
    }
    return array('address' => $q['server'], 'port' => (int)$q['port'], 'secret' => str_replace(' ', '+', $q['secret']));
}

// Directory of the session, PHP and the library: the random name keeps it closed where .htaccess does not work. '' - no access
function messagesAccountDir()
{
    $config = messagesAccountConfig();
    if (!preg_match('/^[0-9a-f]{32}$/', $config['key'])) {
        return '';
    }
    $dir = ROOT . 'cms/telegram_account_' . $config['key'];
    if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
        return '';
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    return is_writable($dir) ? (string)realpath($dir) : '';
}

function messagesAccountRow()
{
    $row = messagesAccountReady() ? SQLSelectOne("SELECT * FROM messages_account ORDER BY ID LIMIT 1") : array();
    return (is_array($row) ? $row : array()) + array('ID' => 0, 'STATE' => 'off', 'LOGGED' => 0, 'ACTION' => '', 'VALUE' => '', 'MESSAGE' => '', 'HINT' => '', 'NAME' => '', 'USERNAME' => '', 'PHONE' => '', 'FAILED_AT' => 0);
}

function messagesAccountSave($values)
{
    $row = messagesAccountRow();
    $new = array_merge($row, $values);
    if ($row['ID'] && array_map('strval', $new) === array_map('strval', $row)) {
        return;
    }
    if (!$row['ID']) {
        unset($new['ID']);
        SQLInsert('messages_account', $new);
        return;
    }
    // only what is given: the page and the cycle write different columns at the same time
    $set = array();
    foreach ($values as $k => $v) {
        $set[] = "`$k`='" . DBSafe1((string)$v) . "'";
    }
    SQLExec("UPDATE messages_account SET " . implode(', ', $set) . " WHERE ID=" . (int)$row['ID']);
}

function messagesAccountState($state, $message = '')
{
    messagesAccountSave(array('STATE' => $state, 'MESSAGE' => $message));
}

// Request for the cycle
function messagesAccountAsk($action, $value = '')
{
    messagesAccountSave(array('ACTION' => $action, 'VALUE' => $value));
}

// Take the request; the ones that make no sense now are dropped
function messagesAccountTake($allowed)
{
    $row = messagesAccountRow();
    if ($row['ACTION'] == '') {
        return array('ACTION' => '', 'VALUE' => '');
    }
    messagesAccountAsk('', '');
    return in_array($row['ACTION'], $allowed, true) ? array('ACTION' => $row['ACTION'], 'VALUE' => $row['VALUE']) : array('ACTION' => '', 'VALUE' => '');
}

function messagesAccountRemove($path)
{
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path), array('.', '..')) as $name) {
            messagesAccountRemove($path . '/' . $name);
        }
        @rmdir($path);
    } else {
        @unlink($path);
    }
}

// Delete the session; $all - together with the downloaded files
function messagesAccountWipe($all)
{
    $dir = messagesAccountDir();
    if ($dir == '') {
        return;
    }
    if ($all) {
        messagesAccountRemove($dir);
        return;
    }
    foreach (glob($dir . '/session.madeline*') ?: array() as $path) {
        messagesAccountRemove($path);
    }
}

// The account is switched off: the session is deleted, the settings and the downloaded files stay
function messagesAccountForget()
{
    messagesAccountWipe(false);
    messagesAccountSave(array('STATE' => 'off', 'LOGGED' => 0, 'ACTION' => '', 'VALUE' => '', 'MESSAGE' => '', 'HINT' => '', 'NAME' => '', 'USERNAME' => '', 'PHONE' => ''));
}

// 'ready' - logged in, 'running' - the cycle works
function messagesAccountInfo()
{
    $row = messagesAccountRow();
    $run = ($row['STATE'] != 'off') ? (int)getGlobal('cycle_app_messages_accountRun') : 0;
    return array('ready' => (int)$row['LOGGED'], 'running' => ($run && time() - $run < 90) ? 1 : 0, 'state' => $row['STATE'], 'message' => (string)$row['MESSAGE'],
        'hint' => (string)$row['HINT'], 'name' => (string)$row['NAME'], 'username' => (string)$row['USERNAME'], 'phone' => preg_replace('/\D/', '', (string)$row['PHONE']));
}

function messagesAccountEnabled()
{
    if (messagesTelegramTransport()) {
        return true;
    }
    $info = messagesAccountInfo();
    return (bool)$info['ready'];
}

// Is there a channel for this row of messages_telegram (without a row - at least one)
function messagesTelegramServes($row = null)
{
    if ($row === null) {
        return messagesTelegramEnabled() || messagesAccountEnabled();
    }
    return ($row['BOT_CHAT'] != '' && messagesTelegramEnabled()) || ($row['ACCOUNT_CHAT'] != '' && messagesAccountEnabled());
}

// --- Called by the cycle of the account ---

// Does an incoming private message belong here: a linked user or a one-time code
function messagesAccountOwns($chat_id, $text = '')
{
    return preg_match('#^/start\s+[0-9a-f]{32}$#', trim($text))
        || SQLSelectOne("SELECT ID FROM messages_telegram WHERE ACCOUNT_CHAT='" . DBSafe((string)$chat_id) . "'");
}

// The result of a call to Telegram: since when the account does not work
function messagesAccountHealth($ok)
{
    static $failed = null;
    if ($failed === null) {
        $row = messagesAccountRow();
        $failed = (int)$row['FAILED_AT'];
    }
    if ($ok != ($failed == 0)) {
        $failed = $ok ? 0 : time();
        messagesAccountSave(array('FAILED_AT' => $failed));
        DebMes('Telegram account: ' . ($ok ? 'the connection is back' : 'no connection'), 'app_messages');
    }
}

// An update in the format of the Bot API
function messagesAccountUpdate($update)
{
    if (isset($update['message']['message_id'])) {
        messagesAccountSeen((string)$update['message']['chat']['id'], (int)$update['message']['message_id']);
    }
    messagesTelegramUpdate($update);
}

// Every second or so
function messagesAccountTick()
{
    static $next = 0, $busy = false;
    if ($busy) {
        return; // an upload gives control to other tasks
    }
    $busy = true;
    try {
        messagesTelegramProcess();
        if ($next <= time()) {
            $next = time() + 3;
            foreach (SQLSelect("SELECT * FROM messages_telegram WHERE USER_ID>0 AND ACCOUNT_CHAT!=''") as $user) {
                $user['CHAT_ID'] = $user['ACCOUNT_CHAT'];
                messagesAccountReadBy($user['CHAT_ID'], 0);
                messagesAccountMarks($user);
                messagesTelegramClean($user);
            }
        }
    } finally {
        $busy = false;
    }
}

// The user has read our messages in Telegram up to $max_id. The mark can come before the message gets into
// messages_telegram_map, so the last one is checked again for a minute ($max_id=0)
function messagesAccountReadBy($chat_id, $max_id)
{
    static $last = array();
    $chat_id = (string)$chat_id;
    if ($max_id) {
        $last[$chat_id] = array(max((int)$max_id, isset($last[$chat_id]) ? $last[$chat_id][0] : 0), time());
    } elseif (!isset($last[$chat_id]) || $last[$chat_id][1] < time() - 60) {
        return;
    }
    $user = messagesTelegramByChat($chat_id);
    if (empty($user['ID'])) {
        return;
    }
    $rows = SQLSelect("SELECT p.CHAT, MAX(p.HISTORY_ID) AS LAST FROM messages_telegram_map p JOIN messages_history m ON m.ID=p.HISTORY_ID"
        . " WHERE p.CHANNEL='account' AND p.USER_ID=" . (int)$user['USER_ID'] . " AND p.TG_ID<=" . (int)$last[$chat_id][0] . " AND m.TO_USER=" . (int)$user['USER_ID'] . " AND m.READ_AT=0 GROUP BY p.CHAT");
    foreach ($rows as $row) {
        messagesTelegramRead($user['USER_ID'], $row['CHAT'], $row['LAST'], 'read mark');
    }
}

// The last message that came from the user; $id=0 - get it
function messagesAccountSeen($chat_id, $id = 0)
{
    static $last = array();
    if ($id) {
        $last[$chat_id] = max($id, isset($last[$chat_id]) ? $last[$chat_id] : 0);
    }
    return isset($last[$chat_id]) ? $last[$chat_id] : 0;
}

// Read marks for the user: messages written from Telegram become read there when a recipient has read them (a terminal -
// when it has got them). Marks go in order, so the first unread message stops them
function messagesAccountMarks($user)
{
    static $done = array();
    $chat_id = (string)$user['CHAT_ID'];
    $last = isset($done[$chat_id]) ? $done[$chat_id] : 0;
    $max = messagesAccountSeen($chat_id);
    if (!$max) {
        // after a restart of the cycle
        $row = SQLSelectOne("SELECT MAX(TG_ID) AS ID FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID']
            . " AND CHANNEL='account' AND HISTORY_ID=0 AND TARGET!='' AND TARGET NOT LIKE 'shout:%'");
        $max = !empty($row['ID']) ? messagesAccountSeen($chat_id, (int)$row['ID']) : 0;
    }
    if (!$max || $max <= $last) {
        return;
    }
    $rows = SQLSelect("SELECT TG_ID, TARGET FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID'] . " AND CHANNEL='account' AND HISTORY_ID=0 AND TG_ID>$last AND TG_ID<=$max"
        . " AND TARGET!='' AND TARGET NOT LIKE 'shout:%' ORDER BY TG_ID");
    foreach ($rows as $row) {
        $where = "SEND_ID='" . DBSafe($row['TARGET']) . "' AND FROM_USER=" . (int)$user['USER_ID'];
        if (SQLSelectOne("SELECT ID FROM messages_history WHERE $where LIMIT 1")
            && !SQLSelectOne("SELECT ID FROM messages_history WHERE $where AND (READ_AT>0 OR (TO_USER=0 AND DELIVERED>0)) LIMIT 1")) {
            $max = (int)$row['TG_ID'] - 1;
            break;
        }
    }
    if ($max > $last) {
        $res = messagesTelegramCall('readMessages', array('chat_id' => $chat_id, 'message_id' => $max));
        if ($res['ok']) {
            $done[$chat_id] = $max;
        }
    }
}

// Link that opens the chat with the account and puts the code into the message field
function messagesAccountLink($code)
{
    $info = messagesAccountInfo();
    $to = ($info['username'] != '') ? $info['username'] : (($info['phone'] != '') ? '+' . $info['phone'] : '');
    return ($to != '') ? 'https://t.me/' . $to . '?text=' . rawurlencode('/start ' . $code) : '';
}
