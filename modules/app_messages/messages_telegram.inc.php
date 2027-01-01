<?php
/*
 * Telegram as a channel of "Messages": a built-in bot (Bot API over HTTPS, no library).
 *
 * Out: messages to a user (TO_USER) are queued in messages_telegram_queue and sent by scripts/cycle_app_messages.php
 *      (cycle is not running - by MINUTELY, once a minute).
 * In:  only the cycle (getUpdates). A reply goes to the chat of the original message, plain text - to the chat chosen
 *      with /chat, by default the MajorDoMo chat, i.e. it is a command to the house.
 * A Telegram account is bound to a user with a one-time code from the settings; strangers are ignored.
 *
 * The same code serves a Telegram account, see messages_account.inc.php.
 * messages_telegram: one row per user; USER_ID=0 - state of the bot (last error).
 */

define('MESSAGES_TELEGRAM_API', 'https://api.telegram.org');
define('MESSAGES_TELEGRAM_CODE_TTL', 900);
define('MESSAGES_TELEGRAM_MAX_OUT', 50 * 1024 * 1024);
define('MESSAGES_TELEGRAM_MAX_IN', 20 * 1024 * 1024);
define('MESSAGES_TELEGRAM_EXPIRE', 86400);
define('MESSAGES_TELEGRAM_SEEN', '👀');

function messagesTelegramConfig($reload = false)
{
    static $config = null;
    if ($config === null || $reload) {
        $rec = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='app_messages'");
        $data = !empty($rec['DATA']) ? @unserialize($rec['DATA']) : array();
        $get = function ($key) use ($data) {
            return (is_array($data) && isset($data[$key])) ? trim((string)$data[$key]) : '';
        };
        $config = array(
            'token' => $get('TELEGRAM_TOKEN'),
            'bot' => $get('TELEGRAM_BOT'),
            'api' => rtrim($get('TELEGRAM_API') != '' ? $get('TELEGRAM_API') : MESSAGES_TELEGRAM_API, '/'),
            'proxy_type' => $get('TELEGRAM_PROXY_TYPE'),
            'proxy' => $get('TELEGRAM_PROXY'),
            'proxy_auth' => $get('TELEGRAM_PROXY_AUTH'),
            'ip' => $get('TELEGRAM_IP'),
            'app' => $get('TELEGRAM_APP'),
        );
    }
    return $config;
}

function messagesTelegramEnabled()
{
    $config = messagesTelegramConfig();
    return $config['token'] != '' && function_exists('curl_init');
}

// --- Bot API ---

// Curl handle of a request; $config - other settings to check (admin form)
function messagesTelegramCurl($method, $params, $timeout, $config = null)
{
    $config = $config ? $config : messagesTelegramConfig();
    $ch = curl_init($config['api'] . '/bot' . $config['token'] . '/' . $method);
    foreach ($params as $k => $v) {
        if (is_array($v)) {
            $params[$k] = json_encode($v);
        } elseif (is_bool($v)) {
            $params[$k] = $v ? 'true' : 'false';
        }
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
    if (count($params)) {
        // multipart only when there is a file
        $files = array_filter($params, 'is_object');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, count($files) ? $params : http_build_query($params));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Expect:'));
    }
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    messagesTelegramProxy($ch, $config);
    return $ch;
}

function messagesTelegramProxy($ch, $config)
{
    if ($config['ip'] == '4' || $config['ip'] == '6') {
        curl_setopt($ch, CURLOPT_IPRESOLVE, ($config['ip'] == '4') ? CURL_IPRESOLVE_V4 : CURL_IPRESOLVE_V6);
    }
    if ($config['proxy_type'] == '' || $config['proxy'] == '') {
        return;
    }
    curl_setopt($ch, CURLOPT_PROXY, $config['proxy']);
    // socks5h: the name is resolved by the proxy
    curl_setopt($ch, CURLOPT_PROXYTYPE, ($config['proxy_type'] == 'http') ? CURLPROXY_HTTP : CURLPROXY_SOCKS5_HOSTNAME);
    if ($config['proxy_auth'] != '') {
        curl_setopt($ch, CURLOPT_PROXYUSERPWD, $config['proxy_auth']);
    }
}

// Answer: array('ok', 'result', 'error_code', 'description', 'retry_after'); error_code 0 - no connection.
// The token never gets into the text of an error
function messagesTelegramAnswer($body, $curl_error, $token)
{
    $data = json_decode((string)$body, true);
    if (!is_array($data) || !isset($data['ok'])) {
        $text = ($curl_error != '') ? $curl_error : 'unexpected answer';
        return array('ok' => false, 'error_code' => 0, 'description' => str_replace($token, '***', $text), 'retry_after' => 0);
    }
    return array(
        'ok' => !empty($data['ok']),
        'result' => isset($data['result']) ? $data['result'] : null,
        'error_code' => isset($data['error_code']) ? (int)$data['error_code'] : 0,
        'description' => isset($data['description']) ? (string)$data['description'] : '',
        'retry_after' => isset($data['parameters']['retry_after']) ? (int)$data['parameters']['retry_after'] : 0,
    );
}

// What is sent next comes without a sound: the chat is muted
function messagesTelegramQuiet($on = null)
{
    static $quiet = false;
    $quiet = ($on === null) ? $quiet : (bool)$on;
    return $quiet;
}

function messagesTelegramCall($method, $params = array(), $timeout = 20, $config = null)
{
    if (messagesTelegramQuiet() && strpos($method, 'send') === 0) {
        $params['disable_notification'] = true;
    }
    if (!$config && messagesTelegramTransport()) {
        return messagesTelegramTransport()->messagesCall($method, $params);
    }
    $config = $config ? $config : messagesTelegramConfig();
    $ch = messagesTelegramCurl($method, $params, $timeout, $config);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    return messagesTelegramAnswer($body, $error, $config['token']);
}

// getMe with the given settings. Broken IPv6 often accepts a connection and stays silent: with automatic choice
// IPv4 is tried too, and $config['ip'] becomes '4' if it helps
function messagesTelegramCheck(&$config)
{
    $me = messagesTelegramCall('getMe', array(), 12, $config);
    if (!$me['ok'] && !$me['error_code'] && $config['ip'] == '') {
        $v4 = array_merge($config, array('ip' => '4'));
        $retry = messagesTelegramCall('getMe', array(), 12, $v4);
        if ($retry['ok'] || $retry['error_code']) {
            $config = $v4;
            return $retry;
        }
    }
    return $me;
}

// Connection check for the settings page: the same getMe in several ways, from the web server's PHP.
// Rows: array('NAME', 'RESULT', 'DETAILS')
function messagesTelegramDiagnose()
{
    $config = messagesTelegramConfig();
    $direct = array_merge($config, array('proxy_type' => '', 'ip' => ''));
    $tests = array(
        'current settings' => array($config, array()),
        'direct, GET' => array($direct, array()),
        'direct, IPv4' => array(array_merge($direct, array('ip' => '4')), array()),
        'direct, IPv6' => array(array_merge($direct, array('ip' => '6')), array()),
        'direct, IPv4, HTTP/2' => array(array_merge($direct, array('ip' => '4')), array(CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_NONE)),
        'direct, IPv4, POST' => array(array_merge($direct, array('ip' => '4')), array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'a=1')),
        'direct, IPv4, environment proxy ignored' => array(array_merge($direct, array('ip' => '4')), array(CURLOPT_PROXY => '')),
    );
    $rows = array();
    foreach ($tests as $name => $test) {
        $ch = messagesTelegramCurl('getMe', array(), 6, $test[0]);
        curl_setopt_array($ch, $test[1]);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        if ($error == '' && curl_errno($ch)) {
            $error = curl_strerror(curl_errno($ch));
        }
        $answer = messagesTelegramAnswer($body, $error, $config['token']);
        $info = curl_getinfo($ch);
        $rows[] = array(
            'NAME' => $name,
            'RESULT' => $answer['ok'] ? 'OK' : ($answer['error_code'] ? $answer['error_code'] . ' ' : '') . $answer['description'],
            'DETAILS' => (isset($info['primary_ip']) ? $info['primary_ip'] : '') . sprintf(' connect %.2f, tls %.2f, first byte %.2f, total %.2f s',
                $info['connect_time'], isset($info['appconnect_time']) ? $info['appconnect_time'] : 0, $info['starttransfer_time'], $info['total_time']),
        );
    }
    $version = curl_version();
    $env = array();
    foreach (array('http_proxy', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY') as $name) {
        if (getenv($name)) {
            $env[] = $name;
        }
    }
    $rows[] = array('NAME' => 'PHP ' . PHP_VERSION . ' ' . PHP_SAPI, 'RESULT' => 'curl ' . $version['version'] . ', ' . $version['ssl_version'],
        'DETAILS' => count($env) ? 'environment: ' . implode(', ', $env) : '');
    return $rows;
}

// State of the bot for the settings page: '' - no error
function messagesTelegramState($error = null)
{
    $row = SQLSelectOne("SELECT * FROM messages_telegram WHERE USER_ID=0");
    if ($error === null) {
        return !empty($row['ID']) ? (string)$row['ERROR'] : '';
    }
    $error = mb_substr((string)$error, 0, 250, 'UTF-8');
    if (empty($row['ID'])) {
        $row = array('USER_ID' => 0, 'ERROR' => $error);
        SQLInsert('messages_telegram', $row);
    } elseif ($row['ERROR'] !== $error) {
        $row['ERROR'] = $error;
        SQLUpdate('messages_telegram', $row);
        if ($error != '') {
            DebMes('Telegram: ' . $error, 'app_messages');
        }
    }
    return $error;
}

// Username of the bot for links. The token may have been saved without a connection: then ask Telegram now
// (kept in the state row: the cycle must not write the module settings)
function messagesTelegramBot($ask = true, &$error = '')
{
    $config = messagesTelegramConfig();
    if ($config['bot'] != '') {
        return $config['bot'];
    }
    $row = SQLSelectOne("SELECT * FROM messages_telegram WHERE USER_ID=0");
    $id = strstr($config['token'], ':', true); // the saved name belongs to this bot
    if (!empty($row['NAME']) && strpos($row['NAME'], $id . ':') === 0) {
        return substr($row['NAME'], strlen($id) + 1);
    }
    if (!$ask || !messagesTelegramEnabled()) {
        return '';
    }
    $me = messagesTelegramCall('getMe', array(), 15);
    if (!$me['ok'] || empty($me['result']['username'])) {
        $error = $me['description'];
        return '';
    }
    messagesTelegramState(''); // creates the row
    SQLExec("UPDATE messages_telegram SET NAME='" . DBSafe($id . ':' . $me['result']['username']) . "' WHERE USER_ID=0");
    return $me['result']['username'];
}

// --- Users ---

function messagesTelegramUser($user_id)
{
    messagesAccountEnsure();
    $row = ((int)$user_id > 0) ? SQLSelectOne("SELECT * FROM messages_telegram WHERE USER_ID=" . (int)$user_id) : array();
    return !empty($row['ID']) ? $row : array();
}

// One-time code: the user opens https://t.me/<bot>?start=<code>
function messagesTelegramCode($user_id)
{
    $row = messagesTelegramUser($user_id);
    $code = substr(messagesTokenNew(), 0, 32);
    $fields = array('USER_ID' => (int)$user_id, 'CODE' => $code, 'CODE_EXPIRES' => time() + MESSAGES_TELEGRAM_CODE_TTL);
    if (empty($row['ID'])) {
        $fields += array('MODE' => 1, 'DELAY' => 5, 'VOICE' => 1);
        SQLInsert('messages_telegram', $fields);
    } else {
        $fields['ID'] = $row['ID'];
        SQLUpdate('messages_telegram', $fields);
    }
    return $code;
}

// $channel: '' - the bot, 'account'; null - everything
function messagesTelegramUnlink($user_id, $channel = null)
{
    $row = messagesTelegramUser($user_id);
    if (!count($row)) {
        return;
    }
    if ($channel !== 'account') {
        messagesMiniAppForget($row);
    }
    $other = ($channel === 'account') ? '' : 'account';
    if ($channel !== null && $row[messagesTelegramField($other)] != '') {
        messagesTelegramPrefer($row, $other);
        SQLExec("UPDATE messages_telegram SET " . messagesTelegramField($channel) . "='', ERROR=''" . ($channel == '' ? ", MENU='', SUMMARY_ID=0, SUMMARY=''" : '') . " WHERE ID=" . (int)$row['ID']);
        SQLExec("DELETE FROM messages_telegram_map WHERE USER_ID=" . (int)$user_id . " AND CHANNEL='" . DBSafe($channel) . "'");
        SQLExec("UPDATE messages_telegram_queue SET CHANNEL='' WHERE USER_ID=" . (int)$user_id . " AND REACTION=''");
        return;
    }
    SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID=" . (int)$user_id);
    SQLExec("DELETE FROM messages_telegram_map WHERE USER_ID=" . (int)$user_id);
    SQLExec("DELETE FROM messages_telegram WHERE USER_ID=" . (int)$user_id . " AND USER_ID>0");
}

// --- Chats of a user: the same as on the page. Key: house, all, room:ID, group:ID, user:ID, tid:ID (terminal), system ---

function messagesUserChats($user_id)
{
    $computer = (defined('SETTINGS_GENERAL_ALICE_NAME') && SETTINGS_GENERAL_ALICE_NAME != '') ? SETTINGS_GENERAL_ALICE_NAME
        : (defined('LANG_DEFAULT_COMPUTER_NAME') ? LANG_DEFAULT_COMPUTER_NAME : 'MajorDoMo');
    $chats = array('house' => array('type' => 'house', 'title' => $computer, 'members' => array()));
    $terminals = SQLSelect("SELECT ID, NAME, TITLE, LOCATION_ID FROM terminals ORDER BY TITLE");
    $names = array();
    foreach ($terminals as $t) {
        $names[$t['NAME']] = (int)$t['LOCATION_ID'];
    }
    $me = 'user:' . (int)$user_id;
    $users = array();
    foreach (SQLSelect("SELECT ID, NAME, USERNAME FROM users ORDER BY NAME") as $u) {
        $users['user:' . (int)$u['ID']] = ($u['NAME'] != '') ? $u['NAME'] : $u['USERNAME'];
    }
    $chats['everyone'] = array('type' => 'everyone', 'title' => messagesLang('MESSAGES_EVERYONE'), 'members' => array_merge(array_keys($names), array_keys($users)));
    $chats['all'] = array('type' => 'all', 'title' => messagesLang('MESSAGES_ALL'), 'members' => array_keys($names));
    foreach (messagesShoutRooms() as $id => $title) {
        $chats['shout:' . $id] = array('type' => 'shoutroom', 'title' => $title, 'members' => array());
    }
    foreach (SQLSelect("SELECT * FROM messages_groups ORDER BY TITLE") as $g) {
        $members = array_filter((array)json_decode((string)$g['MEMBERS'], true), function ($name) use ($names, $users) {
            return is_string($name) && (isset($names[$name]) || isset($users[$name]));
        });
        if (in_array($me, $members, true)) {
            $chats['group:' . (int)$g['ID']] = array('type' => 'group', 'title' => $g['TITLE'], 'members' => array_values($members));
        }
    }
    foreach (SQLSelect("SELECT ID, TITLE FROM locations ORDER BY PRIORITY DESC, TITLE") as $l) {
        $chats['room:' . (int)$l['ID']] = array('type' => 'room', 'title' => $l['TITLE'],
            'members' => array_merge(array_keys($names, (int)$l['ID'], true), array_keys($users)));
    }
    foreach ($users as $key => $title) {
        if ($key != $me) {
            $chats[$key] = array('type' => 'user', 'title' => $title, 'members' => array($key));
        }
    }
    foreach ($terminals as $t) {
        $chats['tid:' . (int)$t['ID']] = array('type' => 'term', 'title' => $t['TITLE'], 'members' => array($t['NAME']));
    }
    return $chats;
}

// Public rooms of the MajorDoMo chat: ID => title
function messagesShoutRooms()
{
    static $exists = null;
    if ($exists === null) {
        $exists = (bool)SQLSelectOne("SHOW TABLES LIKE 'shoutrooms'");
    }
    $rooms = array();
    if ($exists) {
        foreach (SQLSelect("SELECT ID, TITLE FROM shoutrooms WHERE IS_PUBLIC=1 ORDER BY PRIORITY DESC, TITLE") as $row) {
            $rooms[(int)$row['ID']] = $row['TITLE'];
        }
    }
    return $rooms;
}

// Chat of a message for its recipient
function messagesTelegramChatKey($row)
{
    if ($row['CHAT'] != '') {
        return $row['CHAT'];
    }
    return (int)$row['FROM_USER'] ? 'user:' . (int)$row['FROM_USER'] : ((int)$row['FROM_ID'] ? 'tid:' . (int)$row['FROM_ID'] : 'system');
}

// Incoming messages of the user in the chat up to $max_id are read (and delivered): only those the bot has sent -
// the others (sending is delayed, notice only) have not been seen in Telegram. $how is for the log
function messagesTelegramRead($user_id, $key, $max_id, $how)
{
    if (preg_match('/^user:(\d+)$/', $key, $m)) {
        $cond = "CHAT='' AND FROM_USER=" . (int)$m[1];
    } elseif (preg_match('/^tid:(\d+)$/', $key, $m)) {
        $cond = "CHAT='' AND FROM_USER=0 AND FROM_ID=" . (int)$m[1];
    } elseif ($key == 'system') {
        $cond = "CHAT='' AND FROM_USER=0 AND FROM_ID=0";
    } else {
        $cond = "CHAT='" . DBSafe($key) . "'";
    }
    $rows = SQLSelect("SELECT m.ID, m.FROM_USER, m.FROM_NAME, t.NAME AS FROM_NOW FROM messages_history m LEFT JOIN terminals t ON t.ID=m.FROM_ID"
        . " WHERE m.TO_USER=" . (int)$user_id . " AND m.READ_AT=0 AND m.ID<=" . (int)$max_id
        . " AND m.ID IN (SELECT HISTORY_ID FROM messages_telegram_map WHERE HISTORY_ID>0 AND USER_ID=" . (int)$user_id . ") AND "
        . preg_replace('/\b(CHAT|FROM_USER|FROM_ID)=/', 'm.$1=', $cond));
    if (!count($rows)) {
        return 0;
    }
    $ids = array();
    $senders = array();
    foreach ($rows as $row) {
        $ids[] = (int)$row['ID'];
        $senders[] = (int)$row['FROM_USER'] ? 'user:' . (int)$row['FROM_USER'] : ($row['FROM_NOW'] != '' ? $row['FROM_NOW'] : $row['FROM_NAME']);
    }
    if (messagesMiniAppReady()) {
        // read in Telegram: the copies stay there
        SQLExec("UPDATE messages_telegram_map SET DONE=1 WHERE USER_ID=" . (int)$user_id . " AND HISTORY_ID IN (" . implode(',', $ids) . ")");
    }
    $now = time();
    SQLExec("UPDATE messages_history SET READ_AT=$now, DELIVERED=IF(DELIVERED=0, $now, DELIVERED) WHERE ID IN (" . implode(',', $ids) . ")");
    DebMes('read by user:' . (int)$user_id . " in Telegram ($how), chat $key: #" . implode(', #', $ids), 'app_messages');
    messagesTelegramSeen($ids);
    messagesNotify('user:' . (int)$user_id, $senders);
    messagesUnreadUpdate();
    return count($ids);
}

// --- Outgoing queue ---

// Called by messagesSend() for every user recipient. $channel: '' - the preferred one, 'bot' or 'account' - where the user asked
function messagesTelegramQueue($user_id, $history_id, $text = '', $channel = '')
{
    $row = messagesTelegramUser($user_id);
    if (empty($row['CHAT_ID']) || !messagesTelegramServes($row) || (((int)$row['MODE'] == 0 || (int)$row['MODE'] == 3) && $history_id)) {
        return;
    }
    $delay = ($history_id && (int)$row['MODE'] == 2) ? max(1, (int)$row['DELAY']) * 60 : 0;
    $rec = array('USER_ID' => (int)$user_id, 'HISTORY_ID' => (int)$history_id, 'MESSAGE' => ($text != '') ? json_encode($text) : '',
        'RUN_AT' => time() + $delay, 'ADDED' => time(), 'CHANNEL' => $channel);
    SQLInsert('messages_telegram_queue', $rec);
}

// The columns for the rooms appear after dbInstall()
function messagesTelegramRoomsReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW COLUMNS FROM messages_telegram_queue LIKE 'SHOUT_ID'");
    }
    return $ready;
}

function messagesTelegramLastShout()
{
    $row = SQLSelectOne("SELECT MAX(ID) AS ID FROM shouts");
    return !empty($row['ID']) ? (int)$row['ID'] : 0;
}

// The core does not report new room messages: queue those that appeared after messages_telegram.SHOUT_ID.
// Called under the lock of messagesTelegramProcess()
function messagesTelegramRoomsQueue($user_ids)
{
    static $checked = 0;
    if (time() - $checked < 3 || !messagesTelegramRoomsReady()) {
        return;
    }
    $checked = time();
    $users = count($user_ids) ? SQLSelect("SELECT ID, USER_ID, CHAT_ID, MODE, SHOUT_ID FROM messages_telegram WHERE ROOMS=1 AND USER_ID IN (" . implode(',', $user_ids) . ")") : array();
    if (!count($users)) {
        return;
    }
    $last = messagesTelegramLastShout();
    $rooms = array_keys(messagesShoutRooms());
    foreach ($users as $user) {
        if ((int)$user['SHOUT_ID'] == $last) {
            continue;
        }
        if ($user['CHAT_ID'] != '' && (int)$user['MODE'] && count($rooms)) {
            $rows = SQLSelect("SELECT ID FROM shouts WHERE ID>" . (int)$user['SHOUT_ID'] . " AND ID<=$last AND ROOM_ID IN (" . implode(',', $rooms) . ")"
                . " AND MEMBER_ID!=" . (int)$user['USER_ID'] . " AND ADDED>='" . date('Y-m-d H:i:s', time() - MESSAGES_TELEGRAM_EXPIRE) . "' ORDER BY ID");
            foreach ($rows as $row) {
                $rec = array('USER_ID' => (int)$user['USER_ID'], 'HISTORY_ID' => 0, 'SHOUT_ID' => (int)$row['ID'], 'MESSAGE' => '', 'RUN_AT' => time(), 'ADDED' => time());
                SQLInsert('messages_telegram_queue', $rec);
            }
        }
        SQLExec("UPDATE messages_telegram SET SHOUT_ID=$last WHERE ID=" . (int)$user['ID']);
    }
}

// Which rows of the queue belong to the current channel: SQL condition; $mine - users whose messages go through it now
function messagesTelegramMine(&$mine)
{
    $channel = messagesTelegramChannel();
    $healthy = messagesAccountHealthy();
    $mine = $instead = array();
    foreach (SQLSelect("SELECT USER_ID, CHANNEL, BOT_CHAT, ACCOUNT_CHAT FROM messages_telegram WHERE USER_ID>0 AND CHAT_ID!=''") as $user) {
        if (messagesTelegramRoute($user, $healthy) == $channel) {
            $mine[] = (int)$user['USER_ID'];
        }
        if ($channel == '' && messagesTelegramRoute(array('CHANNEL' => 'account') + $user, $healthy) == '') {
            $instead[] = (int)$user['USER_ID']; // the bot answers for the account
        }
    }
    $list = count($mine) ? implode(',', $mine) : '0';
    if (count($instead)) {
        // what the account could not send does not wait for its next attempt
        SQLExec("UPDATE messages_telegram_queue SET TRIES=0, RUN_AT=" . time() . " WHERE TRIES>0 AND CLAIM<=" . time() . " AND RUN_AT>" . time() . " AND LAST='account' AND REACTION='' AND USER_ID IN (" . implode(',', $instead) . ")");
    }
    return "((q.CHANNEL='' AND q.USER_ID IN ($list))" . ($channel == 'account' ? ($healthy ? " OR q.CHANNEL='account'" : " OR (q.CHANNEL='account' AND (q.REACTION!='' OR t.BOT_CHAT=''))")
        : " OR q.CHANNEL='bot'" . (count($instead) ? " OR (q.CHANNEL='account' AND q.REACTION='' AND q.USER_ID IN (" . implode(',', $instead) . "))" : '')) . ')';
}

// While a row is claimed the other channel does not touch it: a message must not be sent twice
function messagesTelegramClaim($row)
{
    $size = 0;
    $item = (int)$row['HISTORY_ID'] ? SQLSelectOne("SELECT IMAGE, SOUND, VIDEO, FILE FROM messages_history WHERE ID=" . (int)$row['HISTORY_ID']) : array();
    foreach ((array)$item as $path) {
        $size += ($path != '' && !preg_match('#^https?://#i', $path)) ? (int)@filesize(ROOT . $path) : 0;
    }
    $until = time() + messagesTelegramTimeout($size) * 2 + 60;
    SQLExec("UPDATE messages_telegram_queue SET CLAIM=$until, LAST='" . (messagesTelegramChannel() == 'account' ? 'account' : 'bot') . "' WHERE ID=" . (int)$row['ID'] . " AND CLAIM<=" . time());
    $done = SQLSelectOne("SELECT ROW_COUNT() AS N");
    return (int)$done['N'] > 0;
}

// Seconds for sending: slow uploads of about 100 KB/s fit
function messagesTelegramTimeout($size)
{
    return 60 + (int)ceil($size / 100000);
}

// Send what is due. One worker of a channel at a time (cycle or MINUTELY)
function messagesTelegramProcess($limit = 20)
{
    messagesAccountEnsure();
    $name = 'app_messages_telegram' . messagesTelegramChannel();
    $lock = SQLSelectOne("SELECT GET_LOCK('$name', 0) AS OK");
    if (empty($lock['OK'])) {
        return;
    }
    static $pause = 0;
    $mine = array();
    $where = messagesTelegramMine($mine);
    messagesTelegramRoomsQueue($mine);
    $stopped = array();
    $rows = ($pause > time()) ? array() : SQLSelect("SELECT q.* FROM messages_telegram_queue q JOIN messages_telegram t ON t.USER_ID=q.USER_ID"
        . " WHERE q.RUN_AT<=" . time() . " AND q.CLAIM<=" . time() . " AND $where ORDER BY q.ID LIMIT " . (int)$limit);
    foreach ($rows as $row) {
        $uid = (int)$row['USER_ID'];
        // keep the order: a failed message holds the next ones of the same user
        if (!isset($stopped[$uid])) {
            $earlier = SQLSelectOne("SELECT ID FROM messages_telegram_queue WHERE USER_ID=$uid AND ID<" . (int)$row['ID'] . " AND ((TRIES>0 AND RUN_AT>" . time() . ") OR CLAIM>" . time() . ") LIMIT 1");
            $stopped[$uid] = !empty($earlier['ID']);
        }
        if ($stopped[$uid]) {
            continue;
        }
        if (!messagesTelegramClaim($row)) {
            $stopped[$uid] = true;
            continue;
        }
        $user = messagesTelegramUser($uid);
        $user['CHAT_ID'] = isset($user['ID']) ? $user[messagesTelegramField()] : '';
        messagesTelegramQuiet(messagesTelegramMuted($user, $row));
        $res = ($user['CHAT_ID'] != '') ? messagesTelegramDeliver($user, $row) : array('ok' => true);
        messagesTelegramQuiet(false);
        if (!$res['ok']) {
            SQLExec("UPDATE messages_telegram_queue SET CLAIM=0 WHERE ID=" . (int)$row['ID']);
        }
        if ($res['ok']) {
            SQLExec("DELETE FROM messages_telegram_queue WHERE ID=" . (int)$row['ID']);
            continue;
        }
        if ($res['error_code'] == 429) {
            $pause = time() + max(1, $res['retry_after']);
            break;
        }
        if ($res['error_code'] == 403) {
            messagesTelegramBlocked($uid, messagesTelegramChannel(), $res['description']);
            $stopped[$uid] = true;
            continue;
        }
        $temporary = $res['error_code'] == 0 || $res['error_code'] >= 500 || $res['error_code'] == 401 || $res['error_code'] == 404;
        DebMes('Telegram: message #' . (int)$row['HISTORY_ID'] . ' to user:' . $uid . ' not sent: ' . $res['error_code'] . ' ' . $res['description'], 'app_messages');
        if (!$temporary || (int)$row['ADDED'] < time() - MESSAGES_TELEGRAM_EXPIRE) {
            SQLExec("DELETE FROM messages_telegram_queue WHERE ID=" . (int)$row['ID']);
            continue;
        }
        $wait = min(600, 5 * pow(2, min(10, (int)$row['TRIES'])));
        SQLExec("UPDATE messages_telegram_queue SET TRIES=TRIES+1, RUN_AT=" . (time() + $wait) . " WHERE ID=" . (int)$row['ID']);
        $stopped[$uid] = true;
        if ($res['error_code'] == 0) {
            if (messagesTelegramChannel() == '') {
                messagesTelegramState($res['description']);
            }
            break; // no connection: the rest would wait for the timeout too
        }
    }
    SQLSelectOne("SELECT RELEASE_LOCK('$name') AS OK");
}

function messagesTelegramEscape($text)
{
    return htmlspecialchars((string)$text, ENT_NOQUOTES, 'UTF-8');
}

// A queue row of a chat where the user has turned the notifications off: it is sent without a sound
function messagesTelegramMuted($user, $item)
{
    $mutes = messagesMutes('user:' . (int)$user['USER_ID']);
    if (!count($mutes)) {
        return false;
    }
    if (!empty($item['SHOUT_ID'])) {
        $row = SQLSelectOne("SELECT ROOM_ID FROM shouts WHERE ID=" . (int)$item['SHOUT_ID']);
        return !empty($row) && in_array((int)$row['ROOM_ID'] ? 'shout:' . (int)$row['ROOM_ID'] : 'house', $mutes, true);
    }
    $row = (int)$item['HISTORY_ID'] ? SQLSelectOne("SELECT CHAT, FROM_USER, FROM_ID FROM messages_history WHERE ID=" . (int)$item['HISTORY_ID']) : array();
    return !empty($row) && in_array(messagesRowChat($row), $mutes, true);
}

// Send one queue row. A message already read, hidden or deleted is not sent
function messagesTelegramDeliver($user, $item)
{
    $uid = (int)$user['USER_ID'];
    if (!empty($item['REACTION'])) {
        return messagesTelegramDeliverReaction($user, $item['REACTION']);
    }
    if (!empty($item['SHOUT_ID'])) {
        return messagesTelegramDeliverShout($user, (int)$item['SHOUT_ID']);
    }
    if (!(int)$item['HISTORY_ID']) {
        $text = json_decode((string)$item['MESSAGE'], true);
        return messagesTelegramText($user, 0, 'house', '', is_string($text) ? $text : '', null);
    }
    $row = SQLSelectOne("SELECT * FROM messages_history WHERE ID=" . (int)$item['HISTORY_ID'] . " AND TO_USER=$uid");
    if (empty($row['ID']) || (int)$row['READ_AT'] || (int)$row['HIDE_TO'] || (int)$user['MODE'] == 3) {
        return array('ok' => true);
    }
    $chats = messagesUserChats($uid);
    $key = messagesTelegramChatKey($row);
    // sender · chat
    if ((int)$row['FROM_USER']) {
        $from = SQLSelectOne("SELECT NAME, USERNAME FROM users WHERE ID=" . (int)$row['FROM_USER']);
        $sender = !empty($from['NAME']) ? $from['NAME'] : (!empty($from['USERNAME']) ? $from['USERNAME'] : $row['FROM_NAME']);
    } else {
        $sender = isset($chats['tid:' . (int)$row['FROM_ID']]) ? $chats['tid:' . (int)$row['FROM_ID']]['title'] : $row['FROM_NAME'];
    }
    $title = array_filter(array($sender, ($row['CHAT'] != '' && isset($chats[$key])) ? $chats[$key]['title'] : ''));
    $header = count($title) ? implode(' · ', $title) : messagesLang('MESSAGES_SYSTEM_CHAT');
    if ($row['FORWARDED'] != '') {
        $header .= "\n" . str_replace('%s', $row['FORWARDED'], messagesLang('MESSAGES_TG_FORWARDED'));
    }
    $text = json_decode((string)$row['MESSAGE'], true);
    $text = is_string($text) ? $text : '';
    $music = messagesMusicDecode(isset($row['MUSIC']) ? $row['MUSIC'] : '');
    if (!empty($music)) {
        $text = trim('🎵 ' . messagesMusicTitle($music) . "\n" . messagesMusicPage($music) . "\n" . $text);
    }
    $button = array('inline_keyboard' => array(array(array('text' => '✓ ' . messagesLang('MESSAGES_TG_READ'), 'callback_data' => 'r:' . (int)$row['ID']))));

    if (messagesIsSticker($row['IMAGE'])) {
        $res = messagesTelegramSticker($user, (int)$row['ID'], $key, $row['IMAGE'], $header, $button);
        if ($res['ok']) {
            messagesDelivered((int)$row['ID']);
        }
        return $res;
    }
    $media = array();
    foreach (array('IMAGE' => 'photo', 'SOUND' => 'audio', 'VIDEO' => 'video', 'FILE' => 'document') as $field => $type) {
        if ($row[$field] != '') {
            $media[] = array($type, $row[$field]);
        }
    }
    // the caption is limited to 1024 characters: a long text goes as a separate message
    $caption_ok = mb_strlen($header . $text, 'UTF-8') <= 900;
    $res = array('ok' => true);
    foreach ($media as $i => $m) {
        $last = $i == count($media) - 1 && ($caption_ok || $text == '');
        $caption = '<b>' . messagesTelegramEscape($header) . '</b>' . (($i == 0 && $caption_ok && $text != '') ? "\n" . messagesTelegramEscape($text) : '');
        $res = messagesTelegramMedia($user, (int)$row['ID'], $key, $m[0], $m[1], $row['FILE_NAME'], $caption, $last ? $button : null);
        // a retry sends everything again: only the first part decides
        if (!$res['ok'] && $i == 0) {
            return $res;
        }
    }
    if (!count($media) || (!$caption_ok && $text != '')) {
        $res = messagesTelegramText($user, (int)$row['ID'], $key, count($media) ? '' : $header, $text, $button);
        if (!$res['ok'] && !count($media)) {
            return $res;
        }
    }
    messagesDelivered((int)$row['ID']);
    return array('ok' => true);
}

// Someone reacted: show it on the copies of the message that other users have in Telegram
function messagesTelegramReactionQueue($target, $who)
{
    if (!messagesTelegramServes()) {
        return;
    }
    messagesAccountEnsure();
    foreach (SQLSelect("SELECT DISTINCT p.USER_ID, p.CHANNEL FROM messages_telegram_map p JOIN messages_telegram t ON t.USER_ID=p.USER_ID"
        . " WHERE p.TARGET='" . DBSafe($target) . "' AND t.CHAT_ID!='' AND t.MODE>0") as $row) {
        if ($who === 'user:' . (int)$row['USER_ID']) {
            continue;
        }
        messagesTelegramReactionAdd($row['USER_ID'], $target, $row['CHANNEL']);
    }
}

// Messages $ids have just been read: the author who wrote to the bot gets a reaction there (an account has real read marks)
function messagesTelegramSeen($ids)
{
    if (!messagesTelegramEnabled() || !messagesReactionsReady() || !count($ids)) {
        return;
    }
    messagesAccountEnsure();
    $ids = implode(',', array_map('intval', $ids));
    foreach (SQLSelect("SELECT DISTINCT m.SEND_ID, m.FROM_USER FROM messages_history m JOIN messages_telegram_map p ON p.TARGET=m.SEND_ID AND p.USER_ID=m.FROM_USER AND p.CHANNEL=''"
        . " JOIN messages_telegram t ON t.USER_ID=m.FROM_USER WHERE m.ID IN ($ids) AND m.SEND_ID!='' AND m.FROM_USER>0 AND t.CHAT_ID!='' AND t.BOT_CHAT!='' AND NOT (t.MODE=0 AND t.ERROR!='')") as $row) {
        // in a group the first reader is enough
        if (!SQLSelectOne("SELECT ID FROM messages_history WHERE SEND_ID='" . DBSafe($row['SEND_ID']) . "' AND READ_AT>0 AND ID NOT IN ($ids) LIMIT 1")) {
            messagesTelegramReactionAdd($row['FROM_USER'], $row['SEND_ID'], '');
        }
    }
}

// $channel - where the copy of the message is
function messagesTelegramReactionAdd($user_id, $target, $channel)
{
    $channel = ($channel == 'account') ? 'account' : 'bot';
    SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID=" . (int)$user_id . " AND REACTION='" . DBSafe($target) . "' AND CHANNEL='$channel' AND CLAIM<=" . time());
    $rec = array('USER_ID' => (int)$user_id, 'HISTORY_ID' => 0, 'REACTION' => $target, 'MESSAGE' => '', 'RUN_AT' => time(), 'ADDED' => time(), 'CHANNEL' => $channel);
    SQLInsert('messages_telegram_queue', $rec);
}

// The bot has one reaction per message: the latest of the other people, without them - a mark that the own message has been read
function messagesTelegramDeliverReaction($user, $target)
{
    $map = SQLSelectOne("SELECT TG_ID FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID'] . " AND TARGET='" . DBSafe($target) . "' AND CHANNEL='" . messagesTelegramChannel() . "' ORDER BY ID LIMIT 1");
    if (empty($map['TG_ID'])) {
        return array('ok' => true);
    }
    $row = SQLSelectOne("SELECT EMOJI FROM messages_reactions WHERE TARGET='" . DBSafe($target) . "' AND WHO!='user:" . (int)$user['USER_ID'] . "' ORDER BY ADDED DESC, ID DESC LIMIT 1");
    $emoji = !empty($row['EMOJI']) ? json_decode($row['EMOJI'], true) : '';
    if (!$emoji && messagesTelegramChannel() == '' && SQLSelectOne("SELECT ID FROM messages_history WHERE SEND_ID='" . DBSafe($target) . "' AND FROM_USER=" . (int)$user['USER_ID'] . " AND READ_AT>0 LIMIT 1")) {
        $emoji = MESSAGES_TELEGRAM_SEEN;
    }
    $res = messagesTelegramCall('setMessageReaction', array('chat_id' => $user['CHAT_ID'], 'message_id' => (int)$map['TG_ID'],
        'reaction' => $emoji ? array(array('type' => 'emoji', 'emoji' => $emoji)) : array()));
    // the message was deleted in Telegram or is too old
    return (!$res['ok'] && $res['error_code'] == 400) ? array('ok' => true) : $res;
}

// Message of a public room: text and photo, no read marks
function messagesTelegramDeliverShout($user, $id)
{
    $row = SQLSelectOne("SELECT s.*, u.NAME AS USER_NAME, u.USERNAME FROM shouts s LEFT JOIN users u ON u.ID=s.MEMBER_ID WHERE s.ID=" . (int)$id);
    $chats = messagesUserChats($user['USER_ID']);
    $key = !empty($row['ID']) ? 'shout:' . (int)$row['ROOM_ID'] : '';
    if (!isset($chats[$key])) {
        return array('ok' => true);
    }
    $text = html_entity_decode((string)$row['MESSAGE'], ENT_QUOTES, 'UTF-8');
    $author = ($row['USER_NAME'] != '') ? $row['USER_NAME'] : (($row['USERNAME'] != '') ? $row['USERNAME'] : $chats['house']['title']);
    $header = $author . ' · ' . $chats[$key]['title'];
    if ($row['IMAGE'] == '') {
        return ($text != '') ? messagesTelegramText($user, 'shout:' . (int)$id, $key, $header, $text, null) : array('ok' => true);
    }
    $image = (strpos($row['IMAGE'], ROOT) === 0) ? substr($row['IMAGE'], strlen(ROOT)) : $row['IMAGE'];
    if (messagesIsSticker($image)) {
        return messagesTelegramSticker($user, 'shout:' . (int)$id, $key, $image, $header, null);
    }
    $caption_ok = mb_strlen($header . $text, 'UTF-8') <= 900;
    $res = messagesTelegramMedia($user, 'shout:' . (int)$id, $key, 'photo', $image, '', '<b>' . messagesTelegramEscape($header) . '</b>'
        . (($caption_ok && $text != '') ? "\n" . messagesTelegramEscape($text) : ''), null);
    if ($res['ok'] && !$caption_ok) {
        messagesTelegramText($user, 'shout:' . (int)$id, $key, '', $text, null);
    }
    return $res;
}

// A sticker has no caption: the sender goes before it
function messagesTelegramSticker($user, $history_id, $key, $image, $header, $button)
{
    $title = messagesTelegramCall('sendMessage', array('chat_id' => $user['CHAT_ID'], 'text' => '<b>' . messagesTelegramEscape($header) . '</b>',
        'parse_mode' => 'HTML', 'disable_notification' => true));
    if (!$title['ok']) {
        return $title;
    }
    $params = array('chat_id' => $user['CHAT_ID']);
    if ($button) {
        $params['reply_markup'] = $button;
    }
    $row = messagesStickersReady() ? SQLSelectOne("SELECT FILE_ID FROM messages_stickers WHERE FILE='" . DBSafe(ltrim($image, '/')) . "'") : array();
    $res = !empty($row['FILE_ID']) ? messagesTelegramCall('sendSticker', $params + array('sticker' => $row['FILE_ID'])) : array('ok' => false, 'error_code' => 400);
    if (!$res['ok'] && $res['error_code'] == 400) {
        // removed from the sets or got by another bot
        $file = ROOT . ltrim($image, '/');
        if (!is_file($file)) {
            return array('ok' => true);
        }
        $res = messagesTelegramCall('sendSticker', $params + array('sticker' => new CURLFile($file)), 60);
        if (!$res['ok'] && $res['error_code'] == 400) {
            $res = messagesTelegramCall('sendPhoto', $params + array('photo' => new CURLFile($file)), 60);
        }
    }
    if (!$res['ok']) {
        // it will be sent again together with the title
        messagesTelegramCall('deleteMessage', array('chat_id' => $user['CHAT_ID'], 'message_id' => (int)$title['result']['message_id']));
        return $res;
    }
    messagesTelegramMap($user, $res, $key, $history_id); // first: reactions are set on it
    messagesTelegramMap($user, $title, $key, $history_id);
    return $res;
}

function messagesTelegramText($user, $history_id, $key, $header, $text, $button)
{
    $parts = array();
    do {
        $parts[] = mb_substr($text, 0, 3500, 'UTF-8');
        $text = mb_substr($text, 3500, null, 'UTF-8');
    } while ($text != '');
    $res = array('ok' => true);
    foreach ($parts as $i => $part) {
        $html = (($i == 0 && $header != '') ? '<b>' . messagesTelegramEscape($header) . "</b>\n" : '') . messagesTelegramEscape($part);
        $params = array('chat_id' => $user['CHAT_ID'], 'text' => $html, 'parse_mode' => 'HTML');
        if ($button && $i == count($parts) - 1) {
            $params['reply_markup'] = $button;
        }
        $res = messagesTelegramCall('sendMessage', $params);
        if (!$res['ok']) {
            return ($i == 0) ? $res : array('ok' => true);
        }
        messagesTelegramMap($user, $res, $key, $history_id);
    }
    return $res;
}

// Remember which chat a Telegram message belongs to: a reply to it goes there
// $target - what a reaction to it belongs to (messages_reactions.TARGET); $history_id can be shout:ID
function messagesTelegramMap($user, $res, $key, $history_id, $target = '')
{
    if (!empty($res['result']['message_id'])) {
        if ($target == '' && strpos((string)$history_id, 'shout:') === 0) {
            $target = $history_id;
            $history_id = 0;
        } elseif ($target == '' && (int)$history_id) {
            $row = SQLSelectOne("SELECT ID, SEND_ID FROM messages_history WHERE ID=" . (int)$history_id);
            $target = !empty($row['ID']) ? messagesReactionTarget($row) : '';
        }
        $rec = array('USER_ID' => (int)$user['USER_ID'], 'TG_ID' => (int)$res['result']['message_id'], 'CHAT' => $key, 'HISTORY_ID' => (int)$history_id, 'ADDED' => time());
        if (messagesReactionsReady()) {
            $rec['TARGET'] = $target;
        }
        $rec['CHANNEL'] = messagesTelegramChannel();
        SQLInsert('messages_telegram_map', $rec);
    }
}

function messagesTelegramMedia($user, $history_id, $key, $type, $path, $file_name, $caption, $button)
{
    $params = array('chat_id' => $user['CHAT_ID'], 'caption' => $caption, 'parse_mode' => 'HTML');
    if ($button) {
        $params['reply_markup'] = $button;
    }
    $ext = strtolower(pathinfo((string)parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION));
    $temp = '';
    if (preg_match('/^https?:/i', $path)) {
        $file = $path; // Telegram downloads it itself
        $local = '';
    } else {
        $local = realpath(ROOT . ltrim($path, '/'));
        $root = realpath(ROOT);
        if (!$local || strpos($local, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($local) || !in_array($ext, messagesFileExt('file'), true)) {
            unset($params['caption']);
            $params['text'] = $caption . "\n" . messagesTelegramEscape(messagesLang('MESSAGES_TG_NO_FILE'));
            $res = messagesTelegramCall('sendMessage', $params);
            messagesTelegramMap($user, $res, $key, $history_id);
            return $res;
        }
        if (filesize($local) > (messagesTelegramTransport() ? MESSAGES_ACCOUNT_MAX_OUT : MESSAGES_TELEGRAM_MAX_OUT)) {
            unset($params['caption']);
            $params['text'] = $caption . "\n" . messagesTelegramEscape(messagesLang('MESSAGES_TG_TOO_BIG'));
            $res = messagesTelegramCall('sendMessage', $params);
            messagesTelegramMap($user, $res, $key, $history_id);
            return $res;
        }
        // browsers record voice as Opus in WebM, Telegram plays only OGG: repack without recoding
        if ($type == 'audio' && $ext == 'webm') {
            $temp = $local . '.tg.ogg';
            $seconds = messagesOpusOgg($local, $temp);
            if (!$seconds && function_exists('exec')) {
                @exec(messagesReaderFfmpeg() . ' -y -v error -i ' . escapeshellarg($local) . ' -vn -c:a libopus -b:a 32k ' . escapeshellarg($temp) . ' 2>&1', $output, $code);
            }
            if (is_file($temp) && filesize($temp) > 0) {
                $local = $temp;
                $ext = 'ogg';
                if ($seconds) {
                    $params['duration'] = $seconds;
                }
            } else {
                DebMes('Telegram: the voice stays in WebM: ' . basename($local), 'app_messages');
            }
        }
        $name = ($type == 'document' && $file_name != '') ? $file_name : str_replace('.webm.tg.ogg', '.ogg', basename($local));
        $file = new CURLFile($local, '', $name);
    }
    if ($type == 'audio') {
        $type = in_array($ext, array('ogg', 'oga', 'opus'), true) ? 'voice' : (in_array($ext, array('mp3', 'm4a'), true) ? 'audio' : 'document');
    } elseif ($type == 'video' && !in_array($ext, array('mp4', 'm4v', 'mov'), true)) {
        $type = 'document';
    }
    $res = messagesTelegramCall('send' . ucfirst($type), $params + array($type => $file), 300);
    if (!$res['ok'] && $res['error_code'] == 400 && $type != 'document' && $local != '') {
        // too large for a photo, unusual codec: as a file
        $res = messagesTelegramCall('sendDocument', $params + array('document' => $file), 300);
    }
    if ($temp != '' && is_file($temp)) {
        @unlink($temp);
    }
    if ($res['ok']) {
        messagesTelegramMap($user, $res, $key, $history_id);
    }
    return $res;
}

// Answer of the house (SAYREPLY) to a command that came from Telegram
function messagesTelegramHouseReply($details)
{
    $message = isset($details['message']) ? trim(html_entity_decode(strip_tags((string)$details['message']), ENT_QUOTES, 'UTF-8')) : '';
    // terminalN: the command came from that terminal
    if ($message == '' || preg_match('/^terminal\d+$/', isset($details['source']) ? (string)$details['source'] : '')) {
        return;
    }
    $request = isset($details['replyto']) ? trim(html_entity_decode((string)$details['replyto'], ENT_QUOTES, 'UTF-8')) : '';
    messagesAccountEnsure();
    foreach (SQLSelect("SELECT * FROM messages_telegram WHERE USER_ID>0 AND CHAT_ID!='' AND COMMAND_AT>=" . (time() - 30) . " ORDER BY COMMAND_AT DESC") as $row) {
        $command = (string)json_decode((string)$row['COMMAND'], true);
        if ($request != '' ? (mb_stripos($command, $request, 0, 'UTF-8') !== false) : ((int)$row['COMMAND_AT'] >= time() - 15)) {
            messagesTelegramQueue($row['USER_ID'], 0, $message, ($row['COMMAND_CHANNEL'] == 'account') ? 'account' : 'bot');
            return;
        }
    }
}

// --- Incoming updates (cycle only) ---

function messagesTelegramUpdate($update)
{
    if (isset($update['callback_query'])) {
        messagesTelegramCallback($update['callback_query']);
        return;
    }
    if (isset($update['message_reaction'])) {
        messagesTelegramReaction($update['message_reaction']);
        return;
    }
    $message = isset($update['message']) ? $update['message'] : array();
    // private chats with the bot only
    if (empty($message['chat']['id']) || !isset($message['chat']['type']) || $message['chat']['type'] != 'private') {
        return;
    }
    $chat_id = (string)$message['chat']['id'];
    $text = isset($message['text']) ? trim((string)$message['text']) : (isset($message['caption']) ? trim((string)$message['caption']) : '');
    if (preg_match('#^/start(?:\s+([0-9a-f]{32}))?$#', $text, $m)) {
        messagesTelegramStart($chat_id, isset($m[1]) ? $m[1] : '', $message);
        return;
    }
    $user = messagesTelegramByChat($chat_id);
    if (empty($user['ID'])) {
        return;
    }
    if ($text == '/unlink') {
        messagesTelegramUnlink($user['USER_ID'], messagesTelegramChannel());
        messagesTelegramCall('sendMessage', array('chat_id' => $chat_id, 'text' => messagesLang('MESSAGES_TG_UNLINKED')));
        return;
    }
    $chats = messagesUserChats($user['USER_ID']);
    if (preg_match('#^/chat\s+(.+)$#us', $text, $m)) {
        // number in the list or the title
        $keys = array_keys($chats);
        $found = (ctype_digit($m[1]) && isset($keys[(int)$m[1] - 1])) ? $keys[(int)$m[1] - 1] : '';
        foreach ($chats as $k => $chat) {
            if ($found == '' && mb_strtolower($chat['title'], 'UTF-8') == mb_strtolower(trim($m[1]), 'UTF-8')) {
                $found = $k;
            }
        }
        if ($found == '') {
            messagesTelegramFail($message, 'MESSAGES_TG_CHAT_UNKNOWN');
            return;
        }
        SQLExec("UPDATE messages_telegram SET CURRENT_CHAT='" . DBSafe($found) . "' WHERE ID=" . (int)$user['ID']);
        messagesTelegramCall('sendMessage', array('chat_id' => $chat_id, 'text' => str_replace('%s', $chats[$found]['title'],
            messagesLang(($found == 'house') ? 'MESSAGES_TG_NOW_HOUSE' : 'MESSAGES_TG_NOW'))));
        return;
    }
    if ($text == '/chat' || $text == '/help') {
        messagesTelegramMenu($user, $chats, $text == '/help');
        return;
    }

    // reply: chat of the original message
    $key = isset($chats[$user['CURRENT_CHAT']]) ? $user['CURRENT_CHAT'] : 'house';
    if (!empty($message['reply_to_message']['message_id'])) {
        $map = SQLSelectOne("SELECT * FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID'] . " AND TG_ID=" . (int)$message['reply_to_message']['message_id']
            . " AND CHANNEL='" . messagesTelegramChannel() . "' ORDER BY ID DESC");
        if (empty($map['ID'])) {
            messagesTelegramFail($message, 'MESSAGES_TG_NO_ORIGINAL');
            return;
        }
        $key = $map['CHAT'];
        if ((int)$map['HISTORY_ID']) {
            messagesTelegramRead($user['USER_ID'], $key, $map['HISTORY_ID'], 'reply');
        }
    }
    if (!isset($chats[$key])) {
        messagesTelegramFail($message, ($key == 'system') ? 'MESSAGES_TG_READONLY' : 'MESSAGES_TG_NO_CHAT');
        return;
    }
    $chat = $chats[$key];

    $error = '';
    $media = messagesTelegramDownload($message, $error);
    if ($error != '') {
        messagesTelegramFail($message, $error);
        return;
    }
    if (isset($message['location'])) {
        $text = trim($text . ' https://www.openstreetmap.org/?mlat=' . (float)$message['location']['latitude'] . '&mlon=' . (float)$message['location']['longitude']);
    } elseif (isset($message['sticker'])) {
        $text = isset($message['sticker']['emoji']) ? (string)$message['sticker']['emoji'] : '';
        $sticker = messagesStickerReceived($message['sticker']);
        if (count($sticker)) {
            $media = array('image' => $sticker['image']);
        }
    }
    if ($text == '' && !count($media)) {
        messagesTelegramFail($message, 'MESSAGES_TG_UNSUPPORTED');
        return;
    }

    if ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
        if (count(array_diff_key($media, array('image' => 1)))) {
            messagesTelegramFail($message, 'MESSAGES_TG_HOUSE_TEXT');
            return;
        }
        $clean = isset($media['image']) && messagesIsSticker($media['image']) ? '' : messagesShoutText(htmlspecialchars($text));
        if (count($media) || $chat['type'] == 'shoutroom') {
            // a photo and a message in a room are not commands
            $shout = array('MESSAGE' => $clean, 'IMAGE' => isset($media['image']) ? $media['image'] : '', 'ADDED' => date('Y-m-d H:i:s'),
                'ROOM_ID' => ($chat['type'] == 'house') ? 0 : (int)substr($key, 6),
                'MEMBER_ID' => (int)$user['USER_ID'], 'SOURCE' => 'terminal');
            $shout['ID'] = SQLInsert('shouts', $shout);
            messagesTelegramMap($user, array('result' => $message), $key, 'shout:' . (int)$shout['ID']);
        } else {
            SQLExec("UPDATE messages_telegram SET COMMAND='" . DBSafe(json_encode($text)) . "', COMMAND_AT=" . time() . ", COMMAND_CHANNEL='" . messagesTelegramChannel() . "' WHERE ID=" . (int)$user['ID']);
            say($clean, 0, (int)$user['USER_ID'], 'terminal');
            $shout = SQLSelectOne("SELECT ID FROM shouts WHERE ROOM_ID=0 AND MEMBER_ID=" . (int)$user['USER_ID'] . " ORDER BY ID DESC LIMIT 1");
            if (!empty($shout['ID'])) {
                messagesTelegramMap($user, array('result' => $message), $key, 'shout:' . (int)$shout['ID']);
            }
        }
        return;
    }
    $send_id = md5(uniqid('', true) . mt_rand());
    $options = $media + array('send_id' => $send_id, 'from_user' => (int)$user['USER_ID'], 'voice' => (bool)(int)$user['VOICE']);
    if ($chat['type'] != 'term' && $chat['type'] != 'user') {
        $options['chat'] = $key;
        $options['chat_title'] = $chat['title'];
    }
    $to = array_values(array_diff($chat['members'], array('user:' . (int)$user['USER_ID'])));
    if (!count($to) || !messagesSend($to, $text, $options)) {
        messagesTelegramFail($message, 'MESSAGES_TG_NOT_SENT');
        return;
    }
    // the own message can be replied to as well
    messagesTelegramMap($user, array('result' => $message), $key, 0, $send_id);
}

// The user changed the reaction to a message in Telegram
function messagesTelegramReaction($reaction)
{
    if (empty($reaction['chat']['id']) || !isset($reaction['chat']['type']) || $reaction['chat']['type'] != 'private' || empty($reaction['message_id'])) {
        return;
    }
    $user = messagesTelegramByChat($reaction['chat']['id']);
    if (empty($user['ID']) || !messagesReactionsReady()) {
        return;
    }
    $map = SQLSelectOne("SELECT * FROM messages_telegram_map WHERE USER_ID=" . (int)$user['USER_ID'] . " AND TG_ID=" . (int)$reaction['message_id'] . " AND CHANNEL='" . messagesTelegramChannel() . "' ORDER BY ID DESC");
    if (empty($map['ID'])) {
        return;
    }
    $target = $map['TARGET'];
    if ($target == '' && (int)$map['HISTORY_ID']) {
        // sent before reactions appeared
        $row = SQLSelectOne("SELECT ID, SEND_ID FROM messages_history WHERE ID=" . (int)$map['HISTORY_ID']);
        $target = !empty($row['ID']) ? messagesReactionTarget($row) : '';
    }
    $new = isset($reaction['new_reaction']) ? (array)$reaction['new_reaction'] : array();
    $emoji = '';
    foreach ($new as $item) {
        if (isset($item['type'], $item['emoji']) && $item['type'] == 'emoji') {
            $emoji = (string)$item['emoji'];
        }
    }
    if ($target == '' || ($emoji == '' && count($new))) {
        return; // custom emoji of Telegram Premium
    }
    messagesReactionSet($target, 'user:' . (int)$user['USER_ID'], $emoji);
    if ($emoji != '' && (int)$map['HISTORY_ID']) {
        messagesTelegramRead($user['USER_ID'], $map['CHAT'], $map['HISTORY_ID'], 'reaction');
    }
}

function messagesTelegramFail($message, $lang)
{
    messagesTelegramCall('sendMessage', array('chat_id' => (string)$message['chat']['id'], 'text' => messagesLang($lang),
        'reply_to_message_id' => (int)$message['message_id'], 'allow_sending_without_reply' => true));
}

function messagesTelegramStart($chat_id, $code, $message)
{
    if ($code == '') {
        $row = messagesTelegramByChat($chat_id);
        messagesTelegramCall('sendMessage', array('chat_id' => $chat_id, 'text' => messagesLang(!empty($row['ID']) ? messagesTelegramHelp() : 'MESSAGES_TG_NOT_LINKED')));
        return;
    }
    $row = SQLSelectOne("SELECT m.*, u.NAME AS USER_NAME, u.USERNAME FROM messages_telegram m JOIN users u ON u.ID=m.USER_ID"
        . " WHERE m.CODE='" . DBSafe($code) . "' AND m.CODE_EXPIRES>=" . time());
    if (empty($row['ID'])) {
        messagesTelegramCall('sendMessage', array('chat_id' => $chat_id, 'text' => messagesLang('MESSAGES_TG_BAD_CODE')));
        return;
    }
    $channel = messagesTelegramChannel();
    $field = messagesTelegramField();
    $first = $row['CHAT_ID'] == ''; // not linked through the other channel yet
    if ($row[$field] != $chat_id) {
        // message numbers are different there
        SQLExec("DELETE FROM messages_telegram_map WHERE USER_ID=" . (int)$row['USER_ID'] . " AND CHANNEL='$channel'");
    }
    // one Telegram account - one user
    foreach (SQLSelect("SELECT USER_ID FROM messages_telegram WHERE $field='" . DBSafe($chat_id) . "' AND ID!=" . (int)$row['ID']) as $other) {
        messagesTelegramUnlink($other['USER_ID'], $channel);
    }
    if ($first) {
        SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID=" . (int)$row['USER_ID']);
    }
    $from = isset($message['from']) ? $message['from'] : array();
    $name = trim((isset($from['first_name']) ? $from['first_name'] : '') . ' ' . (isset($from['last_name']) ? $from['last_name'] : ''));
    if (!empty($from['username'])) {
        $name = trim($name . ' @' . $from['username']);
    }
    $name = json_encode(mb_substr($name, 0, 60, 'UTF-8'));
    SQLExec("UPDATE messages_telegram SET $field='" . DBSafe($chat_id) . "', NAME='" . DBSafe($name) . "', CODE='', CODE_EXPIRES=0, MODE=IF(MODE=0 AND (ERROR!='' OR " . ($first ? 1 : 0) . "), 1, MODE), ERROR='', LINKED=" . time()
        . ($first ? ", CURRENT_CHAT=''" : '') . " WHERE ID=" . (int)$row['ID']);
    // the account is the main channel when there are both, it can be changed in the settings
    if ($first || $channel == 'account' || $row['CHANNEL'] == '') {
        messagesTelegramPrefer(array($field => $chat_id) + $row, $channel);
    }
    if ($channel == '' && messagesMiniAppReady()) {
        SQLExec("UPDATE messages_telegram SET MENU='', SUMMARY_ID=0, SUMMARY='', SUMMARY_LAST=(SELECT IFNULL(MAX(ID), 0) FROM messages_history) WHERE ID=" . (int)$row['ID']);
    }
    $title = ($row['USER_NAME'] != '') ? $row['USER_NAME'] : $row['USERNAME'];
    DebMes('Telegram: linked to user:' . (int)$row['USER_ID'], 'app_messages');
    messagesTelegramCall('sendMessage', array('chat_id' => $chat_id,
        'text' => str_replace('%s', $title, messagesLang('MESSAGES_TG_LINKED')) . "\n\n" . messagesLang(messagesTelegramHelp())));
}

function messagesTelegramHelp()
{
    return messagesTelegramTransport() ? 'MESSAGES_TG_HELP_ACCOUNT' : 'MESSAGES_TG_HELP';
}

// Choice of the chat for messages without a reply
function messagesTelegramMenu($user, $chats, $help = false, $edit_id = 0)
{
    $current = isset($chats[$user['CURRENT_CHAT']]) ? $user['CURRENT_CHAT'] : 'house';
    if (messagesTelegramTransport()) {
        // an account has no buttons
        $lines = array(messagesLang('MESSAGES_TG_CHOOSE'));
        $n = 0;
        foreach (array_slice($chats, 0, 90, true) as $key => $chat) {
            $lines[] = (++$n) . '. ' . mb_substr($chat['title'], 0, 40, 'UTF-8') . ($key == $current ? ' ✓' : '');
        }
        messagesTelegramCall('sendMessage', array('chat_id' => $user['CHAT_ID'], 'text' => ($help ? messagesLang(messagesTelegramHelp()) . "\n\n" : '') . implode("\n", $lines)));
        return;
    }
    $buttons = array();
    foreach (array_slice($chats, 0, 90, true) as $key => $chat) {
        $buttons[] = array('text' => ($key == $current ? '✓ ' : '') . mb_substr($chat['title'], 0, 40, 'UTF-8'), 'callback_data' => 'c:' . $key);
    }
    $params = array('chat_id' => $user['CHAT_ID'], 'reply_markup' => array('inline_keyboard' => array_chunk($buttons, 2)),
        'text' => ($help ? messagesLang('MESSAGES_TG_HELP') . "\n\n" : '')
            . str_replace('%s', $chats[$current]['title'], messagesLang(($current == 'house') ? 'MESSAGES_TG_CURRENT_HOUSE' : 'MESSAGES_TG_CURRENT')));
    if ($edit_id) {
        $params['message_id'] = (int)$edit_id;
    }
    messagesTelegramCall($edit_id ? 'editMessageText' : 'sendMessage', $params);
}

function messagesTelegramCallback($query)
{
    $chat_id = isset($query['from']['id']) ? (string)$query['from']['id'] : '';
    $user = messagesTelegramByChat($chat_id);
    $data = isset($query['data']) ? (string)$query['data'] : '';
    $message_id = isset($query['message']['message_id']) ? (int)$query['message']['message_id'] : 0;
    if (!empty($user['ID']) && preg_match('/^r:(\d+)$/', $data, $m)) {
        $row = SQLSelectOne("SELECT * FROM messages_history WHERE ID=" . (int)$m[1] . " AND TO_USER=" . (int)$user['USER_ID']);
        if (!empty($row['ID'])) {
            messagesTelegramRead($user['USER_ID'], messagesTelegramChatKey($row), $row['ID'], 'button');
        }
        if ($message_id) {
            messagesTelegramCall('editMessageReplyMarkup', array('chat_id' => $chat_id, 'message_id' => $message_id, 'reply_markup' => array('inline_keyboard' => array())));
        }
    } elseif (!empty($user['ID']) && strpos($data, 'c:') === 0) {
        $key = substr($data, 2);
        $chats = messagesUserChats($user['USER_ID']);
        if (isset($chats[$key]) && $key != $user['CURRENT_CHAT']) {
            SQLExec("UPDATE messages_telegram SET CURRENT_CHAT='" . DBSafe($key) . "' WHERE ID=" . (int)$user['ID']);
            $user['CURRENT_CHAT'] = $key;
            messagesTelegramMenu($user, $chats, false, $message_id);
        }
    }
    if (isset($query['id'])) {
        messagesTelegramCall('answerCallbackQuery', array('callback_query_id' => (string)$query['id']));
    }
}

// Attachment -> cms/cached/terminals, options for messagesSend(). The name on disk is random, the extension is from the allowed list
function messagesTelegramDownload($message, &$error)
{
    $kind = $item = null;
    $ext = '';
    $name = '';
    if (!empty($message['photo'])) {
        $kind = 'image';
        $item = end($message['photo']); // the largest
        $ext = 'jpg';
    } elseif (!empty($message['voice'])) {
        $kind = 'sound';
        $item = $message['voice'];
        $ext = 'ogg';
    } elseif (!empty($message['audio'])) {
        $kind = 'sound';
        $item = $message['audio'];
        $ext = 'mp3';
    } elseif (!empty($message['video']) || !empty($message['video_note']) || !empty($message['animation'])) {
        $kind = 'video';
        $item = !empty($message['video']) ? $message['video'] : (!empty($message['video_note']) ? $message['video_note'] : $message['animation']);
        $ext = 'mp4';
    } elseif (!empty($message['document'])) {
        $kind = 'file';
        $item = $message['document'];
    }
    if (!$kind || empty($item['file_id'])) {
        return array();
    }
    if (isset($item['file_name'])) {
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '', (string)$item['file_name']);
        $name = mb_substr(ltrim($name, '. '), 0, 120, 'UTF-8');
        $own = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $ext = ($kind == 'file' || in_array($own, messagesFileExt($kind), true)) ? $own : $ext;
    }
    if (!in_array($ext, messagesFileExt($kind), true)) {
        $error = 'MESSAGES_TG_FILE_TYPE';
        return array();
    }
    $max = messagesTelegramTransport() ? MESSAGES_ACCOUNT_MAX_IN : MESSAGES_TELEGRAM_MAX_IN;
    if (isset($item['file_size']) && $item['file_size'] > $max) {
        $error = messagesTelegramTransport() ? 'MESSAGES_TG_FILE_BIG_ACCOUNT' : 'MESSAGES_TG_FILE_BIG';
        return array();
    }
    $path = messagesTelegramFetch($item['file_id'], 'cms/cached/terminals/' . md5(uniqid('', true) . mt_rand()), $ext, $max, $error);
    if ($path != '' && $kind == 'image' && !@getimagesize(ROOT . $path)) {
        @unlink(ROOT . $path);
        $path = '';
    }
    if ($path == '') {
        $error = 'MESSAGES_TG_FILE_FAILED';
        return array();
    }
    $media = array($kind => $path);
    if ($kind == 'file') {
        $media['file_name'] = $name;
    }
    if (($kind == 'sound' || $kind == 'video') && !empty($item['duration'])) {
        $media[$kind . '_duration'] = min(600, (float)$item['duration']);
    }
    return $media;
}

// Download a file of Telegram to $base.ext in the web root. $ext - the extension or the list of allowed ones. Returns the path or ''
function messagesTelegramFetch($file_id, $base, $ext, $max, &$error)
{
    $info = messagesTelegramCall('getFile', array('file_id' => $file_id));
    if (!$info['ok'] || empty($info['result']['file_path'])) {
        $error = $info['ok'] ? 'getFile' : $info['description'];
        return '';
    }
    if (is_array($ext)) {
        $own = strtolower(pathinfo($info['result']['file_path'], PATHINFO_EXTENSION));
        if (!in_array($own, $ext, true)) {
            $error = 'file type';
            return '';
        }
        $ext = $own;
    }
    $config = messagesTelegramConfig();
    if (!is_dir(ROOT . dirname($base))) {
        @mkdir(ROOT . dirname($base), 0777, true);
    }
    $path = $base . '.' . $ext;
    if (messagesTelegramTransport()) {
        if (messagesTelegramTransport()->messagesDownload($file_id, ROOT . $path) && @filesize(ROOT . $path)) {
            return $path;
        }
        @unlink(ROOT . $path);
        $error = 'download';
        return '';
    }
    $f = @fopen(ROOT . $path, 'wb');
    if (!$f) {
        $error = 'write';
        return '';
    }
    $size = 0;
    $ch = curl_init($config['api'] . '/file/bot' . $config['token'] . '/' . str_replace('%2F', '/', rawurlencode($info['result']['file_path'])));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_FAILONERROR, true);
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use ($f, &$size, $max) {
        $size += strlen($data);
        return ($size > $max) ? 0 : fwrite($f, $data);
    });
    messagesTelegramProxy($ch, $config);
    $ok = curl_exec($ch);
    fclose($f);
    if (!$ok || !$size) {
        @unlink(ROOT . $path);
        $error = 'download';
        return '';
    }
    return $path;
}

// Daily cleanup
function messagesTelegramCleanup($days)
{
    SQLExec("DELETE FROM messages_telegram_map WHERE ADDED<" . (time() - ($days > 0 ? $days : 90) * 86400));
    SQLExec("DELETE FROM messages_telegram WHERE USER_ID>0 AND USER_ID NOT IN (SELECT ID FROM users)");
    SQLExec("DELETE FROM messages_telegram_queue WHERE USER_ID NOT IN (SELECT USER_ID FROM messages_telegram)");
}

// --- Cycle ---

function messagesTelegramCycleRunning()
{
    $run = (int)getGlobal('cycle_app_messagesRun');
    return $run > 0 && time() - $run < 90;
}

// Long polling and the queue in one process: getUpdates waits in the background (curl_multi). $tick() returns false - stop
function messagesTelegramLoop($tick)
{
    $config = messagesTelegramConfig(true);
    $offset = 0;
    $retry_at = 0;
    $fails = 0;
    $multi = curl_multi_init();
    $ch = null;
    while (call_user_func($tick)) {
        if (!$ch && $retry_at <= time()) {
            $ch = messagesTelegramCurl('getUpdates', array('offset' => $offset, 'timeout' => 25, 'allowed_updates' => array('message', 'callback_query', 'message_reaction')), 40);
            curl_multi_add_handle($multi, $ch);
        }
        messagesTelegramProcess();
        messagesMiniAppProcess();
        messagesPushProcess();
        messagesStickersProcess(3, 2);
        $running = 0;
        curl_multi_exec($multi, $running);
        if ($ch && $running) {
            if (curl_multi_select($multi, 1.0) == -1) {
                usleep(300000);
            }
            curl_multi_exec($multi, $running);
        } elseif (!$ch) {
            sleep(1);
        }
        if (!$ch || $running) {
            continue;
        }
        $res = messagesTelegramAnswer(curl_multi_getcontent($ch), curl_error($ch), $config['token']);
        curl_multi_remove_handle($multi, $ch);
        $ch = null;
        if (!$res['ok']) {
            messagesTelegramState($res['description']);
            $fails++;
            $retry_at = time() + max($res['retry_after'], min(60, 2 * pow(2, min(5, $fails))));
            continue;
        }
        $fails = 0;
        messagesTelegramState('');
        messagesTelegramBot();
        foreach ((array)$res['result'] as $update) {
            $offset = (int)$update['update_id'] + 1;
            try {
                messagesTelegramUpdate($update);
            } catch (Throwable $e) {
                DebMes('Telegram: update failed: ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine(), 'app_messages');
            }
        }
    }
    if ($ch) {
        curl_multi_remove_handle($multi, $ch);
    }
    if ($offset) {
        // confirm what has been processed
        messagesTelegramCall('getUpdates', array('offset' => $offset, 'timeout' => 0, 'limit' => 1), 5);
    }
}
