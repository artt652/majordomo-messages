<?php
/*
 * Search from the list of chats: messages of the whole history, devices, cameras, charts, books and news.
 */

// Words of a query, up to five: all of them must be found
function messagesSearchWords($query)
{
    $query = messagesSearchPlain(mb_substr(trim((string)$query), 0, 100, 'UTF-8'));
    $words = array_values(array_unique(preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY)));
    return mb_strlen(implode('', $words), 'UTF-8') > 1 ? array_slice($words, 0, 5) : array();
}

// The form for comparing: small letters, one letter for both forms of the Russian "e"
function messagesSearchPlain($text)
{
    return str_replace("\xD1\x91", "\xD0\xB5", mb_strtolower((string)$text, 'UTF-8'));
}

function messagesSearchHas($words, $text)
{
    $text = messagesSearchPlain($text);
    foreach ($words as $word) {
        if (mb_strpos($text, $word, 0, 'UTF-8') === false) {
            return false;
        }
    }
    return count($words) > 0;
}

// Letters that the base may have instead of $char of a word
function messagesSearchForms($char)
{
    $forms = $char == "\xD0\xB5" ? array("\xD0\xB5", "\xD1\x91") : array($char);
    foreach ($forms as $form) {
        $forms[] = mb_strtoupper($form, 'UTF-8');
    }
    return array_unique($forms);
}

// A regular expression for a text kept as JSON, where a letter is \u0430
function messagesSearchJson($word)
{
    $res = '';
    foreach (preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) as $char) {
        $forms = array();
        foreach (messagesSearchForms($char) as $form) {
            $forms[] = preg_replace('/[\\\\.\[\](){}*+?|^$]/', '\\\\$0', substr(json_encode($form), 1, -1));
        }
        $res .= count($forms) > 1 ? '(' . implode('|', $forms) . ')' : $forms[0];
    }
    return $res;
}

// A condition for plain columns; $html - the text is kept escaped
function messagesSearchLike($words, $fields, $html = false)
{
    $all = array();
    foreach ($words as $word) {
        $like = $html ? messagesShoutText(htmlspecialchars($word)) : $word;
        // rows are checked again by messagesSearchHas()
        $like = str_replace("\xD0\xB5", '_', str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $like));
        $any = array();
        foreach ($fields as $field) {
            $any[] = "$field LIKE '%" . DBSafe($like) . "%'";
        }
        $all[] = '(' . implode(' OR ', $any) . ')';
    }
    return implode(' AND ', $all);
}

// A condition for messages_history
function messagesSearchHistory($words)
{
    // a module that is not reinstalled has no texts of voice messages
    $voice = SQLSelectOne("SHOW COLUMNS FROM messages_history LIKE 'SOUND_TEXT'");
    $all = array();
    foreach ($words as $word) {
        $json = DBSafe(messagesSearchJson($word));
        $all[] = "(MESSAGE REGEXP '$json' OR (MUSIC!='' AND MUSIC REGEXP '$json') OR "
            . messagesSearchLike(array($word), $voice ? array('FILE_NAME', 'SOUND_TEXT') : array('FILE_NAME')) . ")";
    }
    return implode(' AND ', $all);
}

// What a message is found by
function messagesSearchText($message)
{
    return implode("\n", array($message['text'], isset($message['sound_text']) ? $message['sound_text'] : '', $message['file_name'],
        !empty($message['music']['type']) ? (isset($message['music']['artists']) ? $message['music']['artists'] : '') . ' ' . $message['music']['title'] : ''));
}

function messagesSearchRows($rows, $words, $fields, $limit = 50)
{
    $res = array();
    foreach ($rows as $row) {
        $text = array();
        foreach ($fields as $field) {
            $text[] = isset($row[$field]) ? $row[$field] : '';
        }
        if (messagesSearchHas($words, implode("\n", $text)) && count($res) < $limit) {
            $res[] = $row;
        }
    }
    return $res;
}

function messagesSearchDevices($kind, $words)
{
    $list = array();
    if ($kind == 'yandex') {
        $known = array();
        foreach (SQLSelect("SELECT ID, IOT_ID, TITLE, ROOM FROM yadevices ORDER BY TITLE, ID") as $row) {
            $known[$row['IOT_ID']] = true;
            $list[] = array('id' => (int)$row['ID'], 'title' => (string)$row['TITLE'], 'sub' => (string)$row['ROOM']);
        }
        foreach (SQLSelect("SELECT ID, IOT_ID, TITLE FROM yastations") as $row) {
            if (!isset($known[$row['IOT_ID']])) {
                $list[] = array('id' => -(int)$row['ID'], 'title' => (string)$row['TITLE'], 'sub' => '');
            }
        }
    } elseif ($kind == 'mqttd') {
        $answer = messagesMqttdAsk(messagesMqttConfig(), array('do' => 'devices'));
        foreach (isset($answer['devices']) ? $answer['devices'] : array() as $d) {
            $list[] = array('id' => $d['id'], 'title' => $d['title'], 'sub' => $d['room']);
        }
    } else {
        foreach (SQLSelect("SELECT ID, TITLE FROM tudevices ORDER BY TITLE, ID") as $row) {
            $list[] = array('id' => (int)$row['ID'], 'title' => (string)$row['TITLE'], 'sub' => '');
        }
    }
    return messagesSearchRows($list, $words, array('title', 'sub'));
}

// The latest 5000 news: the table is never cleaned by its module
function messagesSearchNews($words)
{
    $rows = SQLSelect("SELECT i.*, c.TITLE AS CHANNEL_TITLE FROM (SELECT * FROM rss_items ORDER BY ID DESC LIMIT 5000) i JOIN rss_channels c ON c.ID=i.CHANNEL_ID"
        . " WHERE " . messagesSearchLike($words, array('i.TITLE', 'i.BODY')) . " ORDER BY i.ID DESC LIMIT 60");
    return messagesSearchRows(array_map('messagesRssItemOf', $rows), $words, array('title', 'text'), 20);
}
