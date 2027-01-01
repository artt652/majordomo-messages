<?php
/*
 * Notifications of the Android app through Google (Firebase Cloud Messaging), if the user has chosen them in the app.
 * Google gets only a signal "something has changed": the app asks for the messages itself (mode=app_unread).
 * Each server has a Firebase project of its own: google-services.json goes to the app, the key of a service account stays here.
 * messagesNotify() marks the devices, the cycle sends (without it - once a minute).
 */

define('MESSAGES_PUSH_PACKAGE', 'com.majordomo.messenger');
if (!defined('MESSAGES_PUSH_API')) {
    define('MESSAGES_PUSH_API', 'https://fcm.googleapis.com');
    define('MESSAGES_PUSH_OAUTH', 'https://oauth2.googleapis.com/token');
}

function messagesPushReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW TABLES LIKE 'messages_push'");
    }
    return $ready;
}

// app: project_id, app_id, api_key, sender_id; account: client_email, private_key
function messagesPushConfig($reload = false)
{
    static $config = null;
    if ($config === null || $reload) {
        $rec = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='app_messages'");
        $data = !empty($rec['DATA']) ? @unserialize($rec['DATA']) : array();
        $config = array();
        foreach (array('app' => 'PUSH_APP', 'account' => 'PUSH_ACCOUNT') as $k => $name) {
            $value = (is_array($data) && !empty($data[$name])) ? json_decode($data[$name], true) : array();
            $config[$k] = is_array($value) ? $value : array();
        }
    }
    return $config;
}

function messagesPushEnabled()
{
    $config = messagesPushConfig();
    return !empty($config['app']) && !empty($config['account']) && function_exists('curl_init') && function_exists('openssl_sign') && messagesPushReady();
}

// google-services.json: what the app needs, empty - not that file or no such app in the project
function messagesPushParseApp($json)
{
    $data = json_decode((string)$json, true);
    foreach (isset($data['client']) && is_array($data['client']) ? $data['client'] : array() as $client) {
        $info = isset($client['client_info']) ? $client['client_info'] : array();
        if (!isset($info['android_client_info']['package_name']) || $info['android_client_info']['package_name'] !== MESSAGES_PUSH_PACKAGE) {
            continue;
        }
        $app = array(
            'project_id' => isset($data['project_info']['project_id']) ? (string)$data['project_info']['project_id'] : '',
            'sender_id' => isset($data['project_info']['project_number']) ? (string)$data['project_info']['project_number'] : '',
            'app_id' => isset($info['mobilesdk_app_id']) ? (string)$info['mobilesdk_app_id'] : '',
            'api_key' => isset($client['api_key'][0]['current_key']) ? (string)$client['api_key'][0]['current_key'] : '',
        );
        return in_array('', $app, true) ? array() : $app;
    }
    return array();
}

// Key of a service account (JSON), empty - not that file
function messagesPushParseAccount($json)
{
    $data = json_decode((string)$json, true);
    if (!is_array($data) || !isset($data['type']) || $data['type'] !== 'service_account' || empty($data['project_id']) || empty($data['client_email']) || empty($data['private_key'])) {
        return array();
    }
    return array('project_id' => (string)$data['project_id'], 'client_email' => (string)$data['client_email'], 'private_key' => (string)$data['private_key']);
}

// array(HTTP code, decoded answer, error)
function messagesPushRequest($url, $body, $headers)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => array_merge($headers, array('Expect:'))));
    $answer = curl_exec($ch);
    $error = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = json_decode((string)$answer, true);
    return array($code, is_array($data) ? $data : array(), $error);
}

// Access token for an hour. It is kept in the row with neither a user nor a terminal
function messagesPushAccess(&$error, $renew = false)
{
    $row = SQLSelectOne("SELECT * FROM messages_push WHERE USER_ID=0 AND TERMINAL_ID=0");
    if (!$renew && !empty($row['TOKEN']) && (int)$row['ADDED'] > time() + 60) {
        return $row['TOKEN'];
    }
    $config = messagesPushConfig();
    $encode = function ($text) {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    };
    $jwt = $encode(json_encode(array('alg' => 'RS256', 'typ' => 'JWT'))) . '.' . $encode(json_encode(array('iss' => $config['account']['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => time(), 'exp' => time() + 3600)));
    $sign = '';
    if (!@openssl_sign($jwt, $sign, $config['account']['private_key'], OPENSSL_ALGO_SHA256)) {
        $error = messagesLang('MESSAGES_PUSH_BAD_KEY');
        return '';
    }
    list($code, $data, $fail) = messagesPushRequest(MESSAGES_PUSH_OAUTH, http_build_query(array('grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt . '.' . $encode($sign))), array());
    if (empty($data['access_token'])) {
        $error = $fail != '' ? $fail : trim("HTTP $code " . (isset($data['error_description']) ? $data['error_description'] : (isset($data['error']) && is_string($data['error']) ? $data['error'] : '')));
        return '';
    }
    SQLExec("DELETE FROM messages_push WHERE USER_ID=0 AND TERMINAL_ID=0");
    $rec = array('TOKEN' => $data['access_token'], 'ADDED' => time() + (isset($data['expires_in']) ? (int)$data['expires_in'] : 3600));
    SQLInsert('messages_push', $rec);
    return $data['access_token'];
}

// '' - sent, 'gone' - there is no such device any more, otherwise an error
function messagesPushSend($token, $data, $urgent)
{
    $error = '';
    $config = messagesPushConfig();
    $body = json_encode(array('message' => array('token' => $token, 'data' => $data,
        'android' => array('priority' => $urgent ? 'HIGH' : 'NORMAL', 'ttl' => '86400s', 'collapse_key' => $data['type']))));
    for ($try = 0; $try < 2; $try++) {
        $access = messagesPushAccess($error, $try > 0);
        if ($access == '') {
            return $error;
        }
        list($code, $answer, $fail) = messagesPushRequest(MESSAGES_PUSH_API . '/v1/projects/' . rawurlencode($config['app']['project_id']) . '/messages:send', $body,
            array('Content-Type: application/json', 'Authorization: Bearer ' . $access));
        if ($code != 401) {
            break;
        }
    }
    if ($code == 200) {
        return '';
    }
    foreach (isset($answer['error']['details']) && is_array($answer['error']['details']) ? $answer['error']['details'] : array() as $detail) {
        if (isset($detail['errorCode']) && in_array($detail['errorCode'], array('UNREGISTERED', 'SENDER_ID_MISMATCH'), true)) {
            return 'gone';
        }
    }
    return $fail != '' ? $fail : trim("HTTP $code " . (isset($answer['error']['message']) ? $answer['error']['message'] : ''));
}

// Whose list of muted chats the page of this device has
function messagesPushOwner($device)
{
    return (int)$device['TERMINAL_ID'] ? 'terminal:' . (int)$device['TERMINAL_ID'] : 'user:' . (int)$device['USER_ID'];
}

// Unread messages of a device: array(the newest ID, how many)
function messagesPushUnread($device)
{
    $to = array();
    $not_from = array();
    if ((int)$device['USER_ID']) {
        $to[] = 'TO_USER=' . (int)$device['USER_ID'];
        $not_from[] = 'FROM_USER!=' . (int)$device['USER_ID'];
    }
    if ((int)$device['TERMINAL_ID']) {
        $to[] = '(TO_USER=0 AND TO_ID=' . (int)$device['TERMINAL_ID'] . ')';
        $not_from[] = 'NOT (FROM_USER=0 AND FROM_ID=' . (int)$device['TERMINAL_ID'] . ')';
    }
    $row = SQLSelectOne("SELECT MAX(ID) AS LAST, COUNT(*) AS TOTAL FROM messages_history WHERE (" . implode(' OR ', $to) . ") AND READ_AT=0 AND HIDE_TO=0 AND "
        . implode(' AND ', $not_from) . messagesMutesSql(messagesPushOwner($device)));
    return array((int)$row['LAST'], (int)$row['TOTAL']);
}

function messagesPushLastShout()
{
    $row = SQLSelectOne("SELECT MAX(ID) AS ID FROM shouts");
    return (int)$row['ID'];
}

function messagesPushRegister($token, $user_id, $terminal_id, $name)
{
    if (!preg_match('/^[\w:.\-]{20,1000}$/', $token) || (!(int)$user_id && !(int)$terminal_id)) {
        return false;
    }
    $old = SQLSelectOne("SELECT * FROM messages_push WHERE TOKEN='" . DBSafe($token) . "'");
    $rec = array('TOKEN' => $token, 'USER_ID' => (int)$user_id, 'TERMINAL_ID' => (int)$terminal_id, 'TITLE' => mb_substr(trim((string)$name), 0, 100, 'UTF-8'));
    if (!empty($old['ID']) && $old['USER_ID'] == $rec['USER_ID'] && $old['TERMINAL_ID'] == $rec['TERMINAL_ID']) {
        return true;
    }
    messagesPushRemove($token);
    list($rec['LAST_ID'], $rec['LAST_COUNT']) = messagesPushUnread($rec);
    $rec['SHOUT_ID'] = messagesPushLastShout();
    $rec['ADDED'] = time();
    SQLInsert('messages_push', $rec);
    return true;
}

function messagesPushRemove($token)
{
    SQLExec("DELETE FROM messages_push WHERE TOKEN='" . DBSafe($token) . "'");
}

// Something has changed for these recipients (user:ID or a name of a terminal), see messagesNotify()
function messagesPushMark($keys)
{
    if (!messagesPushEnabled()) {
        return;
    }
    $users = array();
    $names = array();
    foreach ($keys as $key) {
        if (preg_match('/^user:(\d+)$/', (string)$key, $m)) {
            $users[] = (int)$m[1];
        } elseif ((string)$key != '') {
            $names[] = "'" . DBSafe($key) . "'";
        }
    }
    $where = array();
    if (count($users)) {
        $where[] = 'USER_ID IN (' . implode(',', $users) . ')';
    }
    if (count($names)) {
        $where[] = 'TERMINAL_ID IN (SELECT ID FROM terminals WHERE NAME IN (' . implode(',', $names) . '))';
    }
    if (count($where)) {
        SQLExec("UPDATE messages_push SET CHECK_AT=" . time() . ", FAILS=0 WHERE " . implode(' OR ', $where));
    }
}

// The core does not tell about new messages of the MajorDoMo chat and its rooms
function messagesPushShouts()
{
    static $next = 0, $seen = 0;
    if ($next > time()) {
        return;
    }
    $next = time() + 3;
    $last = messagesPushLastShout();
    if ($last == $seen) {
        return;
    }
    $seen = $last;
    foreach (SQLSelect("SELECT * FROM messages_push WHERE (USER_ID>0 OR TERMINAL_ID>0) AND SHOUT_ID<$last") as $device) {
        // own ones: written by this user or from this terminal
        $mine = (int)$device['TERMINAL_ID'] ? "SOURCE='terminal" . (int)$device['TERMINAL_ID'] . "'" : "(MEMBER_ID=" . (int)$device['USER_ID'] . " AND SOURCE NOT LIKE 'terminal: %')";
        $muted = array('-1');
        foreach (messagesMutes(messagesPushOwner($device)) as $key) {
            if ($key == 'house' || strpos($key, 'shout:') === 0) {
                $muted[] = $key == 'house' ? 0 : (int)substr($key, 6);
            }
        }
        $new = SQLSelectOne("SELECT ID FROM shouts WHERE ID>" . (int)$device['SHOUT_ID'] . " AND NOT ($mine) AND ROOM_ID NOT IN (" . implode(',', $muted) . ") LIMIT 1");
        SQLExec("UPDATE messages_push SET SHOUT_ID=$last" . (!empty($new['ID']) ? ', SHOUT_NEW=1, FAILS=0, CHECK_AT=' . time() : '') . " WHERE ID=" . (int)$device['ID']);
    }
}

function messagesPushProcess()
{
    if (!messagesPushEnabled()) {
        return;
    }
    $lock = SQLSelectOne("SELECT GET_LOCK('app_messages_push', 0) AS OK");
    if (empty($lock['OK'])) {
        return;
    }
    messagesPushShouts();
    foreach (SQLSelect("SELECT * FROM messages_push WHERE CHECK_AT>0 AND CHECK_AT<=" . time() . " AND (USER_ID>0 OR TERMINAL_ID>0) LIMIT 50") as $device) {
        $id = (int)$device['ID'];
        SQLExec("UPDATE messages_push SET CHECK_AT=0, SHOUT_NEW=0 WHERE ID=$id");
        list($last, $count) = messagesPushUnread($device);
        // Google slows down urgent messages that do not end in a notification: "read elsewhere" is not urgent
        $new = $last > (int)$device['LAST_ID'] || (int)$device['SHOUT_NEW'];
        if (!$new && $count >= (int)$device['LAST_COUNT']) {
            SQLExec("UPDATE messages_push SET LAST_COUNT=$count WHERE ID=$id");
            continue;
        }
        $error = messagesPushSend($device['TOKEN'], array('type' => 'unread', 'new' => $new ? '1' : '0'), $new);
        if ($error == 'gone') {
            DebMes('Push: the device is gone: ' . $device['TITLE'], 'app_messages');
            SQLExec("DELETE FROM messages_push WHERE ID=$id");
        } elseif ($error == '') {
            SQLExec("UPDATE messages_push SET LAST_ID=" . max($last, (int)$device['LAST_ID']) . ", LAST_COUNT=$count, SENT_AT=" . time() . ", FAILS=0, ERROR='' WHERE ID=$id");
        } else {
            DebMes('Push: ' . $device['TITLE'] . ': ' . $error, 'app_messages');
            $fails = (int)$device['FAILS'] + 1;
            // give up after a few hours, the next message starts anew
            $retry = ($fails < 20) ? time() + min(900, 15 * pow(2, min(6, $fails))) : 0;
            SQLExec("UPDATE messages_push SET FAILS=$fails, CHECK_AT=IF(CHECK_AT=0, $retry, CHECK_AT), SHOUT_NEW=" . ((int)$device['SHOUT_NEW'] ? 1 : 'SHOUT_NEW')
                . ", ERROR='" . DBSafe(mb_substr($error, 0, 250, 'UTF-8')) . "' WHERE ID=$id");
        }
    }
    SQLSelectOne("SELECT RELEASE_LOCK('app_messages_push') AS OK");
}

// The cycle without Telegram
function messagesPushLoop($tick)
{
    while (call_user_func($tick)) {
        messagesPushProcess();
        sleep(1);
    }
}
