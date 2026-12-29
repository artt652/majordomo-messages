<?php
/*
 * News on the "Messages" page - from the rss_channels module (sergejey/majordomo-rss_channels).
 * The module is used as it is: it loads the channels in its own cycle, here its tables are only read.
 * No module or no channels - no "RSS" chat.
 */

function messagesRssEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = is_file(DIR_MODULES . 'rss_channels/rss_channels.class.php') && SQLSelectOne("SHOW TABLES LIKE 'rss_items'")
            && SQLSelectOne("SHOW TABLES LIKE 'rss_channels'") && SQLSelectOne("SELECT ID FROM rss_channels LIMIT 1");
    }
    return $enabled;
}

// Who has the "RSS" chat: '' - everyone, users - users of MajorDoMo, admins, off
function messagesRssAccess($config)
{
    $access = isset($config['MESSAGES_RSS_ACCESS']) ? (string)$config['MESSAGES_RSS_ACCESS'] : '';
    return in_array($access, array('users', 'admins', 'off'), true) ? $access : '';
}

function messagesRssAllowed($config, $user_id, $is_admin)
{
    $access = messagesRssAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesRssEnabled();
}

// For the list of chats: channels, IDs of the latest items (the page counts the new ones), the latest title.
// By ID only: the table has no other index and the module never cleans it
function messagesRssChat()
{
    $chat = array('channels' => array(), 'ids' => array(), 'last' => '');
    $titles = array();
    foreach (SQLSelect("SELECT ID, TITLE FROM rss_channels ORDER BY TITLE, ID") as $row) {
        $titles[(int)$row['ID']] = 1;
        $chat['channels'][] = array('id' => (int)$row['ID'], 'title' => messagesRssText($row['TITLE'], 255));
    }
    $added = '';
    foreach (SQLSelect("SELECT ID, CHANNEL_ID, TITLE, ADDED FROM rss_items ORDER BY ID DESC LIMIT 100") as $row) {
        if (!isset($titles[(int)$row['CHANNEL_ID']])) {
            continue;
        }
        $chat['ids'][] = (int)$row['ID'];
        if ((string)$row['ADDED'] > $added) {
            $added = (string)$row['ADDED'];
            $chat['last'] = messagesRssText($row['TITLE'], 255);
        }
    }
    return $chat;
}

// Plain text of a title or a description
function messagesRssText($html, $limit)
{
    $text = mb_convert_encoding((string)$html, 'UTF-8', 'UTF-8');
    $text = preg_replace('#<(script|style)\b.*?</\1>#isu', '', $text);
    $text = preg_replace('#<br\b[^>]*>|</(p|div|li|h\d|tr)>#iu', "\n", $text);
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    $text = preg_replace(array('/[^\S\n]+/u', '/ *\n\s*/u'), array(' ', "\n"), $text);
    $text = trim($text);
    return mb_strlen($text, 'UTF-8') > $limit ? rtrim(mb_substr($text, 0, $limit, 'UTF-8')) . '…' : $text;
}

function messagesRssUrl($url)
{
    $url = trim(html_entity_decode((string)$url, ENT_QUOTES, 'UTF-8'));
    if (strpos($url, '//') === 0) {
        $url = 'https:' . $url;
    }
    return preg_match('#^https?://[^\s<>"\']+$#i', $url) ? $url : '';
}

// The first picture of the description, except counters of views
function messagesRssImage($html)
{
    if (preg_match_all('/<img\b[^>]*>/i', (string)$html, $tags)) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/\b(width|height)\s*=\s*["\']?[01]\b(?!%)/i', $tag) || !preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $tag, $m)) {
                continue;
            }
            $url = messagesRssUrl($m[2]);
            if ($url != '') {
                return $url;
            }
        }
    }
    return '';
}

function messagesRssItemOf($row)
{
    $time = strtotime((string)$row['ADDED']);
    $title = messagesRssText($row['TITLE'], 255);
    $text = messagesRssText($row['BODY'], 3000);
    $url = messagesRssUrl($row['URL']);
    return array('id' => (int)$row['ID'], 'channel' => messagesRssText($row['CHANNEL_TITLE'], 255), 'title' => $title != '' ? $title : $url,
        'text' => $text != $title ? $text : '', 'url' => $url, 'image' => messagesRssImage($row['BODY']),
        'time' => $time > 0 ? date(date('Y-m-d', $time) == date('Y-m-d') ? 'H:i' : (date('Y', $time) == date('Y') ? 'd.m H:i' : 'd.m.Y H:i'), $time) : '');
}

// News by date, of one channel or of all; one more than $limit is asked for to know if there are more
function messagesRssItems($channel = 0, $offset = 0, $limit = 30)
{
    $rows = SQLSelect("SELECT i.*, c.TITLE AS CHANNEL_TITLE FROM rss_items i JOIN rss_channels c ON c.ID=i.CHANNEL_ID"
        . ($channel ? " WHERE i.CHANNEL_ID=" . (int)$channel : '') . " ORDER BY i.ADDED DESC, i.ID DESC LIMIT " . (int)$offset . ", " . ((int)$limit + 1));
    return array('items' => array_map('messagesRssItemOf', array_slice($rows, 0, $limit)), 'more' => count($rows) > $limit ? 1 : 0);
}

function messagesRssItem($id)
{
    $row = SQLSelectOne("SELECT i.*, c.TITLE AS CHANNEL_TITLE FROM rss_items i JOIN rss_channels c ON c.ID=i.CHANNEL_ID WHERE i.ID=" . (int)$id);
    return !empty($row['ID']) ? messagesRssItemOf($row) : array();
}
