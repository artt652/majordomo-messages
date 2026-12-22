<?php
/*
 * Unread counters as object properties: class AppMessages, property "unread".
 *   AppMessages.unread          - all counted recipients; one send counts once until any of them reads it
 *   AppMessages_<name>.unread   - a terminal; AppMessages_user_<login>.unread - a user
 * Counted: terminals and users whose current access key has been used on the page (messages_tokens.LAST_USED).
 * Objects are found by objects.SYSTEM, so they can be renamed in the control panel.
 */

define('MESSAGES_UNREAD_CLASS', 'AppMessages');
define('MESSAGES_UNREAD_PROPERTY', 'unread');
define('MESSAGES_UNREAD_SYSTEM', 'app_messages:');

// Counters by object key: array(key => array('name', 'title', 'count')); key: all, terminal:ID, user:ID
function messagesUnreadCounts()
{
    $terminals = array();
    foreach (SQLSelect("SELECT ID, NAME, TITLE FROM terminals") as $t) {
        $terminals[(int)$t['ID']] = $t;
    }
    $users = array();
    foreach (SQLSelect("SELECT ID, NAME, USERNAME FROM users") as $u) {
        $users[(int)$u['ID']] = $u;
    }
    $rooms = array();
    foreach (SQLSelect("SELECT ID FROM locations") as $l) {
        $rooms[] = 'room:' . (int)$l['ID'];
    }
    $groups = array();
    foreach (SQLSelect("SELECT ID, MEMBERS FROM messages_groups") as $g) {
        $groups['group:' . (int)$g['ID']] = (array)json_decode((string)$g['MEMBERS'], true);
    }
    // only chats the recipient can open: otherwise a message would stay unread until the history cleanup
    $sender = "(FROM_ID=0 AND FROM_USER=0)"
        . (count($terminals) ? " OR (FROM_USER=0 AND FROM_ID IN (" . implode(',', array_keys($terminals)) . "))" : '')
        . (count($users) ? " OR FROM_USER IN (" . implode(',', array_keys($users)) . ")" : '');
    $unread = function ($to, $not_from, $member) use ($rooms, $groups, $sender) {
        $chats = array_merge(array('everyone', 'all'), $rooms);
        foreach ($groups as $key => $members) {
            if (in_array($member, $members, true)) {
                $chats[] = $key;
            }
        }
        return "($to AND READ_AT=0 AND HIDE_TO=0 AND NOT ($not_from)"
            . " AND (CHAT IN ('" . implode("','", $chats) . "') OR (CHAT='' AND ($sender))))";
    };

    $result = array('all' => array('name' => '', 'title' => messagesLang('MESSAGES_UNREAD_ALL'), 'count' => 0));
    $to_any = array();
    $unread_any = array();
    foreach (SQLSelect("SELECT TERMINAL_ID, USER_ID FROM messages_tokens WHERE LAST_USED>0 ORDER BY TERMINAL_ID, USER_ID") as $row) {
        $id = (int)$row['TERMINAL_ID'];
        $uid = (int)$row['USER_ID'];
        if ($id && isset($terminals[$id])) {
            $key = 'terminal:' . $id;
            $name = $terminals[$id]['NAME'];
            $title = $terminals[$id]['TITLE'];
            $to = "TO_ID=$id";
            $cond = $unread($to, "FROM_USER=0 AND FROM_ID=$id", $name);
        } elseif (!$id && isset($users[$uid])) {
            $key = 'user:' . $uid;
            $name = 'user_' . $users[$uid]['USERNAME'];
            $title = ($users[$uid]['NAME'] != '') ? $users[$uid]['NAME'] : $users[$uid]['USERNAME'];
            $to = "TO_USER=$uid";
            $cond = $unread($to, "FROM_USER=$uid", $key);
        } else {
            continue;
        }
        $count = SQLSelectOne("SELECT COUNT(DISTINCT IF(SEND_ID='', CONCAT('id', ID), SEND_ID)) AS TOTAL FROM messages_history WHERE $cond");
        $result[$key] = array('name' => $name, 'title' => $title, 'count' => (int)$count['TOTAL']);
        $to_any[] = $to;
        $unread_any[] = $cond;
    }
    if (count($to_any)) {
        $count = SQLSelectOne("SELECT COUNT(*) AS TOTAL FROM (SELECT IF(SEND_ID='', CONCAT('id', ID), SEND_ID) AS S FROM messages_history"
            . " WHERE " . implode(' OR ', $to_any) . " GROUP BY S"
            . " HAVING MAX(READ_AT)=0 AND MAX(IF(" . implode(' OR ', $unread_any) . ", 1, 0))=1) AS q");
        $result['all']['count'] = (int)$count['TOTAL'];
    }
    return $result;
}

// Own objects: array(key => array('ID', 'TITLE', 'VALUE')); VALUE is null when not set yet
function messagesUnreadObjects()
{
    $objects = array();
    foreach (SQLSelect("SELECT o.ID, o.TITLE, o.SYSTEM, v.VALUE FROM objects o"
        . " LEFT JOIN properties p ON p.CLASS_ID=o.CLASS_ID AND p.OBJECT_ID=0 AND p.TITLE='" . MESSAGES_UNREAD_PROPERTY . "'"
        . " LEFT JOIN pvalues v ON v.OBJECT_ID=o.ID AND v.PROPERTY_ID=p.ID"
        . " WHERE o.SYSTEM LIKE '" . MESSAGES_UNREAD_SYSTEM . "%' ORDER BY o.SYSTEM") as $row) {
        $objects[substr($row['SYSTEM'], strlen(MESSAGES_UNREAD_SYSTEM))] = $row;
    }
    return $objects;
}

function messagesUnreadCreate($key, $name, $title)
{
    addClassProperty(MESSAGES_UNREAD_CLASS, MESSAGES_UNREAD_PROPERTY, 0);
    // a dot separates the object from the property, spaces and quotes break scripts
    $name = trim(preg_replace('/[^\p{L}\p{N}_-]+/u', '_', (string)$name), '_');
    $object = MESSAGES_UNREAD_CLASS . ($name != '' ? '_' . mb_substr($name, 0, 60, 'UTF-8') : '');
    $base = $object;
    for ($i = 2; SQLSelectOne("SELECT ID FROM objects WHERE TITLE='" . DBSafe($object) . "'"); $i++) {
        $object = $base . '_' . $i; // the name belongs to another object
    }
    $id = addClassObject(MESSAGES_UNREAD_CLASS, $object, MESSAGES_UNREAD_SYSTEM . $key);
    SQLExec("UPDATE objects SET DESCRIPTION='" . DBSafe($title) . "' WHERE ID=" . (int)$id);
}

// Write changed counters. Called after sending, reading, clearing the history and once a minute
function messagesUnreadUpdate()
{
    static $busy = false;
    // onChange code of a property may send a message itself: the outer call will pick it up
    if ($busy) {
        return;
    }
    $busy = true;
    // the core saves REQUEST_URI as the source of a value; for the API it contains the access key
    $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null;
    if ($uri !== null) {
        $_SERVER['REQUEST_URI'] = (string)strtok((string)$uri, '?');
    }
    ob_start();
    try {
        // repeat after a change: another request could have changed the history meanwhile
        for ($pass = 0; $pass < 3; $pass++) {
            $changed = false;
            $counts = messagesUnreadCounts();
            $objects = messagesUnreadObjects();
            foreach ($counts as $key => $item) {
                if (!isset($objects[$key])) {
                    messagesUnreadCreate($key, $item['name'], $item['title']);
                    $changed = true;
                }
            }
            if ($changed) {
                $objects = messagesUnreadObjects();
            }
            foreach ($objects as $key => $object) {
                $count = isset($counts[$key]) ? $counts[$key]['count'] : 0; // no longer counted
                if ($object['VALUE'] === null || (string)$object['VALUE'] !== (string)$count) {
                    setGlobal($object['TITLE'] . '.' . MESSAGES_UNREAD_PROPERTY, $count, 0, 'app_messages');
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }
    } finally {
        ob_end_clean();
        if ($uri !== null) {
            $_SERVER['REQUEST_URI'] = $uri;
        }
        $busy = false;
    }
}

// Remove the object of a deleted terminal, or ('') all own objects and the class
function messagesUnreadDelete($key = '')
{
    foreach (messagesUnreadObjects() as $k => $object) {
        if ($key == '' || $k == $key) {
            deleteObject((int)$object['ID']);
        }
    }
    if ($key == '') {
        $class = SQLSelectOne("SELECT ID FROM classes WHERE TITLE='" . MESSAGES_UNREAD_CLASS . "'");
        if (!empty($class['ID']) && !SQLSelectOne("SELECT ID FROM objects WHERE CLASS_ID=" . (int)$class['ID'])) {
            include_once(DIR_MODULES . 'classes/classes.class.php');
            $classes = new classes();
            $classes->delete_classes((int)$class['ID']);
        }
    }
}
