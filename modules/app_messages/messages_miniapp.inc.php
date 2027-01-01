<?php
/*
 * "Messages" as a Telegram Mini App, and what the bot shows about unread messages:
 *  - the menu button of the chat with the bot opens the page, its text has the number of unread messages;
 *  - mode 3 "notice only": one summary message instead of copies, removed when everything is read;
 *  - CLEAN: copies of messages that were read on the page are deleted in Telegram.
 * The page is opened with ?tgapp=1, the script sends initData signed by Telegram, the server sets the key of the user.
 * messages_telegram: MENU - what the button shows, SUMMARY* - the summary message; messages_telegram_map.DONE=1 - never delete.
 */

define('MESSAGES_MINIAPP_AUTH_TTL', 3600);

function messagesMiniAppReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = SQLSelectOne("SHOW COLUMNS FROM messages_telegram LIKE 'SUMMARY_ID'") && SQLSelectOne("SHOW COLUMNS FROM messages_telegram_map LIKE 'DONE'");
    }
    return $ready;
}

// Address from the settings: https only; without a path - the standard page. '' - wrong
function messagesMiniAppUrl($url)
{
    $u = parse_url(trim((string)$url));
    if (empty($u['host']) || !isset($u['scheme']) || strtolower($u['scheme']) != 'https' || !preg_match('/^[\w.-]+$/', $u['host'])) {
        return '';
    }
    $path = (isset($u['path']) && $u['path'] != '/') ? $u['path'] : ROOTHTML . 'popup/app_messages.html';
    return 'https://' . $u['host'] . (isset($u['port']) ? ':' . (int)$u['port'] : '') . $path;
}

function messagesMiniAppLink($chat = '')
{
    $config = messagesTelegramConfig();
    return ($config['app'] != '') ? $config['app'] . '?tgapp=1' . ($chat != '' ? '&chat=' . rawurlencode($chat) : '') : '';
}

// Telegram account by initData; '' and $error - not valid.
// https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app
function messagesMiniAppAccount($init, &$error)
{
    $config = messagesTelegramConfig();
    $error = 'sign';
    $fields = array();
    foreach (explode('&', (string)$init) as $pair) {
        $pair = explode('=', $pair, 2);
        if (count($pair) == 2) {
            $fields[urldecode($pair[0])] = urldecode($pair[1]);
        }
    }
    if ($config['token'] == '' || empty($fields['hash']) || empty($fields['auth_date']) || empty($fields['user'])) {
        return '';
    }
    $hash = strtolower($fields['hash']);
    unset($fields['hash']);
    ksort($fields, SORT_STRING);
    $secret = hash_hmac('sha256', $config['token'], 'WebAppData', true);
    $valid = false;
    // the documentation does not say whether "signature" (Ed25519) takes part in the hash
    foreach (array($fields, array_diff_key($fields, array('signature' => 1))) as $set) {
        $lines = array();
        foreach ($set as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        $valid = hash_equals(hash_hmac('sha256', implode("\n", $lines), $secret), $hash) || $valid;
    }
    if (!$valid) {
        return '';
    }
    if (abs(time() - (int)$fields['auth_date']) > MESSAGES_MINIAPP_AUTH_TTL) {
        $error = 'expired';
        return '';
    }
    $user = json_decode($fields['user'], true);
    $error = '';
    return (is_array($user) && isset($user['id'])) ? preg_replace('/\D/', '', (string)$user['id']) : '';
}

// Request of the start screen: the linked user gets the key cookie. Returns array('ok', 'error')
function messagesMiniAppLogin($init, $framed)
{
    $error = '';
    $account = messagesMiniAppAccount($init, $error);
    if ($account == '') {
        return array('ok' => 0, 'error' => $error);
    }
    messagesAccountEnsure();
    $user = SQLSelectOne("SELECT u.ID FROM messages_telegram m JOIN users u ON u.ID=m.USER_ID WHERE m.BOT_CHAT='" . DBSafe($account) . "'");
    if (empty($user['ID'])) {
        return array('ok' => 0, 'error' => 'not_linked');
    }
    $key = messagesUserTokenGet($user['ID']);
    if ($framed) {
        // Telegram in a browser shows the page in a frame of another site: an ordinary cookie is not sent there.
        // Partitioned: the cookie works only inside that site
        header('Set-Cookie: tmmsg_user=' . $key . '; Path=/; Max-Age=31536000; HttpOnly; Secure; SameSite=None; Partitioned', false);
    } else {
        messagesTokenCookie($key, 'tmmsg_user');
    }
    return array('ok' => 1, 'error' => '');
}

// Unread messages of a user by chats, without the muted ones: key => array('title', 'page' - key on the page, 'count'), $last - array(ID, ADDED) of the newest
function messagesMiniAppUnread($user_id, &$last)
{
    $last = array(0, 0);
    $sends = array();
    foreach (SQLSelect("SELECT ID, CHAT, SEND_ID, FROM_ID, FROM_USER, ADDED FROM messages_history WHERE TO_USER=" . (int)$user_id
        . " AND READ_AT=0 AND HIDE_TO=0 AND FROM_USER!=" . (int)$user_id . messagesMutesSql('user:' . (int)$user_id) . " ORDER BY ID DESC LIMIT 1000") as $row) {
        $sends[messagesTelegramChatKey($row)][messagesReactionTarget($row)] = array((int)$row['ID'], (int)$row['ADDED']);
    }
    if (!count($sends)) {
        return array();
    }
    $chats = messagesUserChats($user_id);
    $result = array();
    foreach ($sends as $key => $list) {
        if ($key == 'system') {
            $chat = array('type' => 'system', 'title' => messagesLang('MESSAGES_SYSTEM_CHAT'));
        } elseif (isset($chats[$key])) {
            $chat = $chats[$key];
        } else {
            continue; // the user cannot open this chat any more
        }
        $result[$key] = array('title' => $chat['title'], 'page' => ($chat['type'] == 'term') ? 'term:' . $chat['members'][0] : $key, 'count' => count($list));
        $newest = reset($list);
        if ($newest[0] > $last[0]) {
            $last = $newest;
        }
    }
    return $result;
}

// Bring the menu button, the summary and the copies up to date: called by the cycle, without it - once a minute
function messagesMiniAppProcess()
{
    static $next = 0;
    if ($next > time() || !messagesMiniAppReady()) {
        return;
    }
    $next = time() + 3;
    messagesAccountEnsure();
    foreach (SQLSelect("SELECT * FROM messages_telegram WHERE USER_ID>0 AND BOT_CHAT!='' AND NOT (MODE=0 AND ERROR!='')") as $user) {
        $user['CHAT_ID'] = $user['BOT_CHAT'];
        $res = messagesMiniAppUser($user);
        if ($res['ok']) {
            continue;
        }
        if ($res['error_code'] == 403) {
            messagesTelegramBlocked($user['USER_ID'], '', $res['description']);
            continue;
        }
        DebMes('Telegram: notice to user:' . (int)$user['USER_ID'] . ' failed: ' . $res['error_code'] . ' ' . $res['description'], 'app_messages');
        $next = time() + max(30, $res['retry_after']);
        return;
    }
}

// The first failed call stops the work; 400 is final (the message is gone, nothing has changed)
function messagesMiniAppUser($user)
{
    $id = (int)$user['ID'];
    $done = array('ok' => true);
    $call = function ($method, $params) use ($user) {
        $res = messagesTelegramCall($method, array('chat_id' => $user['CHAT_ID']) + $params, 10);
        if (!$res['ok'] && $res['error_code'] == 400) {
            $res['ok'] = true;
        }
        return $res;
    };
    $last = array(0, 0);
    $unread = messagesMiniAppUnread($user['USER_ID'], $last);
    $total = array_sum(array_map(function ($chat) {
        return $chat['count'];
    }, $unread));
    $link = messagesMiniAppLink();

    // menu button
    $menu = ($link != '') ? substr(md5($link), 0, 8) . ':' . min($total, 100) : '';
    if ($menu !== $user['MENU']) {
        $button = array('type' => 'default');
        if ($link != '') {
            $button = array('type' => 'web_app', 'web_app' => array('url' => $link),
                'text' => messagesLang('MESSAGES_TITLE') . ($total ? ' (' . ($total > 99 ? '99+' : $total) . ')' : ''));
        }
        $res = $call('setChatMenuButton', array('menu_button' => $button));
        if (!$res['ok']) {
            return $res;
        }
        SQLExec("UPDATE messages_telegram SET MENU='" . DBSafe($menu) . "' WHERE ID=$id");
    }

    // summary
    $summary_id = (int)$user['SUMMARY_ID'];
    if ((int)$user['MODE'] != 3 || !$total) {
        if ($summary_id) {
            $res = $call('deleteMessage', array('message_id' => $summary_id));
            if (!$res['ok']) {
                return $res;
            }
            SQLExec("UPDATE messages_telegram SET SUMMARY_ID=0, SUMMARY='' WHERE ID=$id");
        }
    } else {
        $lines = array();
        foreach (array_slice($unread, 0, 10) as $chat) {
            $lines[] = messagesTelegramEscape($chat['title']) . ' — ' . $chat['count'];
        }
        if (count($unread) > 10) {
            $lines[] = '…';
        }
        $params = array('text' => '<b>' . messagesTelegramEscape(messagesLang('MESSAGES_TG_UNREAD')) . ': ' . $total . "</b>\n" . implode("\n", $lines), 'parse_mode' => 'HTML');
        if ($link != '') {
            $first = reset($unread);
            $params['reply_markup'] = array('inline_keyboard' => array(array(array('text' => messagesLang('MESSAGES_TG_OPEN'),
                'web_app' => array('url' => messagesMiniAppLink(count($unread) == 1 ? $first['page'] : ''))))));
        }
        $state = md5(json_encode($params));
        $new = $last[0] > (int)$user['SUMMARY_LAST'];
        if ($new && $last[1] > time() - 5) {
            // the page may be open and is about to read it, or more messages are coming
            $new = false;
        } elseif ($new && (!$summary_id || (int)$user['SUMMARY_AT'] < time() - 60)) {
            // a new message with a sound; the previous summary goes away
            if ($summary_id) {
                $res = $call('deleteMessage', array('message_id' => $summary_id));
                if (!$res['ok']) {
                    return $res;
                }
            }
            $res = messagesTelegramCall('sendMessage', array('chat_id' => $user['CHAT_ID']) + $params, 10);
            if (!$res['ok']) {
                return $res;
            }
            SQLExec("UPDATE messages_telegram SET SUMMARY_ID=" . (int)$res['result']['message_id'] . ", SUMMARY='$state', SUMMARY_LAST=" . (int)$last[0]
                . ", SUMMARY_AT=" . time() . " WHERE ID=$id");
        } elseif ($summary_id && $state !== $user['SUMMARY']) {
            $res = $call('editMessageText', array('message_id' => $summary_id) + $params);
            if (!$res['ok']) {
                return $res;
            }
            SQLExec("UPDATE messages_telegram SET SUMMARY='$state', SUMMARY_LAST=" . max((int)$last[0], (int)$user['SUMMARY_LAST']) . " WHERE ID=$id");
        }
    }

    $res = messagesTelegramClean($user);
    return $res['ok'] ? $done : $res;
}

// Delete the copies of messages read on the page; Telegram lets a bot do it for 48 hours
function messagesTelegramClean($user)
{
    if (!messagesMiniAppReady() || !(int)$user['CLEAN']) {
        return array('ok' => true);
    }
    $rows = SQLSelect("SELECT p.ID, p.TG_ID FROM messages_telegram_map p JOIN messages_history m ON m.ID=p.HISTORY_ID"
        . " WHERE p.USER_ID=" . (int)$user['USER_ID'] . " AND p.CHANNEL='" . messagesTelegramChannel() . "' AND p.HISTORY_ID>0 AND p.DONE=0 AND m.READ_AT>0 AND p.ADDED>" . (time() - 47 * 3600) . " ORDER BY p.ID LIMIT 100");
    if (!count($rows)) {
        return array('ok' => true);
    }
    $res = messagesTelegramCall('deleteMessages', array('chat_id' => $user['CHAT_ID'], 'message_ids' => array_map(function ($row) {
        return (int)$row['TG_ID'];
    }, $rows)), 10);
    if ($res['ok'] || $res['error_code'] == 400) {
        SQLExec("DELETE FROM messages_telegram_map WHERE ID IN (" . implode(',', array_map(function ($row) {
            return (int)$row['ID'];
        }, $rows)) . ")");
        return array('ok' => true);
    }
    return $res;
}

// The user is disconnected: take the button and the summary away
function messagesMiniAppForget($user)
{
    if (!messagesMiniAppReady() || !messagesTelegramEnabled() || empty($user['BOT_CHAT'])) {
        return;
    }
    $transport = messagesTelegramTransport();
    messagesTelegramTransport(false); // may be called by the account
    if ($user['MENU'] != '') {
        messagesTelegramCall('setChatMenuButton', array('chat_id' => $user['BOT_CHAT'], 'menu_button' => array('type' => 'default')), 5);
    }
    if ((int)$user['SUMMARY_ID']) {
        messagesTelegramCall('deleteMessage', array('chat_id' => $user['BOT_CHAT'], 'message_id' => (int)$user['SUMMARY_ID']), 5);
    }
    if ($transport) {
        messagesTelegramTransport($transport);
    }
}
