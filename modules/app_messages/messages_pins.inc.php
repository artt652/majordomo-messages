<?php
/*
 * Chats pinned to the top of the list: each user and each terminal has its own, the same on all its devices.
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

// The chat is gone ($new = '') or has another key
function messagesPinsRename($old, $new)
{
    if (!messagesPinsReady()) {
        return;
    }
    SQLExec($new == '' ? "DELETE FROM messages_pins WHERE CHAT_KEY='" . DBSafe($old) . "'"
        : "UPDATE messages_pins SET CHAT_KEY='" . DBSafe($new) . "' WHERE CHAT_KEY='" . DBSafe($old) . "'");
}
