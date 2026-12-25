<?php
/*
 * Devices of the Yandex smart home on the "Messages" page - from the yadevices module (artt652/majordomo-yadevices).
 * The module is used as it is: its tables are read, commands go through its own methods. The states are updated
 * by its cycle. No module or no devices - no "Yandex devices" chat.
 */

function messagesYandexEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = is_file(DIR_MODULES . 'yadevices/yadevices.class.php') && SQLSelectOne("SHOW TABLES LIKE 'yadevices_capabilities'")
            && SQLSelectOne("SHOW TABLES LIKE 'yadevices'") && SQLSelectOne("SHOW TABLES LIKE 'yastations'") && messagesYandexCount();
    }
    return $enabled;
}

// Who has the chat: users of MajorDoMo (by default: the devices are controlled from it), all, admins, off
function messagesYandexAccess($config)
{
    $access = isset($config['MESSAGES_YANDEX_ACCESS']) ? (string)$config['MESSAGES_YANDEX_ACCESS'] : '';
    return in_array($access, array('all', 'admins', 'off'), true) ? $access : 'users';
}

function messagesYandexAllowed($config, $user_id, $is_admin)
{
    $access = messagesYandexAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesYandexEnabled();
}

function messagesYandexCount()
{
    $row = SQLSelectOne("SELECT (SELECT COUNT(*) FROM yadevices) + (SELECT COUNT(*) FROM yastations WHERE IOT_ID NOT IN (SELECT IOT_ID FROM yadevices)) AS TOTAL");
    return (int)$row['TOTAL'];
}

function messagesYandexModule()
{
    include_once(DIR_MODULES . 'yadevices/yadevices.class.php');
    $module = new yadevices();
    $module->getConfig();
    return $module;
}

// auth - signed in to Yandex, live - the cycle of the module works and updates the states
function messagesYandexState()
{
    $row = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='yadevices'");
    $config = !empty($row['DATA']) ? @unserialize($row['DATA']) : array();
    return array('auth' => !empty($config['AUTHORIZED']) ? 1 : 0, 'live' => time() - (int)gg('cycle_yadevicesRun') < 60 ? 1 : 0);
}

// "code=name|unit;..." of the language file
function messagesYandexWords($key)
{
    static $words = array();
    if (!isset($words[$key])) {
        $words[$key] = array();
        foreach (explode(';', messagesLang($key)) as $pair) {
            $pair = explode('=', $pair, 2);
            if (count($pair) == 2) {
                $words[$key][trim($pair[0])] = explode('|', $pair[1]);
            }
        }
    }
    return $words[$key];
}

function messagesYandexName($instance)
{
    $words = messagesYandexWords('MESSAGES_YANDEX_NAMES');
    return isset($words[$instance]) ? $words[$instance][0] : ucfirst(str_replace('_', ' ', $instance));
}

function messagesYandexUnit($instance)
{
    $words = messagesYandexWords('MESSAGES_YANDEX_NAMES');
    return isset($words[$instance][1]) ? $words[$instance][1] : '';
}

function messagesYandexValue($instance, $value)
{
    if (is_numeric($value)) {
        $unit = messagesYandexUnit($instance);
        return round((float)$value, 1) . ($unit != '' ? ' ' . $unit : '');
    }
    $words = messagesYandexWords('MESSAGES_YANDEX_VALUES');
    foreach (array($instance . '.' . $value, $value) as $key) {
        if (isset($words[$key])) {
            return $words[$key][0];
        }
    }
    return str_replace('_', ' ', (string)$value);
}

function messagesYandexIcon($type)
{
    $icons = array('station' => '🔊', 'speaker' => '🔊', 'light' => '💡', 'dimmer' => '💡', 'socket' => '🔌', 'switch' => '🎚️', 'module' => '🎚️',
        'media_device' => '📺', 'thermostat.ac' => '❄️', 'thermostat' => '🌡️', 'climate' => '🌡️', 'humidifier' => '💧', 'purifier' => '🌬️',
        'ventilation' => '🌬️', 'vacuum_cleaner' => '🧹', 'washing_machine' => '🧺', 'dishwasher' => '🍽️', 'cooking' => '☕', 'iron' => '👕',
        'curtain' => '🪟', 'openable' => '🚪', 'sensor.open' => '🚪', 'camera' => '📹', 'pet_' => '🐾', 'refrigerator' => '🧊', 'smart_meter' => '📈', 'sensor' => '📟');
    foreach ($icons as $part => $icon) {
        if (strpos($type, $part) !== false) {
            return $icon;
        }
    }
    return '⚙️';
}

// The module keeps the allowed values as a text for people: numbers and lists are taken from it
function messagesYandexControl($cap)
{
    if (!empty($cap['READONLY']) || !preg_match('/^devices\.capabilities\.(on_off|toggle|range|mode|color_setting)(?:\.(.+))?$/', $cap['TITLE'], $m)) {
        return array();
    }
    $instance = isset($m[2]) ? $m[2] : '';
    $allowed = (string)$cap['ALLOWPARAMS'];
    $control = array('id' => (int)$cap['ID'], 'type' => $m[1], 'name' => messagesYandexName($instance), 'value' => (string)$cap['VALUE']);
    if ($m[1] == 'on_off') {
        return $control;
    }
    if ($instance == '' || $instance == 'unknown' || $instance == 'hsv' || $instance == 'rgb') {
        return array();
    }
    if ($m[1] == 'toggle') {
        return $control;
    }
    if ($m[1] == 'range' || $instance == 'temperature_k') {
        preg_match_all('/-?\d+(?:\.\d+)?/', $allowed, $n);
        $n = $instance == 'temperature_k' ? array_slice(preg_grep('/^\d{4,5}$/', $n[0]), -2) : $n[0];
        if (count($n) < 2 || $n[0] >= $n[1]) {
            return array();
        }
        // the module sends whole numbers
        return array_merge($control, array('type' => 'range', 'min' => (int)$n[0], 'max' => (int)$n[1],
            'step' => $instance == 'temperature_k' ? 100 : max(1, isset($n[2]) ? (int)$n[2] : 1), 'unit' => messagesYandexUnit($instance)));
    }
    if ($m[1] == 'mode') {
        $list = explode(',', $allowed);
    } else {
        // "caption: a, b. caption: c, d": colors are the first list, scenes - the last one
        $lists = array();
        foreach (explode('. ', $allowed) as $part) {
            $part = explode(': ', $part, 2);
            if (count($part) == 2 && !in_array($part[1], array('hsv', 'rgb'), true)) {
                $lists[] = $part[1];
            }
        }
        $list = count($lists) ? explode(', ', $instance == 'scene' ? end($lists) : $lists[0]) : array();
    }
    if (mb_strlen($allowed, 'UTF-8') >= 255) {
        array_pop($list); // cut in the middle by the module
    }
    $items = array();
    foreach ($list as $value) {
        $value = trim($value);
        if ($value != '' && preg_match('/^[\w.\-]+$/', $value)) {
            $items[] = array('value' => $value, 'title' => messagesYandexValue($instance, $value));
        }
    }
    return count($items) ? array_merge($control, array('type' => 'list', 'items' => $items)) : array();
}

// What can only be seen: read only (a lock, for example) or the module does not know the allowed values
function messagesYandexInfo($cap)
{
    $value = (string)$cap['VALUE'];
    if ($value === '' || mb_strlen($value, 'UTF-8') > 40 || strpos('{[', $value[0]) !== false
        || !preg_match('/^devices\.capabilities\.(\w+)(?:\.(.+))?$/', $cap['TITLE'], $m) || (isset($m[2]) && ($m[2] == 'hsv' || $m[2] == 'rgb'))) {
        return array();
    }
    $words = messagesYandexWords('MESSAGES_YANDEX_NAMES');
    $instance = (!isset($m[2]) || $m[2] == 'unknown' || isset($words[$m[1]])) ? $m[1] : $m[2];
    return array('name' => messagesYandexName($instance), 'text' => messagesYandexValue($instance, $value));
}

function messagesYandexStation($station)
{
    $cover = str_replace('%%', '', (string)$station['COVER']);
    return array('playing' => (int)$station['PLAYING'], 'artist' => (string)$station['ARTIST'], 'track' => (string)$station['TRACK'],
        'cover' => preg_match('#^[\w.\-]+/[\w.\-/]+/$#', $cover) ? 'https://' . $cover . '100x100' : '',
        'volume' => (int)round((float)$station['VOLUME']), 'cloud' => messagesYandexCloud($station) ? 1 : 0);
}

// Commands go through the cloud: chosen in the module or there is no local connection
function messagesYandexCloud($station)
{
    return (int)$station['TTS'] == 2 || $station['IP'] == '' || $station['DEVICE_TOKEN'] == '';
}

function messagesYandexDevices()
{
    $stations = $caps = $list = array();
    foreach (SQLSelect("SELECT * FROM yastations") as $row) {
        $stations[$row['IOT_ID']] = $row;
    }
    foreach (SQLSelect("SELECT ID, YADEVICE_ID, TITLE, VALUE, READONLY, ALLOWPARAMS FROM yadevices_capabilities ORDER BY ID") as $row) {
        $caps[$row['YADEVICE_ID']][] = $row;
    }
    $devices = SQLSelect("SELECT * FROM yadevices ORDER BY HOUSE, ROOM='', ROOM, TITLE, ID");
    // stations that the module has not in the common list: the ID is negative
    foreach (array_diff_key($stations, array_flip(array_column($devices, 'IOT_ID'))) as $row) {
        $devices[] = array('ID' => -$row['ID'], 'IOT_ID' => $row['IOT_ID'], 'TITLE' => $row['TITLE'], 'ROOM' => '', 'HOUSE' => count($devices) ? $devices[0]['HOUSE'] : '', 'DEVICE_TYPE' => 'station');
    }
    foreach ($devices as $row) {
        $station = isset($stations[$row['IOT_ID']]) ? $stations[$row['IOT_ID']] : array();
        $device = array('id' => (int)$row['ID'], 'title' => (string)$row['TITLE'], 'room' => (string)$row['ROOM'], 'house' => (string)$row['HOUSE'],
            'icon' => messagesYandexIcon(!empty($station) ? 'station' : (string)$row['DEVICE_TYPE']), 'online' => !empty($station['IS_ONLINE']) ? 1 : 0,
            'controls' => array(), 'sensors' => array());
        foreach (isset($caps[$row['ID']]) ? $caps[$row['ID']] : array() as $cap) {
            if (in_array($cap['TITLE'], array('devices.online', 'local.online'), true)) {
                $device['online'] = ($device['online'] || $cap['VALUE'] == 1) ? 1 : 0;
            } elseif (preg_match('/^devices\.properties\.\w+\.(.+)$/', $cap['TITLE'], $m)) {
                if ((string)$cap['VALUE'] !== '' && $m[1] != 'unknown') {
                    $device['sensors'][] = array('name' => messagesYandexName($m[1]), 'text' => messagesYandexValue($m[1], $cap['VALUE']),
                        'chart' => (strpos($cap['TITLE'], '.float.') && is_numeric($cap['VALUE'])) ? (int)$cap['ID'] : 0);
                }
            } elseif ($control = messagesYandexControl($cap)) {
                if ($control['type'] == 'on_off') {
                    $device['on'] = $control;
                } else {
                    $device['controls'][] = $control;
                }
            } elseif ($info = messagesYandexInfo($cap)) {
                $device['sensors'][] = $info + array('chart' => 0);
            }
        }
        if (!empty($station)) {
            $device['station'] = messagesYandexStation($station);
        }
        $list[] = $device;
    }
    return $list;
}

// Yandex answers "ok" for the request and the result of every action separately
function messagesYandexFailed($result)
{
    if (!is_array($result)) {
        return false;
    }
    if (isset($result['action_result']['status']) && $result['action_result']['status'] == 'ERROR') {
        return true;
    }
    foreach ($result as $part) {
        if (messagesYandexFailed($part)) {
            return true;
        }
    }
    return false;
}

// A new value of a capability; returns '' or an error: not_found, value, auth, yandex
function messagesYandexSet($id, $value)
{
    $cap = SQLSelectOne("SELECT c.*, d.IOT_ID, d.TITLE AS DEVICE FROM yadevices_capabilities c JOIN yadevices d ON d.ID=c.YADEVICE_ID WHERE c.ID=" . (int)$id);
    $control = !empty($cap['ID']) ? messagesYandexControl($cap) : array();
    if (empty($control)) {
        return 'not_found';
    }
    if ($control['type'] == 'range') {
        if (!is_numeric($value)) {
            return 'value';
        }
        $value = max($control['min'], min($control['max'], (int)round($value)));
    } elseif ($control['type'] == 'list') {
        if (!in_array((string)$value, array_map('strval', array_column($control['items'], 'value')), true)) {
            return 'value';
        }
    } else {
        $value = $value ? 1 : 0;
    }
    try {
        $module = messagesYandexModule();
        if (empty($module->config['AUTHORIZED'])) {
            return 'auth';
        }
        $result = $module->sendValueToYandex($cap['IOT_ID'], $cap['TITLE'], $value);
    } catch (Throwable $e) {
        $result = $e->getMessage();
    }
    $ok = is_array($result) && isset($result['status']) && $result['status'] == 'ok' && !messagesYandexFailed($result);
    DebMes('Yandex: ' . $cap['DEVICE'] . ', ' . $cap['TITLE'] . ' = ' . $value . ($ok ? '' : ': failed'), 'app_messages');
    return $ok ? '' : ($result === 'Unauthorized' ? 'auth' : 'yandex');
}

// play, stop, next, prev, setVolume (0-10), text - to say, command - to do; returns '' or an error
function messagesYandexCommand($id, $command, $value = '')
{
    $station = (int)$id < 0 ? SQLSelectOne("SELECT * FROM yastations WHERE ID=" . -(int)$id)
        : SQLSelectOne("SELECT s.* FROM yastations s JOIN yadevices d ON d.IOT_ID=s.IOT_ID WHERE d.ID=" . (int)$id);
    if (empty($station['ID']) || !in_array($command, array('play', 'stop', 'next', 'prev', 'setVolume', 'text', 'command'), true)) {
        return 'not_found';
    }
    if ($command == 'setVolume') {
        $value = max(0, min(10, (int)$value));
    } elseif ($command == 'text' || $command == 'command') {
        // ^ separates parameters in the queue of the module
        $value = trim(preg_replace('/\s+/u', ' ', str_replace('^', ' ', (string)$value)));
        if ($value == '') {
            return 'value';
        }
    } else {
        $value = '';
    }
    $cloud = messagesYandexCloud($station);
    try {
        $module = messagesYandexModule();
        if ($cloud) {
            if (empty($module->config['AUTHORIZED'])) {
                return 'auth';
            }
            if ($station['TTS_SCENARIO'] == '') {
                return 'station';
            }
            // 1-100 on TV stations
            if ($command == 'setVolume' && in_array($station['PLATFORM'], array('magritte', 'monet'), true)) {
                $value *= 10;
            }
            $module->sendCommandToStationCloud($station, $command, $value); // gives no result
            $ok = true;
        } else {
            $ok = (bool)$module->sendCommandToStation($station, $command, $command == 'setVolume' ? $value / 10 : $value);
        }
    } catch (Throwable $e) {
        $ok = false;
    }
    DebMes('Yandex: ' . $station['TITLE'] . ', ' . $command . ($command == 'setVolume' ? ' = ' . $value : '') . ($ok ? '' : ': failed'), 'app_messages');
    return $ok ? '' : 'station';
}

// The yadevices module keeps no history: values of the sensors are written here every 5 minutes.
// Only changes and one record an hour; nothing while the device or the cycle of the module is off
define('MESSAGES_YANDEX_STEP', 300);
define('MESSAGES_YANDEX_BEAT', 3600);
define('MESSAGES_YANDEX_DAYS', 30);

function messagesYandexHistoryReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_yandex_history (ID int(10) unsigned NOT NULL auto_increment, CAP_ID int(10) NOT NULL DEFAULT '0',"
            . " VALUE float NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0', PRIMARY KEY (ID), KEY CAP_ID (CAP_ID, ADDED))");
        $ready = true;
    }
    return $ready;
}

// Every minute from processSubscription()
function messagesYandexRecord($config)
{
    if (messagesYandexAccess($config) == 'off' || (int)date('i') % (MESSAGES_YANDEX_STEP / 60) || !messagesYandexEnabled()) {
        return;
    }
    $state = messagesYandexState();
    if (!$state['live']) {
        return;
    }
    messagesYandexHistoryReady();
    $last = array();
    foreach (SQLSelect("SELECT h.CAP_ID, h.VALUE, h.ADDED FROM messages_yandex_history h JOIN (SELECT CAP_ID, MAX(ADDED) AS ADDED FROM messages_yandex_history"
        . " GROUP BY CAP_ID) l ON l.CAP_ID=h.CAP_ID AND l.ADDED=h.ADDED") as $row) {
        $last[$row['CAP_ID']] = $row;
    }
    $values = array();
    foreach (SQLSelect("SELECT c.ID, c.VALUE FROM yadevices_capabilities c LEFT JOIN yadevices_capabilities o ON o.YADEVICE_ID=c.YADEVICE_ID AND o.TITLE='devices.online'"
        . " WHERE c.TITLE LIKE 'devices.properties.float.%' AND c.VALUE!='' AND (o.ID IS NULL OR o.VALUE!='0')") as $row) {
        $old = isset($last[$row['ID']]) ? $last[$row['ID']] : array();
        if (is_numeric($row['VALUE']) && (empty($old) || abs($old['VALUE'] - $row['VALUE']) > 0.0001 * max(1, abs($row['VALUE'])) || time() - $old['ADDED'] >= MESSAGES_YANDEX_BEAT)) {
            $values[] = '(' . (int)$row['ID'] . ', ' . (float)$row['VALUE'] . ', ' . time() . ')';
        }
    }
    if (count($values)) {
        SQLExec("INSERT INTO messages_yandex_history (CAP_ID, VALUE, ADDED) VALUES " . implode(', ', $values));
    }
}

function messagesYandexCleanup()
{
    if (SQLSelectOne("SHOW TABLES LIKE 'messages_yandex_history'")) {
        SQLExec("DELETE FROM messages_yandex_history WHERE ADDED<" . (time() - MESSAGES_YANDEX_DAYS * 86400));
    }
}

// History of the property linked in the module, if MajorDoMo keeps it
function messagesYandexLinked($cap, $from)
{
    $points = array();
    if ($cap['LINKED_OBJECT'] != '' && $cap['LINKED_PROPERTY'] != '' && getHistoryValueId($cap['LINKED_OBJECT'] . '.' . $cap['LINKED_PROPERTY'])) {
        foreach (getHistory($cap['LINKED_OBJECT'] . '.' . $cap['LINKED_PROPERTY'], $from) as $row) {
            if (is_numeric($row['VALUE'])) {
                $points[] = array(strtotime($row['ADDED']), (float)$row['VALUE']);
            }
        }
    }
    return $points;
}

// Points of a sensor for the last hours: [time, value]; breaks in the own records are null values
function messagesYandexHistory($id, $hours)
{
    $hours = in_array($hours, array(24, 168, 720), true) ? $hours : 24;
    $cap = SQLSelectOne("SELECT * FROM yadevices_capabilities WHERE TITLE LIKE 'devices.properties.float.%' AND ID=" . (int)$id);
    if (empty($cap['ID'])) {
        return array('error' => 'not_found');
    }
    $now = time();
    $from = $now - $hours * 3600;
    $linked = true;
    $raw = messagesYandexLinked($cap, $from);
    if (count($raw) < 2) {
        $linked = false;
        $raw = array();
        messagesYandexHistoryReady();
        foreach (SQLSelect("SELECT ADDED, VALUE FROM messages_yandex_history WHERE CAP_ID=" . (int)$cap['ID'] . " AND ADDED>=$from ORDER BY ADDED") as $row) {
            $raw[] = array((int)$row['ADDED'], (float)$row['VALUE']);
        }
    }
    $res = array('from' => $from, 'to' => $now, 'points' => array(), 'unit' => messagesYandexUnit(preg_replace('/^.*\.float\./', '', $cap['TITLE'])), 'linked' => $linked ? 1 : 0);
    if (!count($raw)) {
        return $res;
    }
    $values = array_column($raw, 1);
    $res += array('min' => round(min($values), 2), 'max' => round(max($values), 2));
    // not more than 300 points: the average of every part
    $part = max(1, ($now - $from) / 300);
    $sum = array();
    foreach ($raw as $point) {
        $i = (int)(($point[0] - $from) / $part);
        if (!isset($sum[$i])) {
            $sum[$i] = array($point[0], 0, 0);
        }
        $sum[$i][1] += $point[1];
        $sum[$i][2]++;
    }
    $gap = MESSAGES_YANDEX_BEAT + 2 * MESSAGES_YANDEX_STEP + $part;
    $before = 0;
    foreach ($sum as $s) {
        if (!$linked && $before && $s[0] - $before > $gap) {
            $res['points'][] = array($before + MESSAGES_YANDEX_BEAT, null);
        }
        $before = $s[0];
        $res['points'][] = array($s[0], round($s[1] / $s[2], 2));
    }
    // the last value still holds
    if ($linked || $now - $before <= $gap) {
        $res['points'][] = array($now, round(end($values), 2));
    }
    return $res;
}
