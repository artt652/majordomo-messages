<?php
/*
 * A Telegram account as the second channel of "Messages": MTProto through the telegram_mtproto module.
 *
 * The cycle of that module hands over a transport object and calls the functions below; everything else is the code of the
 * bot (messages_telegram.inc.php), its Bot API calls go to the transport. messages_telegram.CHANNEL: '' - bot, 'account'.
 * Differences from the bot: no buttons (/chat is a numbered list), read marks of Telegram work in both directions.
 *
 * The transport: messagesCall($method, $params) - answer of messagesTelegramAnswer(), messagesDownload($file_id, $path) - bool.
 */

define('MESSAGES_ACCOUNT_API', 1);
define('MESSAGES_ACCOUNT_MAX_OUT', 2000 * 1024 * 1024);
define('MESSAGES_ACCOUNT_MAX_IN', 500 * 1024 * 1024);

// Set by the cycle of telegram_mtproto; null - the bot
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

// The column appears after dbInstall()
function messagesAccountReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW COLUMNS FROM messages_telegram LIKE 'CHANNEL'");
    }
    return $ready;
}

// Condition "users of the current channel"
function messagesTelegramOnChannel($alias = '')
{
    if (!messagesAccountReady()) {
        return (messagesTelegramChannel() == '') ? '1' : '0';
    }
    return ($alias != '' ? $alias . '.' : '') . "CHANNEL='" . messagesTelegramChannel() . "'";
}

// State of the account: array('installed', 'ready' - logged in as a user, 'running', 'name', 'username', 'phone')
function messagesAccountInfo()
{
    static $info = null;
    if ($info !== null) {
        return $info;
    }
    $info = array('installed' => 0, 'ready' => 0, 'running' => 0, 'name' => '', 'username' => '', 'phone' => '');
    if (!is_file(DIR_MODULES . 'telegram_mtproto/tgm_messages.inc.php') || !messagesAccountReady() || !SQLSelectOne("SHOW TABLES LIKE 'tgm_auth'")) {
        return $info;
    }
    $info['installed'] = 1;
    $row = SQLSelectOne("SELECT * FROM tgm_auth WHERE ID=1");
    if (!empty($row['ID']) && $row['STATE'] == 'logged_in' && !(int)$row['ME_IS_BOT']) {
        $run = (int)getGlobal('cycle_telegram_mtprotoRun');
        $info = array('installed' => 1, 'ready' => 1, 'running' => ($run && time() - $run < 90) ? 1 : 0, 'name' => (string)$row['ME_NAME'],
            'username' => (string)$row['ME_USERNAME'], 'phone' => preg_replace('/\D/', '', (string)$row['ME_PHONE']));
    }
    return $info;
}

function messagesAccountEnabled()
{
    if (messagesTelegramTransport()) {
        return true;
    }
    $info = messagesAccountInfo();
    return (bool)$info['ready'];
}

// Is there a working channel for this row of messages_telegram (without a row - at least one)
function messagesTelegramServes($row = null)
{
    if ($row === null) {
        return messagesTelegramEnabled() || messagesAccountEnabled();
    }
    return (isset($row['CHANNEL']) && $row['CHANNEL'] == 'account') ? messagesAccountEnabled() : messagesTelegramEnabled();
}

// --- Called by the cycle of telegram_mtproto ---

// Before the first call. The module may have been updated without reinstalling
function messagesAccountStart($transport)
{
    if (!messagesAccountReady()) {
        $module = new app_messages();
        $module->dbInstall('');
    }
    messagesTelegramTransport($transport);
}

// Does an incoming private message belong here: a linked user or a one-time code
function messagesAccountOwns($chat_id, $text = '')
{
    return preg_match('#^/start\s+[0-9a-f]{32}$#', trim($text))
        || SQLSelectOne("SELECT ID FROM messages_telegram WHERE CHAT_ID='" . DBSafe((string)$chat_id) . "' AND " . messagesTelegramOnChannel());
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
            foreach (SQLSelect("SELECT * FROM messages_telegram WHERE USER_ID>0 AND CHAT_ID!='' AND " . messagesTelegramOnChannel()) as $user) {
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
    $user = SQLSelectOne("SELECT * FROM messages_telegram WHERE CHAT_ID='" . DBSafe($chat_id) . "' AND " . messagesTelegramOnChannel());
    if (empty($user['ID'])) {
        return;
    }
    $rows = SQLSelect("SELECT p.CHAT, MAX(p.HISTORY_ID) AS LAST FROM messages_telegram_map p JOIN messages_history m ON m.ID=p.HISTORY_ID"
        . " WHERE p.USER_ID=" . (int)$user['USER_ID'] . " AND p.TG_ID<=" . (int)$last[$chat_id][0] . " AND m.TO_USER=" . (int)$user['USER_ID'] . " AND m.READ_AT=0 GROUP BY p.CHAT");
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
            . " AND HISTORY_ID=0 AND TARGET!='' AND TARGET NOT LIKE 'shout:%'");
        $max = !empty($row['ID']) ? messagesAccountSeen($chat_id, (int)$row['ID']) : 0;
    }
    if (!$max || $max <= $last) {
        return;
    }
    $rows = SQLSelect("SELECT TG_ID, TARGET FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID'] . " AND HISTORY_ID=0 AND TG_ID>$last AND TG_ID<=$max"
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
