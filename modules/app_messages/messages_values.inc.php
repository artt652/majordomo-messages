<?php
// Readings of the tools (Bluetooth sensors, WiFi, mobile network, network devices, the phone itself, positions) for the objects of
// MajorDoMo. A device sends them only if its owner has turned it on in the chat of the tool; where they go is chosen in the control panel

define('MESSAGES_VALUES_MAX', 2000);
define('MESSAGES_VALUES_DAYS', 30);

function messagesValuesOn($config)
{
    return !isset($config['MESSAGES_VALUES']) || $config['MESSAGES_VALUES'] !== 'off';
}

function messagesValuesReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_values (ID int(10) unsigned NOT NULL auto_increment, TOOL varchar(20) NOT NULL DEFAULT '',"
            . " DEVICE varchar(60) NOT NULL DEFAULT '', SOURCE varchar(255) NOT NULL DEFAULT '', VKEY varchar(120) NOT NULL DEFAULT '', TITLE varchar(255) NOT NULL DEFAULT '',"
            . " UNIT varchar(30) NOT NULL DEFAULT '', VALUE varchar(255) NOT NULL DEFAULT '', UPDATED int(10) NOT NULL DEFAULT '0',"
            . " LINKED_OBJECT varchar(255) NOT NULL DEFAULT '', LINKED_PROPERTY varchar(255) NOT NULL DEFAULT '', PRIMARY KEY (ID), KEY VKEY (VKEY))");
        $ready = true;
    }
}

function messagesValuesTools()
{
    return array('bluetooth' => 'MESSAGES_BT', 'wifi' => 'MESSAGES_WIFI', 'net' => 'MESSAGES_NET', 'cell' => 'MESSAGES_CELL', 'device' => 'MESSAGES_DEV', 'geo' => 'MESSAGES_GEO');
}

// Names of networks and devices come from the air: they must not bring markup into the pages of MajorDoMo
function messagesValuesText($text, $length)
{
    $text = is_scalar($text) ? (string)$text : '';
    $text = trim(preg_replace('/[\x00-\x20\x7F<>"\'`\\\\&]+/', ' ', $text));
    return preg_match('//u', $text) ? mb_substr($text, 0, $length, 'UTF-8') : '';
}

function messagesValuesValue($value)
{
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
        return is_finite($value) ? (string)round($value, 6) : '';
    }
    return messagesValuesText($value, 255);
}

// The model of the phone, as its browser tells it
function messagesValuesModel($agent)
{
    return preg_match('/Android [\d.]+; ([^;)]+?)(?: Build|;|\))/', (string)$agent, $m) && strlen($m[1]) > 1 ? messagesValuesText($m[1], 60) : '';
}

// Names and units of what Bluetooth sensors measure: array(kind => array(name, unit))
function messagesValuesKinds()
{
    static $kinds = null;
    if ($kinds === null) {
        $kinds = array();
        foreach (explode(';', messagesLang('MESSAGES_BT_NAMES')) as $item) {
            $parts = preg_split('/[=|]/', $item);
            $kinds[$parts[0]] = array(isset($parts[1]) ? $parts[1] : $parts[0], isset($parts[2]) ? $parts[2] : '');
        }
    }
    return $kinds;
}

// A reading of a person comes as "scales/weight/Name". It belongs to the person, whatever scales it is from: -> array(key "@Name/weight", title, unit) or array()
function messagesValuesPerson($key)
{
    if (!preg_match('/^[^\/@][^\/]*\/([^\/]+)\/([^\/]+)$/', $key, $m)) {
        return array();
    }
    $kinds = messagesValuesKinds();
    $kind = isset($kinds[$m[1]]) ? $kinds[$m[1]] : array($m[1], '');
    return array('@' . $m[2] . '/' . $m[1], $m[2] . ' · ' . $kind[0], $kind[1]);
}

// Readings of people kept under their scales by the versions before; the links stay
function messagesValuesPeople()
{
    foreach (SQLSelect("SELECT * FROM messages_values WHERE TOOL='bluetooth' AND VKEY LIKE '%/%/%' ORDER BY LINKED_OBJECT='', UPDATED DESC") as $row) {
        $person = messagesValuesPerson($row['VKEY']);
        if (!$person) {
            continue;
        }
        $same = SQLSelectOne("SELECT ID, LINKED_OBJECT FROM messages_values WHERE TOOL='bluetooth' AND DEVICE='" . DBSafe($row['DEVICE']) . "' AND VKEY='" . DBSafe($person[0]) . "'");
        if (!empty($same['ID'])) {
            $old = $row['LINKED_OBJECT'] != '' && $same['LINKED_OBJECT'] == '' ? $same['ID'] : $row['ID'];
            SQLExec("DELETE FROM messages_values WHERE ID=" . (int)$old);
            if ($old == $row['ID']) {
                continue;
            }
        }
        $rec = array('ID' => $row['ID'], 'VKEY' => $person[0], 'TITLE' => $person[1], 'UNIT' => $person[2]);
        SQLUpdate('messages_values', $rec);
    }
}

// $rows: [{tool, k, n - title, e - unit, v, s - 1: the same for all devices}, ...]; -> what to write: array(property => value),
// $same: properties that get the value they already have
function messagesValuesSave($device, $source, $rows, &$same = array())
{
    $same = array();
    messagesValuesReady();
    $tools = messagesValuesTools();
    $write = array();
    $count = null;
    $moved = false;
    foreach (array_slice(is_array($rows) ? array_values($rows) : array(), 0, 500) as $row) {
        $tool = is_array($row) && isset($row['tool']) && is_string($row['tool']) ? $row['tool'] : '';
        $key = isset($row['k']) ? messagesValuesText($row['k'], 120) : '';
        $value = isset($row['v']) ? messagesValuesValue($row['v']) : '';
        if (!isset($tools[$tool]) || $key == '' || $value === '') {
            continue;
        }
        $owner = empty($row['s']) ? $device : '';
        $person = $tool == 'bluetooth' ? messagesValuesPerson($key) : array();
        if ($person) {
            if (!$moved) {
                messagesValuesPeople();
                $moved = true;
            }
            $key = $person[0];
            $row['n'] = $person[1];
            $row['e'] = $person[2];
        }
        $old = SQLSelectOne("SELECT * FROM messages_values WHERE VKEY='" . DBSafe($key) . "' AND TOOL='" . $tool . "' AND DEVICE='" . DBSafe($owner) . "'");
        $rec = array('TOOL' => $tool, 'DEVICE' => $owner, 'SOURCE' => $source, 'VKEY' => $key, 'TITLE' => messagesValuesText(isset($row['n']) ? $row['n'] : '', 255),
            'UNIT' => messagesValuesText(isset($row['e']) ? $row['e'] : '', 30), 'VALUE' => $value, 'UPDATED' => time());
        if (!empty($old['ID'])) {
            $rec['ID'] = $old['ID'];
            // the app may not know the title yet
            if ($rec['TITLE'] == '') {
                $rec['TITLE'] = $old['TITLE'];
                $rec['UNIT'] = $old['UNIT'];
            }
            SQLUpdate('messages_values', $rec);
            if ($old['LINKED_OBJECT'] != '' && $old['LINKED_PROPERTY'] != '') {
                $write[$old['LINKED_OBJECT'] . '.' . $old['LINKED_PROPERTY']] = $value;
                if ($old['VALUE'] === $value) {
                    $same[] = $old['LINKED_OBJECT'] . '.' . $old['LINKED_PROPERTY'];
                }
            }
            continue;
        }
        if ($count === null) {
            $total = SQLSelectOne("SELECT COUNT(*) AS TOTAL FROM messages_values");
            $count = (int)$total['TOTAL'];
        }
        if ($count < MESSAGES_VALUES_MAX) {
            SQLInsert('messages_values', $rec);
            $count++;
        }
    }
    return $write;
}

// May run scenarios. A repeated state of a door, leak or smoke sensor would be announced again: it only shows that the sensor is alive
function messagesValuesWrite($write, $same = array())
{
    foreach ($write as $property => $value) {
        $name = substr($property, 0, strrpos($property, '.'));
        $object = getObject($name);
        if (!$object) {
            continue;
        }
        if (in_array($property, $same) && substr($property, -7) == '.status' && in_array($object->class_title, array('SOpenClose', 'SLeak', 'SSmoke'))) {
            callMethodSafe($name . '.keepAlive');
        } else {
            setGlobal($property, $value, 0, 'app_messages');
        }
    }
}

// A mark of a position is also a reading: it comes with the app closed
function messagesValuesGeo($user, $point)
{
    $rows = array();
    $add = function ($key, $title, $unit, $value) use (&$rows) {
        $rows[] = array('tool' => 'geo', 'k' => $key, 'n' => messagesLang($title), 'e' => $unit, 'v' => $value);
    };
    $add('place', 'MESSAGES_GEO_COORDS', '', $point['lat'] . ',' . $point['lon']);
    $add('accuracy', 'MESSAGES_GEO_EXACT', messagesLang('MESSAGES_CELL_M'), $point['accuracy']);
    $add('speed', 'MESSAGES_GEO_SPEED', messagesLang('MESSAGES_GEO_KMH'), $point['speed']);
    if ($point['battery'] >= 0) {
        $add('battery', 'MESSAGES_DEV_CHARGE', '%', $point['battery']);
        $add('charging', 'MESSAGES_TL_CHARGING', '', $point['charging']);
    }
    messagesValuesWrite(messagesValuesSave('user:' . (int)$user['ID'], messagesValuesText($user['NAME'] != '' ? $user['NAME'] : $user['USERNAME'], 255), $rows));
}

function messagesValuesCleanup()
{
    if (SQLSelectOne("SHOW TABLES LIKE 'messages_values'")) {
        SQLExec("DELETE FROM messages_values WHERE LINKED_OBJECT='' AND UPDATED<" . (time() - MESSAGES_VALUES_DAYS * 86400));
    }
}
