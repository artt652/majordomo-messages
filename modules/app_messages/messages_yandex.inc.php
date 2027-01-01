<?php
/*
 * Devices of the Yandex smart home on the "Messages" page - from the yadevices module (sergejey/majordomo-yadevices).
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

// Group of the device type, the names and the order are in MESSAGES_YANDEX_TYPES
function messagesYandexType($type)
{
    $groups = array('sensor' => 'sensor|smart_meter', 'station' => 'station|smart_speaker', 'light' => 'light|dimmer', 'socket' => 'socket|switch|module',
        'climate' => 'thermostat|humidifier|purifier|ventilation', 'openable' => 'openable|curtain', 'media' => 'media_device', 'camera' => 'camera',
        'appliance' => 'vacuum_cleaner|washing_machine|dishwasher|cooking|iron|refrigerator|pet_');
    foreach ($groups as $group => $pattern) {
        if (preg_match('/' . $pattern . '/', $type)) {
            return $group;
        }
    }
    return 'other';
}

function messagesYandexTypes()
{
    $list = array();
    foreach (messagesYandexWords('MESSAGES_YANDEX_TYPES') as $key => $words) {
        $list[] = array('key' => $key, 'title' => $words[0]);
    }
    return $list;
}

function messagesYandexViewReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_yandex_view (ID int(10) unsigned NOT NULL auto_increment, OWNER varchar(50) NOT NULL DEFAULT '',"
            . " DATA text, PRIMARY KEY (ID), KEY OWNER (OWNER))");
        $ready = true;
    }
}

// Grouping and order of the devices: each user and each terminal has its own, as the pinned chats. $owner: user:ID or terminal:ID
// ($group - the default one); the Tuya chat uses the same table with "tuya:" before the owner
// group - room, type, none; sort - name, on, own; devices - IDs; groups - keys of rooms and types in the own order
// layout - tiles, rows; fav, hidden - IDs; fold - keys of the folded groups of the rows; cards - settings of the cards by the ID
function messagesYandexViewClean($data, $group = 'room')
{
    $data = is_array($data) ? $data : array();
    $view = array('group' => $group, 'sort' => 'name', 'devices' => array(), 'groups' => array('room' => array(), 'type' => array()),
        'layout' => 'tiles', 'fav' => array(), 'hidden' => array(), 'fold' => array());
    foreach (array('layout' => array('tiles', 'rows'), 'group' => array('room', 'type', 'none'), 'sort' => array('name', 'on', 'own')) as $key => $allowed) {
        if (isset($data[$key]) && in_array($data[$key], $allowed, true)) {
            $view[$key] = $data[$key];
        }
    }
    foreach (array('devices', 'fav', 'hidden') as $key) {
        foreach (isset($data[$key]) && is_array($data[$key]) ? array_slice($data[$key], 0, 2000) : array() as $id) {
            if (is_int($id)) {
                $view[$key][] = $id;
            }
        }
    }
    foreach (isset($data['fold']) && is_array($data['fold']) ? array_slice($data['fold'], 0, 200) : array() as $name) {
        if (is_string($name)) {
            $view['fold'][] = mb_substr($name, 0, 250, 'UTF-8');
        }
    }
    $cards = array();
    foreach (isset($data['cards']) && is_array($data['cards']) ? array_slice($data['cards'], 0, 1000, true) : array() as $id => $card) {
        $card = is_int($id) && is_array($card) ? messagesYandexCardClean($card) : array();
        if (count($card)) {
            $cards[$id] = $card;
        }
    }
    $view['cards'] = (object)$cards;
    foreach ($view['groups'] as $key => $list) {
        foreach (isset($data['groups'][$key]) && is_array($data['groups'][$key]) ? array_slice($data['groups'][$key], 0, 200) : array() as $name) {
            if (is_string($name)) {
                $view['groups'][$key][] = mb_substr($name, 0, 250, 'UTF-8');
            }
        }
    }
    return $view;
}

// size - tile, wide, full; icon; show - keys of the readings; graph - key of the reading; tap - open (instead of switching);
// ask - before switching off; quiet - not in "Needs attention"
function messagesYandexCardClean($data)
{
    $card = array();
    foreach (array('size' => '/^(tile|wide|full)$/D', 'icon' => '/^[a-z]{2,12}$/D', 'graph' => '/^[\w.\-]{1,80}$/uD', 'tap' => '/^open$/D') as $key => $pattern) {
        if (isset($data[$key]) && is_string($data[$key]) && preg_match($pattern, $data[$key])) {
            $card[$key] = $data[$key];
        }
    }
    foreach (isset($data['show']) && is_array($data['show']) ? array_slice($data['show'], 0, 3) : array() as $key) {
        if (is_string($key) && preg_match('/^[\w.\-]{1,80}$/uD', $key)) {
            $card['show'][] = $key;
        }
    }
    foreach (array('ask', 'quiet') as $key) {
        if (!empty($data[$key])) {
            $card[$key] = 1;
        }
    }
    return $card;
}

function messagesYandexView($owner, $group = 'room')
{
    messagesYandexViewReady();
    $row = $owner != '' ? SQLSelectOne("SELECT DATA FROM messages_yandex_view WHERE OWNER='" . DBSafe($owner) . "' ORDER BY ID DESC LIMIT 1") : array();
    return messagesYandexViewClean(!empty($row['DATA']) ? json_decode($row['DATA'], true) : array(), $group);
}

function messagesYandexViewSave($owner, $json)
{
    $data = json_encode(messagesYandexViewClean(json_decode((string)$json, true)));
    if ($owner == '' || strlen($data) > 60000) {
        return false;
    }
    messagesYandexViewReady();
    SQLExec("DELETE FROM messages_yandex_view WHERE OWNER='" . DBSafe($owner) . "'");
    $rec = array('OWNER' => $owner, 'DATA' => $data);
    return (bool)SQLInsert('messages_yandex_view', $rec);
}

// Values "no" and "yes" of what has two states: switches and event sensors. Clicks and vibration are moments, not states
function messagesYandexStates($title)
{
    if (preg_match('/^devices\.capabilities\.(on_off|toggle\..+)$/', $title)) {
        return array('0', '1');
    }
    $states = array('open' => array('closed', 'opened'), 'motion' => array('not_detected', 'detected'), 'smoke' => array('not_detected', 'detected'),
        'gas' => array('not_detected', 'detected'), 'water_leak' => array('dry', 'leak'), 'battery_level' => array('normal', 'low'),
        'water_level' => array('normal', 'low'), 'food_level' => array('normal', 'low'));
    $instance = preg_match('/^devices\.properties\.event\.(.+)$/', $title, $m) ? $m[1] : '';
    return isset($states[$instance]) ? $states[$instance] : array();
}

// Number for the history, null - nothing to write
function messagesYandexNumber($title, $value)
{
    $states = messagesYandexStates($title);
    if (empty($states)) {
        return (strpos($title, 'devices.properties.float.') === 0 && is_numeric($value)) ? (float)$value : null;
    }
    // a linked property may keep 0 and 1 instead of the words
    return (string)$value === '' ? null : ((string)$value === $states[0] || (is_numeric($value) && $value == 0) ? 0 : 1);
}

// Name of a reading or a control inside the device, the page keeps its settings by it
function messagesYandexCode($instance)
{
    return trim(preg_replace('/[^\w.\-]+/u', '_', (string)$instance), '_');
}

// What a reading means for the page: number - for the climate of the room, alert - something is wrong (state - it is so only now)
function messagesYandexMeaning($title, $value)
{
    $instance = preg_match('/^devices\.properties\.\w+\.(.+)$/', $title, $m) ? $m[1] : '';
    $res = array('key' => messagesYandexCode($instance));
    if (strpos($title, '.float.') !== false && is_numeric($value)) {
        if ($instance == 'temperature' || $instance == 'humidity') {
            $res['number'] = round((float)$value, 1);
            $res['kind'] = $instance;
        } elseif ($instance == 'battery_level' && $value <= MESSAGES_YANDEX_BATTERY) {
            $res['alert'] = 'level';
        }
    } elseif (preg_match('/^(open|smoke|gas|water_leak)$/', $instance) && messagesYandexNumber($title, $value) == 1) {
        $res['alert'] = 'state';
    } elseif (preg_match('/^(battery|water|food)_level$/', $instance) && messagesYandexNumber($title, $value) == 1) {
        $res['alert'] = 'level';
    }
    return $res;
}

function messagesYandexHasChart($cap)
{
    return messagesYandexNumber($cap['TITLE'], $cap['VALUE']) !== null ? (int)$cap['ID'] : 0;
}

// The module keeps the allowed values as a text for people: numbers and lists are taken from it
function messagesYandexControl($cap)
{
    if (!empty($cap['READONLY']) || !preg_match('/^devices\.capabilities\.(on_off|toggle|range|mode|color_setting)(?:\.(.+))?$/', $cap['TITLE'], $m)) {
        return array();
    }
    $instance = isset($m[2]) ? $m[2] : '';
    $allowed = (string)$cap['ALLOWPARAMS'];
    $control = array('id' => (int)$cap['ID'], 'type' => $m[1], 'key' => messagesYandexCode($instance), 'name' => messagesYandexName($instance), 'value' => (string)$cap['VALUE'], 'chart' => messagesYandexHasChart($cap));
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
    return array('key' => messagesYandexCode($instance), 'name' => messagesYandexName($instance), 'text' => messagesYandexValue($instance, $value));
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

// What the lamp shines with: kelvins or a color. Yandex names only the current mode, so it is the one updated last
function messagesYandexGlow($caps)
{
    $last = array();
    foreach ($caps as $cap) {
        if (strpos($cap['TITLE'], 'devices.capabilities.color_setting.') === 0 && (string)$cap['VALUE'] !== ''
            && (!count($last) || (string)$cap['UPDATED'] > (string)$last['UPDATED'])) {
            $last = $cap;
        }
    }
    if (!count($last)) {
        return array();
    }
    $value = (string)$last['VALUE'];
    $mode = substr($last['TITLE'], 35);
    if ($mode == 'temperature_k') {
        return $value > 0 ? array('k' => (int)$value) : array();
    }
    if ($mode == 'rgb') {
        return is_numeric($value) ? array('hex' => sprintf('#%06x', (int)$value & 0xffffff)) : array();
    }
    if ($mode == 'hsv') {
        $hsv = explode(',', $value);
        return count($hsv) == 3 ? array('hex' => messagesYandexHsv($hsv[0], $hsv[1])) : array();
    }
    if ($mode != 'color') {
        return array();
    }
    $white = array('fiery_white' => 1500, 'soft_white' => 2700, 'warm_white' => 3400, 'white' => 4500, 'daylight' => 5600, 'cold_white' => 6500, 'misty_white' => 7500, 'heavenly_white' => 9000);
    $colors = array('red' => array(0, 90), 'coral' => array(10, 70), 'orange' => array(27, 90), 'yellow' => array(50, 85), 'lime' => array(75, 85), 'green' => array(120, 75), 'emerald' => array(155, 80),
        'turquoise' => array(175, 75), 'cyan' => array(190, 70), 'blue' => array(225, 80), 'moonlight' => array(231, 20), 'lavender' => array(255, 45), 'violet' => array(270, 75), 'purple' => array(290, 75),
        'orchid' => array(305, 60), 'raspberry' => array(340, 75), 'mauve' => array(330, 40));
    return isset($white[$value]) ? array('k' => $white[$value]) : (isset($colors[$value]) ? array('hex' => messagesYandexHsv($colors[$value][0], $colors[$value][1])) : array());
}

// Brightness is a control of its own, the color is always full
function messagesYandexHsv($h, $s)
{
    $s = max(0, min(100, (float)$s)) / 100;
    $hex = '#';
    foreach (array(5, 3, 1) as $n) {
        $k = fmod($n + fmod(max(0, (float)$h), 360) / 60, 6);
        $hex .= sprintf('%02x', round(255 * (1 - $s * max(0, min($k, 4 - $k, 1)))));
    }
    return $hex;
}

function messagesYandexDevices()
{
    $stations = $caps = $list = array();
    foreach (SQLSelect("SELECT * FROM yastations") as $row) {
        $stations[$row['IOT_ID']] = $row;
    }
    foreach (SQLSelect("SELECT ID, YADEVICE_ID, TITLE, VALUE, READONLY, ALLOWPARAMS, UPDATED FROM yadevices_capabilities ORDER BY ID") as $row) {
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
            'type' => messagesYandexType(!empty($station) ? 'station' : (string)$row['DEVICE_TYPE']),
            'icon' => messagesYandexIcon(!empty($station) ? 'station' : (string)$row['DEVICE_TYPE']), 'online' => !empty($station['IS_ONLINE']) ? 1 : 0,
            'controls' => array(), 'sensors' => array());
        foreach (isset($caps[$row['ID']]) ? $caps[$row['ID']] : array() as $cap) {
            if (in_array($cap['TITLE'], array('devices.online', 'local.online'), true)) {
                $device['online'] = ($device['online'] || $cap['VALUE'] == 1) ? 1 : 0;
            } elseif (preg_match('/^devices\.properties\.\w+\.(.+)$/', $cap['TITLE'], $m)) {
                if ((string)$cap['VALUE'] !== '' && $m[1] != 'unknown') {
                    $device['sensors'][] = array('name' => messagesYandexName($m[1]), 'text' => messagesYandexValue($m[1], $cap['VALUE']),
                        'chart' => messagesYandexHasChart($cap)) + messagesYandexMeaning($cap['TITLE'], $cap['VALUE']);
                }
            } elseif ($control = messagesYandexControl($cap)) {
                if ($control['type'] == 'on_off') {
                    $device['on'] = $control;
                } else {
                    $device['controls'][] = $control;
                }
            } elseif ($info = messagesYandexInfo($cap)) {
                $device['sensors'][] = $info + array('chart' => messagesYandexHasChart($cap));
            }
        }
        if ($glow = messagesYandexGlow(isset($caps[$row['ID']]) ? $caps[$row['ID']] : array())) {
            $device['glow'] = $glow;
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

// The yadevices module keeps no history: numbers are written here every 5 minutes, states (on/off, open/closed) every minute.
// Only changes and one record an hour; nothing while the device or the cycle of the module is off
define('MESSAGES_YANDEX_STEP', 300);
define('MESSAGES_YANDEX_BEAT', 3600);
define('MESSAGES_YANDEX_DAYS', 30);
define('MESSAGES_YANDEX_BATTERY', 15); // percent: less is "Needs attention"
define('MESSAGES_YANDEX_DIR', 'cms/cached/yandex_charts');

// $table: messages_yandex_history or messages_tuya_history
function messagesYandexHistoryReady($table = 'messages_yandex_history')
{
    static $ready = array();
    if (empty($ready[$table])) {
        SQLExec("CREATE TABLE IF NOT EXISTS $table (ID int(10) unsigned NOT NULL auto_increment, CAP_ID int(10) NOT NULL DEFAULT '0',"
            . " VALUE float NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0', PRIMARY KEY (ID), KEY CAP_ID (CAP_ID, ADDED))");
        $ready[$table] = true;
    }
}

// The last record of everything: CAP_ID => row
function messagesYandexHistoryLast($table = 'messages_yandex_history')
{
    messagesYandexHistoryReady($table);
    $last = array();
    foreach (SQLSelect("SELECT h.CAP_ID, h.VALUE, h.ADDED FROM $table h JOIN (SELECT CAP_ID, MAX(ADDED) AS ADDED FROM $table"
        . " GROUP BY CAP_ID) l ON l.CAP_ID=h.CAP_ID AND l.ADDED=h.ADDED ORDER BY h.ID") as $row) {
        $last[$row['CAP_ID']] = $row;
    }
    return $last;
}

// Every minute from processSubscription()
function messagesYandexRecord($config)
{
    if (messagesYandexAccess($config) == 'off' || !messagesYandexEnabled()) {
        return;
    }
    $state = messagesYandexState();
    if (!$state['live']) {
        return;
    }
    $now = time();
    $numbers = (int)date('i') % (MESSAGES_YANDEX_STEP / 60) == 0;
    $last = messagesYandexHistoryLast();
    $values = array();
    foreach (SQLSelect("SELECT c.ID, c.TITLE, c.VALUE, c.UPDATED, d.UPDATED AS REFRESHED FROM yadevices_capabilities c JOIN yadevices d ON d.ID=c.YADEVICE_ID"
        . " LEFT JOIN yadevices_capabilities o ON o.YADEVICE_ID=c.YADEVICE_ID AND o.TITLE='devices.online' WHERE c.VALUE!='' AND (o.ID IS NULL OR o.VALUE!='0')"
        . " AND (" . ($numbers ? "c.TITLE LIKE 'devices.properties.float.%' OR " : '') . "c.TITLE LIKE 'devices.properties.event.%'"
        . " OR c.TITLE='devices.capabilities.on_off' OR c.TITLE LIKE 'devices.capabilities.toggle.%')") as $row) {
        $value = messagesYandexNumber($row['TITLE'], $row['VALUE']);
        if ($value === null) {
            continue;
        }
        $old = isset($last[$row['ID']]) ? $last[$row['ID']] : array();
        $changed = empty($old) || abs($old['VALUE'] - $value) > 0.0001 * max(1, abs($value));
        $at = $now;
        if (!empty($old) && count(messagesYandexStates($row['TITLE']))) {
            // the module keeps the time of the last change, a full refresh of the list sets it too
            $updated = (int)strtotime($row['UPDATED']);
            if ($updated > $old['ADDED'] + 1 && $updated <= $now) {
                if ($changed) {
                    $at = $updated;
                } elseif ($updated - (int)strtotime($row['REFRESHED']) > 5) {
                    // changed and came back between the checks
                    $values[] = '(' . (int)$row['ID'] . ', ' . (1 - $value) . ', ' . ($updated - 1) . ')';
                    $at = $updated;
                    $changed = true;
                }
            }
        }
        if ($changed || $now - $old['ADDED'] >= MESSAGES_YANDEX_BEAT) {
            $values[] = '(' . (int)$row['ID'] . ', ' . str_replace(',', '.', (string)$value) . ', ' . $at . ')';
        }
    }
    if (count($values)) {
        SQLExec("INSERT INTO messages_yandex_history (CAP_ID, VALUE, ADDED) VALUES " . implode(', ', $values));
    }
}

function messagesYandexCleanup()
{
    foreach (array('messages_yandex_history', 'messages_tuya_history', 'messages_mqttd_history') as $table) {
        if (SQLSelectOne("SHOW TABLES LIKE '$table'")) {
            SQLExec("DELETE FROM $table WHERE ADDED<" . (time() - MESSAGES_YANDEX_DAYS * 86400));
        }
    }
    foreach ((array)glob(ROOT . MESSAGES_YANDEX_DIR . '/*', GLOB_ONLYDIR) as $dir) {
        if (filemtime($dir) < time() - 86400) {
            array_map('unlink', (array)glob($dir . '/*'));
            @rmdir($dir);
        }
    }
}

// History of the property linked in the module, if MajorDoMo keeps it. $number($cap, $value) - a number or null
function messagesYandexLinked($cap, $from, $to, $number)
{
    $points = array();
    if ($cap['LINKED_OBJECT'] != '' && $cap['LINKED_PROPERTY'] != '' && getHistoryValueId($cap['LINKED_OBJECT'] . '.' . $cap['LINKED_PROPERTY'])) {
        foreach (getHistory($cap['LINKED_OBJECT'] . '.' . $cap['LINKED_PROPERTY'], $from, $to) as $row) {
            $value = call_user_func($number, $cap, $row['VALUE']);
            if ($value !== null) {
                $points[] = array(strtotime($row['ADDED']), $value);
            }
        }
    }
    return $points;
}

// Records of the period: from, to, linked, raw - [time, value]
function messagesYandexRecords($cap, $hours, $states, $table, $number)
{
    $now = time();
    $from = $now - (in_array($hours, array(1, 3, 6, 12, 24, 72, 168, 336, 720), true) ? $hours : 24) * 3600;
    $linked = true;
    $raw = messagesYandexLinked($cap, $from, 0, $number);
    // the last record before the period: a state can last for days, a number - for longer than a short period
    $before = messagesYandexLinked($cap, $from - ($states ? 7 : 1) * 86400, $from - 1, $number);
    if (!count($raw) && !count($before)) {
        $linked = false;
        messagesYandexHistoryReady($table);
        $since = $from - MESSAGES_YANDEX_BEAT - 2 * MESSAGES_YANDEX_STEP;
        foreach (SQLSelect("SELECT ADDED, VALUE FROM $table WHERE CAP_ID=" . (int)$cap['ID'] . " AND ADDED>=$since ORDER BY ADDED, ID") as $row) {
            if ($row['ADDED'] < $from) {
                $before = array(array((int)$row['ADDED'], (float)$row['VALUE']));
            } else {
                $raw[] = array((int)$row['ADDED'], (float)$row['VALUE']);
            }
        }
    }
    if (count($before)) {
        $before = end($before);
        array_unshift($raw, array($from, $before[1]));
    }
    return array('from' => $from, 'to' => $now, 'linked' => $linked, 'raw' => $raw);
}

// Records of a sensor or a switch with states (words "no" and "yes"), unit, title and file (its name); array() - not found
function messagesYandexRaw($id, $hours)
{
    $cap = SQLSelectOne("SELECT c.*, d.TITLE AS DEVICE FROM yadevices_capabilities c JOIN yadevices d ON d.ID=c.YADEVICE_ID WHERE c.ID=" . (int)$id);
    $states = !empty($cap['ID']) ? messagesYandexStates($cap['TITLE']) : array();
    if (empty($cap['ID']) || (empty($states) && strpos($cap['TITLE'], 'devices.properties.float.') !== 0)) {
        return array();
    }
    $instance = messagesYandexInstance($cap['TITLE']);
    $words = array();
    foreach ($states as $value) {
        $words[] = $states[1] === '1' ? messagesLang($value ? 'MESSAGES_YANDEX_ON' : 'MESSAGES_YANDEX_OFF') : messagesYandexValue($instance, $value);
    }
    $name = $instance == 'on_off' ? '' : messagesYandexName(preg_replace('/^toggle\./', '', $instance));
    return messagesYandexRecords($cap, $hours, count($states) > 0, 'messages_yandex_history', 'messagesYandexCapNumber')
        + array('states' => $words, 'unit' => messagesYandexUnit(preg_replace('/^.*\./', '', $cap['TITLE'])),
            'title' => $cap['DEVICE'] . ($name != '' ? ' - ' . $name : ''), 'file' => $instance);
}

function messagesYandexCapNumber($cap, $value)
{
    return messagesYandexNumber($cap['TITLE'], $value);
}

function messagesYandexInstance($title)
{
    return preg_replace('/^devices\.(properties\.\w+|capabilities)\./', '', $title);
}

// Points for the chart: [time, value]; breaks in the own records are null values
function messagesYandexHistory($data)
{
    if (empty($data)) {
        return array('error' => 'not_found');
    }
    $raw = $data['raw'];
    $linked = $data['linked'];
    $from = $data['from'];
    $now = $data['to'];
    $res = array('from' => $from, 'to' => $now, 'points' => array(), 'unit' => $data['unit'], 'linked' => $linked ? 1 : 0);
    if (count($data['states'])) {
        return messagesYandexStateHistory($data, array('unit' => '', 'states' => $data['states'], 'min' => 0, 'max' => 1) + $res);
    }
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

// Two states: every change, how long "yes" lasted (seconds) and how many times it came
function messagesYandexStateHistory($data, $res)
{
    $res += array('active' => 0, 'times' => 0);
    $gap = MESSAGES_YANDEX_BEAT + 2 * MESSAGES_YANDEX_STEP;
    $points = array();
    $last = null; // time of the last record
    $value = null;
    foreach ($data['raw'] as $point) {
        $broken = $last !== null && !$data['linked'] && $point[0] - $last > $gap;
        if ($last !== null && $value) {
            $res['active'] += $broken ? MESSAGES_YANDEX_BEAT : $point[0] - $last;
        }
        if ($broken) {
            $points[] = array($last + MESSAGES_YANDEX_BEAT, null);
            $value = null;
        }
        if ($point[1] && $value === 0) {
            $res['times']++;
        }
        if ($value === null || $value !== (int)$point[1]) {
            $points[] = array($point[0], (int)$point[1]);
        }
        $value = (int)$point[1];
        $last = $point[0];
    }
    if ($last !== null) {
        $end = ($data['linked'] || $data['to'] - $last <= $gap) ? $data['to'] : $last + MESSAGES_YANDEX_BEAT;
        $res['active'] += $value ? $end - $last : 0;
        $points[] = array($end, $value);
    }
    // too many changes for the width of the chart: "yes" if it was at least once in the part
    if (count($points) > 1500) {
        $part = ($data['to'] - $data['from']) / 500;
        $thin = array();
        foreach ($points as $i => $point) {
            $key = (int)(($point[0] - $data['from']) / $part);
            $held = $i ? $points[$i - 1][1] : null;
            if (!isset($thin[$key])) {
                $thin[$key] = array((int)($data['from'] + $key * $part), $point[1] === null ? null : max((int)$held, $point[1]));
            } elseif ($point[1] !== null) {
                $thin[$key][1] = max((int)$thin[$key][1], $point[1]);
            }
            $thin[$key + 1] = array((int)($data['from'] + ($key + 1) * $part), $point[1]);
        }
        $points = array_values($thin);
    }
    $res['points'] = $points;
    return $res;
}

// A new folder with a name that cannot be guessed: files are downloaded by a plain link, also from Telegram and the Android app
function messagesYandexFolder()
{
    $dir = MESSAGES_YANDEX_DIR . '/' . md5(uniqid('', true) . mt_rand());
    return (is_dir(ROOT . $dir) || @mkdir(ROOT . $dir, 0777, true)) ? $dir . '/' : '';
}

function messagesYandexFileName($data)
{
    return (!empty($data['file']) ? preg_replace('/\W+/', '_', $data['file']) : 'chart') . date('_Y-m-d_H-i');
}

// The history of a Bluetooth sensor is kept in the phone and comes with the request: {states: [no, yes] or [], raw: [[time, value], ...]}
function messagesBluetoothData($title, $unit, $json)
{
    $data = strlen($json) <= 4 * 1024 * 1024 ? json_decode($json, true) : null;
    $line = function ($text) {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', is_string($text) ? $text : '')), 0, 100, 'UTF-8');
    };
    $res = array('title' => $line($title), 'unit' => $line($unit), 'states' => array(), 'raw' => array(), 'file' => 'bluetooth');
    if (isset($data['states']) && is_array($data['states']) && count($data['states']) == 2) {
        $res['states'] = array_map($line, array_values($data['states']));
    }
    foreach (isset($data['raw']) && is_array($data['raw']) ? $data['raw'] : array() as $point) {
        if (isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
            $res['raw'][] = array((int)$point[0], (float)$point[1]);
        }
    }
    return $res;
}

// All records of the period, not averaged. Returns the path from the site root or ''
function messagesYandexCsv($data)
{
    $dir = !empty($data['raw']) ? messagesYandexFolder() : '';
    if ($dir == '') {
        return '';
    }
    // spreadsheets with these languages expect a decimal comma
    $comma = defined('SETTINGS_SITE_LANGUAGE') && in_array(SETTINGS_SITE_LANGUAGE, array('ru', 'ua'), true);
    $title = str_replace('"', '""', $data['title'] . ($data['unit'] != '' && !$data['states'] ? ', ' . $data['unit'] : ''));
    // a cell must not start a formula
    $text = "\xEF\xBB\xBF" . messagesLang('MESSAGES_YANDEX_TIME') . ($comma ? ';' : ',') . '"' . (preg_match('/^[=+\-@]/', $title) ? "'" : '') . $title . "\"\r\n";
    foreach ($data['raw'] as $point) {
        $value = count($data['states']) ? $data['states'][$point[1] ? 1 : 0] : (string)round($point[1], 3);
        $text .= date('Y-m-d H:i:s', $point[0]) . ($comma ? ';' . str_replace('.', ',', $value) : ',' . str_replace(',', '.', $value)) . "\r\n";
    }
    $path = $dir . messagesYandexFileName($data) . '.csv';
    return @file_put_contents(ROOT . $path, $text) ? $path : '';
}

// The page draws the picture; $file - an item of $_FILES. Returns the path from the site root or ''
function messagesYandexPicture($data, $file)
{
    $info = (!empty($file['tmp_name']) && is_uploaded_file($file['tmp_name']) && (int)$file['size'] <= 3 * 1024 * 1024) ? @getimagesize($file['tmp_name']) : false;
    if (!$info || $info[2] != IMAGETYPE_PNG || $info[0] > 4000 || $info[1] > 4000) {
        return '';
    }
    $dir = messagesYandexFolder();
    $path = $dir . messagesYandexFileName($data) . '.png';
    return ($dir != '' && move_uploaded_file($file['tmp_name'], ROOT . $path)) ? $path : '';
}
