<?php
/*
 * Unread chats for the Android app (majordomo-messenger) while its page is closed: mode=app_unread.
 * The same list as tmAppUnread() of the page gives to the app.
 */

// Text of a message for a notification, as tmMessageText() of the page
function messagesAppText($m)
{
    if ($m['sticker']) {
        return trim($m['text'] . ' ' . messagesLang('MESSAGES_STICKER'));
    }
    if ($m['text'] != '') {
        return $m['text'];
    }
    if (!empty($m['music']['type'])) {
        return '🎵 ' . (!empty($m['music']['artists']) ? $m['music']['artists'] . ' — ' : '') . $m['music']['title'];
    }
    if ($m['image'] != '') {
        return '📷 ' . messagesLang('MESSAGES_PHOTO');
    }
    if ($m['video'] != '') {
        return '🎬 ' . messagesLang('MESSAGES_VIDEO');
    }
    if ($m['sound'] != '') {
        return '🎤 ' . messagesLang('MESSAGES_VOICE_MESSAGE');
    }
    if ($m['file'] != '') {
        return '📄 ' . ($m['file_name'] != '' ? $m['file_name'] : messagesLang('MESSAGES_FILE'));
    }
    return count($m['gone']) ? messagesLang('MESSAGES_FILE_GONE') : '';
}

// Colour of an avatar without a chosen one, as tmColor() of the page: the hash goes by UTF-16 units
function messagesAppColor($key)
{
    $colors = array('#e17076', '#7bc862', '#65aadd', '#a695e7', '#ee7aae', '#6ec9cb', '#faa774', '#5caffa');
    $hash = 0;
    foreach (unpack('n*', mb_convert_encoding($key, 'UTF-16BE', 'UTF-8')) as $code) {
        $hash = ($hash * 31 + $code) % 1000003;
    }
    return $colors[$hash % count($colors)];
}

// The MajorDoMo chat and its rooms have no read marks on the server: the page keeps the last seen message in a cookie.
// Newer PHP does not decode names of cookies, so the header is read here
function messagesAppShoutRead($who, $chat_key)
{
    $name = messagesAppShoutCookie($who, $chat_key);
    foreach (explode(';', isset($_SERVER['HTTP_COOKIE']) ? $_SERVER['HTTP_COOKIE'] : '') as $pair) {
        $pair = explode('=', trim($pair), 2);
        if (count($pair) == 2 && $pair[0] === $name) {
            return (int)rawurldecode($pair[1]);
        }
    }
    return 0;
}

// encodeURIComponent() of the page leaves !'()* as they are, then escapes the brackets
function messagesAppShoutCookie($who, $chat_key)
{
    return 'tmmsg_' . str_replace(array('%21', '%27', '%2A'), array('!', "'", '*'), rawurlencode('read_' . $who . '_' . $chat_key));
}

function messagesAppShoutMark($who, $chat_key, $id)
{
    header('Set-Cookie: ' . messagesAppShoutCookie($who, $chat_key) . '=' . (int)$id . '; path=/; max-age=315360000; SameSite=Lax', false);
}

// $messages: incoming unread messages of all chats
function messagesAppChats($messages, $chats, $colors, $emojis)
{
    $icons = array('everyone' => '🌐', 'all' => '📢', 'room' => '🏠', 'group' => '👥', 'house' => '💬', 'shoutroom' => '🗨️', 'system' => '⚙️');
    $by_chat = array();
    foreach ($messages as $m) {
        $by_chat[$m['chat']][] = $m;
    }
    $result = array();
    foreach ($chats as $chat) {
        if (empty($by_chat[$chat['key']])) {
            continue;
        }
        $list = $by_chat[$chat['key']];
        usort($list, function ($a, $b) {
            return $a['id'] - $b['id'];
        });
        $out = array();
        foreach (array_slice($list, -6) as $m) {
            $out[] = array('id' => $m['id'], 'from' => $m['other_title'] != '' ? $m['other_title'] : $chat['title'],
                'text' => mb_substr(messagesAppText($m), 0, 500, 'UTF-8'), 'time' => $m['ts'] * 1000);
        }
        $letter = mb_strtoupper(mb_substr(trim($chat['title']) != '' ? trim($chat['title']) : '?', 0, 1, 'UTF-8'), 'UTF-8');
        $result[] = array('key' => $chat['key'], 'title' => $chat['title'], 'count' => count($list),
            'group' => $chat['type'] != 'term' && $chat['type'] != 'user', 'reply' => empty($chat['readonly']),
            'icon' => !empty($emojis[$chat['key']]) ? $emojis[$chat['key']] : (isset($icons[$chat['type']]) ? $icons[$chat['type']] : $letter),
            'color' => !empty($colors[$chat['key']]) ? $colors[$chat['key']] : messagesAppColor($chat['key']), 'messages' => $out);
    }
    return $result;
}
