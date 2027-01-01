<?php
/*
 * Chats pinned to the top of the list and chats without notifications: each user and each terminal has its own, the same on all its devices.
 */

function messagesPinsReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW TABLES LIKE 'messages_pins'");
    }
    return $ready;
}

// Keys of the pinned chats, the last pinned first. $owner: user:ID or terminal:ID
function messagesPins($owner)
{
    $keys = array();
    if ($owner != '' && messagesPinsReady()) {
        foreach (SQLSelect("SELECT CHAT_KEY FROM messages_pins WHERE OWNER='" . DBSafe($owner) . "' ORDER BY ID DESC") as $row) {
            $keys[] = $row['CHAT_KEY'];
        }
    }
    return $keys;
}

function messagesPinSet($owner, $chat_key, $on)
{
    if ($owner == '' || !messagesPinsReady()) {
        return false;
    }
    SQLExec("DELETE FROM messages_pins WHERE OWNER='" . DBSafe($owner) . "' AND CHAT_KEY='" . DBSafe($chat_key) . "'");
    if ($on) {
        $rec = array('OWNER' => $owner, 'CHAT_KEY' => $chat_key);
        SQLInsert('messages_pins', $rec);
    }
    return true;
}

// Chats without notifications: messages come and are counted, but neither the app nor Telegram makes a sound
function messagesMutesReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW TABLES LIKE 'messages_mutes'");
    }
    return $ready;
}

function messagesMutes($owner)
{
    return ($owner != '' && messagesMutesReady())
        ? array_column(SQLSelect("SELECT CHAT_KEY FROM messages_mutes WHERE OWNER='" . DBSafe($owner) . "' ORDER BY ID"), 'CHAT_KEY') : array();
}

function messagesMuteSet($owner, $chat_key, $on)
{
    if ($owner == '' || !messagesMutesReady()) {
        return false;
    }
    SQLExec("DELETE FROM messages_mutes WHERE OWNER='" . DBSafe($owner) . "' AND CHAT_KEY='" . DBSafe($chat_key) . "'");
    if ($on) {
        $rec = array('OWNER' => $owner, 'CHAT_KEY' => $chat_key);
        SQLInsert('messages_mutes', $rec);
    }
    return true;
}

// Key on the page of the chat where an incoming row of messages_history is
function messagesRowChat($row)
{
    if ($row['CHAT'] != '') {
        return $row['CHAT'];
    }
    if ((int)$row['FROM_USER']) {
        return 'user:' . (int)$row['FROM_USER'];
    }
    if (!(int)$row['FROM_ID']) {
        return 'system';
    }
    $terminal = SQLSelectOne("SELECT NAME FROM terminals WHERE ID=" . (int)$row['FROM_ID']);
    return 'term:' . (!empty($terminal['NAME']) ? $terminal['NAME'] : '');
}

// SQL condition of messages_history: without the incoming messages of the muted chats
function messagesMutesSql($owner)
{
    $sql = '';
    foreach (messagesMutes($owner) as $key) {
        if (strpos($key, 'user:') === 0) {
            $sql .= " AND NOT (CHAT='' AND FROM_USER=" . (int)substr($key, 5) . ")";
        } elseif (strpos($key, 'term:') === 0) {
            $sql .= " AND NOT (CHAT='' AND FROM_USER=0 AND FROM_ID IN (SELECT ID FROM terminals WHERE NAME='" . DBSafe(substr($key, 5)) . "'))";
        } elseif ($key == 'system') {
            $sql .= " AND NOT (CHAT='' AND FROM_USER=0 AND FROM_ID=0)";
        } else {
            $sql .= " AND CHAT!='" . DBSafe($key) . "'";
        }
    }
    return $sql;
}

// The chat is gone ($new = '') or has another key
function messagesPinsRename($old, $new)
{
    foreach (array_filter(array(messagesPinsReady() ? 'messages_pins' : '', messagesMutesReady() ? 'messages_mutes' : '')) as $table) {
        SQLExec($new == '' ? "DELETE FROM $table WHERE CHAT_KEY='" . DBSafe($old) . "'"
            : "UPDATE $table SET CHAT_KEY='" . DBSafe($new) . "' WHERE CHAT_KEY='" . DBSafe($old) . "'");
    }
}
