<?php
/*
 * Stickers: Telegram sets downloaded by the bot, and single stickers received from Telegram.
 * A sticker is a message with IMAGE in cms/stickers and its emoji as the text; animated ones are kept as still previews.
 * messages_sticker_sets - the sets; messages_stickers - their stickers (SET_ID=0 - received, not from an installed set).
 * FILE_ID belongs to the bot: with it Telegram gets the original, animated sticker.
 */

define('MESSAGES_STICKERS_DIR', 'cms/stickers');

function messagesStickersReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = SQLSelectOne("SHOW TABLES LIKE 'messages_stickers'") && SQLSelectOne("SHOW TABLES LIKE 'messages_sticker_sets'");
    }
    return $ready;
}

function messagesIsSticker($image)
{
    return strpos(ltrim((string)$image, '/'), MESSAGES_STICKERS_DIR . '/') === 0;
}

// Name of a set from a link: t.me/addstickers/NAME, tg://addstickers?set=NAME or NAME itself
function messagesStickerSetName($link)
{
    $link = trim((string)$link);
    if (preg_match('~(?:addstickers/|addstickers\?set=)([A-Za-z]\w{0,63})(?:[/?&#].*)?$~', $link, $m) || preg_match('~^([A-Za-z]\w{0,63})$~', $link, $m)) {
        return $m[1];
    }
    return '';
}

// Add a set or refresh an installed one; pictures are downloaded later. Returns an error text or ''
function messagesStickerSetAdd($name)
{
    if ($name == '') {
        return messagesLang('MESSAGES_STICKERS_BAD_LINK');
    }
    $res = messagesTelegramCall('getStickerSet', array('name' => $name), 20);
    if (!$res['ok']) {
        return ($res['error_code'] == 400) ? messagesLang('MESSAGES_STICKERS_NOT_FOUND') : $res['description'];
    }
    $list = isset($res['result']['stickers']) ? (array)$res['result']['stickers'] : array();
    if (!count($list) || (isset($res['result']['sticker_type']) && $res['result']['sticker_type'] == 'custom_emoji')) {
        return messagesLang('MESSAGES_STICKERS_NOT_FOUND');
    }
    $name = (string)$res['result']['name'];
    $set = SQLSelectOne("SELECT * FROM messages_sticker_sets WHERE NAME='" . DBSafe($name) . "'");
    $set['NAME'] = $name;
    $set['TITLE'] = json_encode(mb_substr((string)$res['result']['title'], 0, 64, 'UTF-8'));
    if (empty($set['ID'])) {
        $set['ADDED'] = time();
        $set['ID'] = SQLInsert('messages_sticker_sets', $set);
    } else {
        SQLUpdate('messages_sticker_sets', $set);
    }
    $keep = array();
    foreach ($list as $pos => $sticker) {
        $id = messagesStickerSave($sticker, (int)$set['ID'], $pos);
        if ($id) {
            $keep[] = $id;
        }
    }
    if (count($keep)) {
        SQLExec("DELETE FROM messages_stickers WHERE SET_ID=" . (int)$set['ID'] . " AND ID NOT IN (" . implode(',', $keep) . ")");
    }
    return '';
}

// Row of a sticker: a received one joins its set, a set does not lose the downloaded picture
function messagesStickerSave($sticker, $set_id, $pos = 0)
{
    if (empty($sticker['file_id']) || empty($sticker['file_unique_id']) || !preg_match('/^[\w-]{1,64}$/', $sticker['file_unique_id'])) {
        return 0;
    }
    $row = SQLSelectOne("SELECT * FROM messages_stickers WHERE UNIQUE_ID='" . DBSafe($sticker['file_unique_id']) . "'");
    if (!empty($row['ID']) && !$set_id) {
        $set_id = (int)$row['SET_ID'];
        $pos = (int)$row['POS'];
    }
    // animated: only a still preview can be shown without a player
    $still = !empty($sticker['is_animated']) || !empty($sticker['is_video']);
    $thumb = isset($sticker['thumbnail']['file_id']) ? $sticker['thumbnail']['file_id'] : (isset($sticker['thumb']['file_id']) ? $sticker['thumb']['file_id'] : '');
    $row['SET_ID'] = (int)$set_id;
    $row['POS'] = (int)$pos;
    $row['UNIQUE_ID'] = $sticker['file_unique_id'];
    if (!messagesTelegramTransport()) {
        $row['FILE_ID'] = $sticker['file_id'];
        $row['PICTURE_ID'] = $still ? $thumb : $sticker['file_id'];
        $row['SET_NAME'] = isset($sticker['set_name']) ? (string)$sticker['set_name'] : '';
    }
    $row['EMOJI'] = json_encode(isset($sticker['emoji']) ? (string)$sticker['emoji'] : '');
    if (!empty($row['FILE']) && !is_file(ROOT . $row['FILE'])) {
        $row['FILE'] = '';
    }
    if (empty($row['FILE'])) {
        $row['TRIES'] = 0;
    }
    $row['ADDED'] = time();
    if (!empty($row['ID'])) {
        SQLUpdate('messages_stickers', $row);
        return (int)$row['ID'];
    }
    return (int)SQLInsert('messages_stickers', $row);
}

// Download the picture of a row; true - it is there
function messagesStickerDownload(&$row)
{
    if (!empty($row['FILE']) && is_file(ROOT . $row['FILE'])) {
        return true;
    }
    $error = '';
    $path = ($row['PICTURE_ID'] != '') ? messagesTelegramFetch($row['PICTURE_ID'], MESSAGES_STICKERS_DIR . '/' . md5($row['UNIQUE_ID']), array('webp', 'png', 'jpg', 'jpeg'), 2097152, $error) : '';
    if ($path != '' && !@getimagesize(ROOT . $path)) {
        @unlink(ROOT . $path);
        $path = '';
    }
    if ($path == '') {
        SQLExec("UPDATE messages_stickers SET TRIES=TRIES+1 WHERE ID=" . (int)$row['ID']);
        return false;
    }
    $row['FILE'] = $path;
    SQLExec("UPDATE messages_stickers SET FILE='" . DBSafe($path) . "' WHERE ID=" . (int)$row['ID']);
    return true;
}

// Pictures of the sets, a few at a time (the cycle; without it - once a minute)
function messagesStickersProcess($limit, $seconds)
{
    static $next = 0;
    if ($next > time() || !messagesStickersReady()) {
        return;
    }
    $rows = SQLSelect("SELECT * FROM messages_stickers WHERE SET_ID>0 AND FILE='' AND TRIES<5 ORDER BY TRIES, SET_ID, POS LIMIT " . (int)$limit);
    if (!count($rows)) {
        $next = time() + 5;
        return;
    }
    $until = time() + $seconds;
    $failed = 0;
    foreach ($rows as $row) {
        // two in a row: no connection or a limit of Telegram, not a broken sticker
        $failed = messagesStickerDownload($row) ? 0 : $failed + 1;
        if ($failed > 1 || ($failed && count($rows) == 1)) {
            $next = time() + 10;
            return;
        }
        if (time() >= $until) {
            return;
        }
    }
}

// A sticker received by the bot: array('image' => path, 'emoji' => emoji) or array()
function messagesStickerReceived($sticker)
{
    $id = messagesStickersReady() ? messagesStickerSave($sticker, 0) : 0;
    $row = $id ? SQLSelectOne("SELECT * FROM messages_stickers WHERE ID=$id") : array();
    if (!empty($row['ID']) && messagesTelegramTransport()) {
        // identifiers of an account are of no use to the bot: they are not stored
        $row['PICTURE_ID'] = isset($sticker['thumbnail']['file_id']) ? $sticker['thumbnail']['file_id'] : $sticker['file_id'];
    }
    if (empty($row['ID']) || !messagesStickerDownload($row)) {
        return array();
    }
    return array('image' => $row['FILE'], 'emoji' => isset($sticker['emoji']) ? (string)$sticker['emoji'] : '');
}

// A sticker of an installed set by ID: array('image', 'emoji') or array()
// Emoji of a sticker by its file. The common chat keeps stickers without a text: the core would show it as a caption
function messagesStickerEmoji($file)
{
    static $known = array();
    $file = ltrim((string)$file, '/');
    if (!isset($known[$file])) {
        $row = messagesStickersReady() ? SQLSelectOne("SELECT EMOJI FROM messages_stickers WHERE FILE='" . DBSafe($file) . "' LIMIT 1") : array();
        $known[$file] = !empty($row['EMOJI']) ? (string)json_decode($row['EMOJI'], true) : '';
    }
    return $known[$file];
}

function messagesStickerGet($id)
{
    $row = messagesStickersReady() ? SQLSelectOne("SELECT * FROM messages_stickers WHERE ID=" . (int)$id . " AND SET_ID>0 AND FILE!=''") : array();
    if (empty($row['ID']) || !is_file(ROOT . $row['FILE'])) {
        return array();
    }
    return array('image' => $row['FILE'], 'emoji' => (string)json_decode($row['EMOJI'], true));
}

// Sets for the page: array(array('title', 'items' => array(array(ID, address, emoji))))
function messagesStickerSets()
{
    $sets = array();
    if (!messagesStickersReady()) {
        return $sets;
    }
    foreach (SQLSelect("SELECT * FROM messages_sticker_sets ORDER BY ID DESC") as $set) {
        $items = array();
        foreach (SQLSelect("SELECT ID, FILE, EMOJI FROM messages_stickers WHERE SET_ID=" . (int)$set['ID'] . " AND FILE!='' ORDER BY POS") as $row) {
            $items[] = array((int)$row['ID'], ROOTHTML . $row['FILE'], (string)json_decode($row['EMOJI'], true));
        }
        if (count($items)) {
            $sets[] = array('title' => (string)json_decode($set['TITLE'], true), 'items' => $items);
        }
    }
    return $sets;
}

function messagesStickersExist()
{
    return messagesStickersReady() && SQLSelectOne("SELECT ID FROM messages_stickers WHERE SET_ID>0 AND FILE!='' LIMIT 1");
}

// Remove a set; its stickers stay in the messages where they were sent
function messagesStickerSetRemove($id)
{
    SQLExec("DELETE FROM messages_sticker_sets WHERE ID=" . (int)$id);
    SQLExec("DELETE FROM messages_stickers WHERE SET_ID=" . (int)$id);
    messagesStickersCleanup(0);
}

// Files that are neither in a set nor in a message; received stickers without messages
function messagesStickersCleanup($age = 86400)
{
    if (!messagesStickersReady()) {
        return;
    }
    $used = array();
    foreach (array("SELECT IMAGE AS F FROM messages_history WHERE IMAGE LIKE '" . MESSAGES_STICKERS_DIR . "/%'",
        "SELECT IMAGE AS F FROM shouts WHERE IMAGE LIKE '%" . MESSAGES_STICKERS_DIR . "/%'",
        "SELECT FILE AS F FROM messages_stickers WHERE SET_ID>0 AND FILE!=''") as $sql) {
        foreach (SQLSelect($sql) as $row) {
            $used[basename($row['F'])] = true;
        }
    }
    foreach (SQLSelect("SELECT ID, FILE FROM messages_stickers WHERE SET_ID=0 AND ADDED<" . (time() - 86400)) as $row) {
        if (!isset($used[basename($row['FILE'])])) {
            SQLExec("DELETE FROM messages_stickers WHERE ID=" . (int)$row['ID']);
        }
    }
    foreach ((array)@scandir(ROOT . MESSAGES_STICKERS_DIR) as $file) {
        $path = ROOT . MESSAGES_STICKERS_DIR . '/' . $file;
        if (preg_match('/^[0-9a-f]{32}\.\w+$/', (string)$file) && !isset($used[$file]) && is_file($path) && filemtime($path) <= time() - $age) {
            @unlink($path);
        }
    }
}
