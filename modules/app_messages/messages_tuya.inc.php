<?php
/*
 * Tuya devices on the "Messages" page - from the tuya module (fandaymon/majordomo-tuya).
 * The module is used as it is: its tables are read, commands go through its own methods, the states are updated
 * by its cycles. The page is common with the Yandex devices. Keys and addresses of the devices never leave the server.
 */

function messagesTuyaEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = is_file(DIR_MODULES . 'tuya/tuya.class.php') && SQLSelectOne("SHOW TABLES LIKE 'tudevices'")
            && SQLSelectOne("SHOW TABLES LIKE 'tucommands'") && SQLSelectOne("SHOW TABLES LIKE 'turange'")
            && SQLSelectOne("SHOW TABLES LIKE 'tuvalues'") && messagesTuyaCount();
    }
    return $enabled;
}

// Who has the chat: users of MajorDoMo (by default: the devices are controlled from it), all, admins, off
function messagesTuyaAccess($config)
{
    $access = isset($config['MESSAGES_TUYA_ACCESS']) ? (string)$config['MESSAGES_TUYA_ACCESS'] : '';
    return in_array($access, array('all', 'admins', 'off'), true) ? $access : 'users';
}

function messagesTuyaAllowed($config, $user_id, $is_admin)
{
    $access = messagesTuyaAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesTuyaEnabled();
}

function messagesTuyaCount()
{
    $row = SQLSelectOne("SELECT COUNT(*) AS TOTAL FROM tudevices");
    return (int)$row['TOTAL'];
}

function messagesTuyaModule()
{
    static $module = null;
    if ($module === null) {
        include_once(DIR_MODULES . 'tuya/tuya.class.php');
        $module = new tuya();
        $module->getConfig();
    }
    return $module;
}

// Where the states come from, by STATUS of a device: 0 - the cloud, 1 - the local network, 2 - MQTT of the IoT platform
function messagesTuyaCycles()
{
    static $live = null;
    if ($live === null) {
        $row = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='tuya'");
        $config = !empty($row['DATA']) ? @unserialize($row['DATA']) : array();
        $wait = 90 + (isset($config['TUYA_WEB_INTERVAL']) ? (int)$config['TUYA_WEB_INTERVAL'] : 0);
        $live = array(
            !empty($config['TUYA_WEB']) && time() - (int)gg('cycle_tuyaRun') < $wait,
            // one round asks every device and can take long when some of them are off
            time() - (int)gg('cycle_local_tuyaRun') < 180 + (isset($config['TUYA_LOCAL_INTERVAL']) ? (int)$config['TUYA_LOCAL_INTERVAL'] : 0),
            !empty($config['TUYA_IOT']) && time() - (int)gg('cycle_tuya_iotRun') < 90,
            'auth' => empty($config['TUYA_WEB']) || !empty($config['TUYA_SID'])
        );
    }
    return $live;
}

// auth - signed in to the cloud (if it is used), live - all cycles that the devices need are working
function messagesTuyaState()
{
    $cycles = messagesTuyaCycles();
    $live = 1;
    foreach (SQLSelect("SELECT DISTINCT STATUS FROM tudevices WHERE TYPE!='scene' OR TYPE IS NULL") as $row) {
        if (isset($cycles[(int)$row['STATUS']]) && !$cycles[(int)$row['STATUS']]) {
            $live = 0;
        }
    }
    return array('auth' => $cycles['auth'] ? 1 : 0, 'live' => $live);
}

// Code of a data point without the version, and its number: switch_2 => switch, 2; bright_value_v2 => bright_value
function messagesTuyaCode($cmd)
{
    $code = trim((string)$cmd['ALIAS']);
    if (preg_match('/^\d+_([vaw])$/', $cmd['TITLE'], $m)) {
        return array(strtr($m[1], array('v' => 'V', 'a' => 'A', 'w' => 'W')), '');
    }
    if ($code == '') {
        $code = (string)$cmd['TITLE'];
    }
    $code = preg_replace('/_v2$/', '', $code);
    $words = messagesYandexWords('MESSAGES_TUYA_NAMES');
    if (!isset($words[$code]) && preg_match('/^(.*\D)_?(\d+)$/', $code, $m)) {
        return array(rtrim($m[1], '_'), $m[2]);
    }
    return array($code, '');
}

function messagesTuyaName($cmd)
{
    list($code, $number) = messagesTuyaCode($cmd);
    $words = messagesYandexWords('MESSAGES_TUYA_NAMES');
    $name = isset($words[$code]) ? $words[$code][0] : (is_numeric($code) ? 'DP ' . $code : ucfirst(str_replace('_', ' ', $code)));
    return $name . ($number != '' ? ' ' . $number : '');
}

function messagesTuyaUnit($cmd)
{
    $unit = mb_substr(trim(strip_tags(str_replace(array('℃', '·', ';', '='), array('°C', '', '', ''), (string)$cmd['VALUE_UNIT']))), 0, 10, 'UTF-8');
    $words = messagesYandexWords('MESSAGES_TUYA_UNITS');
    if (isset($words[strtolower($unit)])) {
        return $words[strtolower($unit)][0];
    }
    list($code) = messagesTuyaCode($cmd);
    $words = messagesYandexWords('MESSAGES_TUYA_NAMES');
    return $unit == '' && isset($words[$code][1]) ? $words[$code][1] : $unit;
}

// The word of a value: "code.value", then the value itself, also among the words of the Yandex devices
function messagesTuyaWord($code, $value)
{
    foreach (array('MESSAGES_TUYA_VALUES' => array($code . '.' . $value, $value), 'MESSAGES_YANDEX_VALUES' => array($value)) as $list => $keys) {
        $words = messagesYandexWords($list);
        foreach ($keys as $key) {
            if (isset($words[$key])) {
                return $words[$key][0];
            }
        }
    }
    return str_replace('_', ' ', (string)$value);
}

// The module divides the numbers when it gets them: the raw value is the shown one multiplied by this
function messagesTuyaFactor($cmd)
{
    if ((int)$cmd['VALUE_SCALE'] != 0) {
        return pow(10, (int)$cmd['VALUE_SCALE']);
    }
    return (!empty($cmd['DIVIDEDBY10']) ? 10 : 1) * (!empty($cmd['DIVIDEDBY2']) ? 2 : 1) * (!empty($cmd['DIVIDEDBY100']) ? 100 : 1);
}

// Service data: coefficients of the meter, tests, packed schedules and scenes
function messagesTuyaHidden($code)
{
    return (bool)preg_match('/^(\w+_coe|test_bit|scene_data|music_data|control_data|debug_data|cycle_time|random_time|switch_inching|cycle_timer|random_timer|remote_(add|list|register)|sync_\w+|online)$/', $code);
}

// Only numbered data points and the common switch "state" can be changed, and only those that the device lets change
function messagesTuyaWritable($cmd)
{
    return ($cmd['TITLE'] == 'state' || ctype_digit((string)$cmd['TITLE'])) && strpos((string)$cmd['MODE'], 'w') !== false;
}

// Values "no" and "yes" of what has two states: switches, contacts, motion, leaks
function messagesTuyaStates($cmd)
{
    if ($cmd['VALUE_TYPE'] == 'bool' || $cmd['TITLE'] == 'state') {
        return array('0', '1');
    }
    list($code) = messagesTuyaCode($cmd);
    if ($cmd['VALUE_TYPE'] != 'enum' || messagesTuyaWritable($cmd) || !preg_match('/^(pir|.*(sensor|presence|contact|motion|smoke|gas|watersensor|alarm|leak).*)$/', $code)) {
        return array();
    }
    $no = 'none';
    $yes = array();
    foreach ($cmd['RANGE'] as $value) {
        if (in_array($value, array('none', 'normal', '0', 'no'), true)) {
            $no = $value;
        } else {
            $yes[] = $value;
        }
    }
    return count($yes) == 1 ? array($no, $yes[0]) : array();
}

// Number for the history, null - nothing to write
function messagesTuyaNumber($cmd, $value)
{
    if ((string)$value === '') {
        return null;
    }
    $states = messagesTuyaStates($cmd);
    if (count($states)) {
        // a linked property may keep 0 and 1 instead of the words
        return (string)$value === $states[0] || (is_numeric($value) && $value == 0 && $states[1] !== '0') ? 0 : 1;
    }
    list($code) = messagesTuyaCode($cmd);
    return $cmd['VALUE_TYPE'] != 'enum' && !messagesTuyaWritable($cmd) && is_numeric($value) && !messagesTuyaHidden($code)
        && !in_array($cmd['VALUE_TYPE'], array('bitmap', 'raw', 'string'), true) ? (float)$value : null;
}

function messagesTuyaChart($cmd)
{
    return messagesTuyaNumber($cmd, $cmd['VALUE']) !== null ? (int)$cmd['ID'] : 0;
}

// HSV of Tuya (three forms) to RRGGBB, '' - unknown
function messagesTuyaColor($value)
{
    $value = trim((string)$value);
    if (preg_match('/^[0-9a-f]{6}$/i', $value)) {
        return strtolower($value);
    }
    if ($value != '' && $value[0] == '{') {
        $hsv = json_decode($value, true);
        $value = isset($hsv['h'], $hsv['s'], $hsv['v']) ? sprintf('%04x%04x%04x', $hsv['h'], $hsv['s'], $hsv['v']) : '';
    }
    return preg_match('/^([0-9a-f]{12}|[0-9a-f]{14})$/i', $value) ? strtolower(substr(messagesTuyaModule()->Tuya_to_RGB($value), 0, 6)) : '';
}

// What can be changed: toggle, range, list, buttons, color; array() - nothing
function messagesTuyaControl($cmd)
{
    list($code, $number) = messagesTuyaCode($cmd);
    if (!messagesTuyaWritable($cmd) || messagesTuyaHidden($code)) {
        return array();
    }
    $value = (string)$cmd['VALUE'];
    $control = array('id' => (int)$cmd['ID'], 'type' => 'toggle', 'key' => messagesYandexCode($code . $number), 'name' => messagesTuyaName($cmd), 'value' => $value, 'chart' => messagesTuyaChart($cmd));
    // parts of one lamp: the window of the color puts them together
    $parts = array('work_mode' => 'mode', 'bright_value' => 'bright', 'temp_value' => 'temp');
    if (isset($parts[$code]) && $number == '') {
        $control['part'] = $parts[$code];
    }
    if ($cmd['VALUE_TYPE'] == 'bool' || $cmd['TITLE'] == 'state') {
        return $control;
    }
    if (strpos($code, 'colour_data') === 0 || !empty($cmd['COLOR_CONVERT'])) {
        $color = messagesTuyaColor($value);
        return array_merge($control, array('type' => 'color', 'value' => $color == '' ? '' : '#' . $color));
    }
    if ($cmd['VALUE_TYPE'] == 'enum') {
        $items = array();
        foreach ($cmd['RANGE'] as $item) {
            $items[] = array('value' => $item, 'title' => messagesTuyaWord($code, $item));
        }
        // the state of a curtain command says nothing: the same one may be needed again
        return count($items) ? array_merge($control, array('type' => preg_match('/^(\w+_)?control$/', $code) ? 'buttons' : 'list', 'items' => $items)) : array();
    }
    if ($cmd['VALUE_TYPE'] != 'value' || !is_numeric($cmd['VALUE_MIN']) || !is_numeric($cmd['VALUE_MAX']) || $cmd['VALUE_MIN'] >= $cmd['VALUE_MAX']) {
        return array();
    }
    list($by, $step, $unit) = messagesTuyaScale($cmd);
    return array_merge($control, array('type' => 'range', 'value' => is_numeric($value) ? (string)round($value * messagesTuyaFactor($cmd) / $by, 2) : '',
        'min' => ceil(round($cmd['VALUE_MIN'] / $by / $step, 4)) * $step, 'max' => floor(round($cmd['VALUE_MAX'] / $by / $step, 4)) * $step, 'step' => $step, 'unit' => $unit));
}

// How a number is shown on a slider: raw value of one unit, step, unit
function messagesTuyaScale($cmd)
{
    list($code) = messagesTuyaCode($cmd);
    // brightness and warmth are 10-1000 or 25-255: percent is clearer
    if (preg_match('/^(bright|temp)_value$/', $code) && $cmd['VALUE_MAX'] > 100) {
        return array($cmd['VALUE_MAX'] / 100, 1, '%');
    }
    if (preg_match('/^countdown/', $code) && $cmd['VALUE_MAX'] >= 3600) {
        return array(60, 1, messagesLang('MESSAGES_YANDEX_MINUTE'));
    }
    $by = messagesTuyaFactor($cmd);
    return array($by, max(0.01, round(1 / $by, 2)), messagesTuyaUnit($cmd));
}

// What can only be seen
function messagesTuyaSensor($cmd)
{
    list($code) = messagesTuyaCode($cmd);
    $value = (string)$cmd['VALUE'];
    if ($value === '' || mb_strlen($value, 'UTF-8') > 40 || messagesTuyaHidden($code) || in_array($cmd['VALUE_TYPE'], array('raw', 'string'), true)
        || !empty($cmd['POWER_METER']) || !empty($cmd['SPLIT'])) {
        return array();
    }
    if ($cmd['VALUE_TYPE'] == 'bitmap') {
        if ((int)$value == 0) {
            return array(); // no faults
        }
        $text = '0x' . dechex((int)$value);
    } elseif ($cmd['VALUE_TYPE'] == 'bool') {
        $words = messagesYandexWords('MESSAGES_TUYA_VALUES');
        $text = isset($words[$code . '.' . (int)$value]) ? $words[$code . '.' . (int)$value][0] : messagesLang($value ? 'MESSAGES_TUYA_YES' : 'MESSAGES_TUYA_NO');
    } elseif (is_numeric($value) && $cmd['VALUE_TYPE'] != 'enum') {
        $unit = messagesTuyaUnit($cmd);
        $text = round((float)$value, 2) . ($unit != '' ? ' ' . $unit : '');
    } else {
        $text = messagesTuyaWord($code, $value);
    }
    return array('name' => messagesTuyaName($cmd), 'text' => $text, 'chart' => messagesTuyaChart($cmd)) + messagesTuyaMeaning($cmd);
}

// As messagesYandexMeaning()
function messagesTuyaMeaning($cmd)
{
    list($code, $number) = messagesTuyaCode($cmd);
    $value = (string)$cmd['VALUE'];
    $res = array('key' => messagesYandexCode($code . $number));
    if (is_numeric($value) && $cmd['VALUE_TYPE'] != 'enum' && $cmd['VALUE_TYPE'] != 'bool' && $cmd['VALUE_TYPE'] != 'bitmap') {
        if (preg_match('/^(va_)?(temperature|humidity)$|^(temp|humidity)_current$|^(current_temperature|humidity_value)$/', $code)) {
            $res['number'] = round((float)$value, 1);
            $res['kind'] = strpos($code, 'humidity') === false ? 'temperature' : 'humidity';
        } elseif (preg_match('/^((va_)?battery|battery_percentage|residual_electricity)$/', $code) && $value <= MESSAGES_YANDEX_BATTERY) {
            $res['alert'] = 'level';
        }
    } elseif ($code == 'battery_state' ? $value == 'low' : $cmd['VALUE_TYPE'] == 'bitmap') {
        $res['alert'] = 'level'; // a zero bitmap is not shown at all
    } elseif (preg_match('/^(doorcontact(_state)?|(smoke|gas|co|ch4|watersensor|water)_(sensor_)?(status|state)|watersensor_state|temper_alarm)$/', $code) && messagesTuyaNumber($cmd, $value) == 1) {
        $res['alert'] = 'state';
    }
    return $res;
}

// Group (the names are in MESSAGES_TUYA_TYPES) and icon by the category of the device, unknown ones - by what they can do
function messagesTuyaType($type, $ir, $codes)
{
    $type = preg_replace('/^(wf|zig|sub|sig|infrared)_/', '', strtolower($type));
    $list = array(
        'scene' => array('scene', '🎬'), 'remote' => array('wnykq|hwktwkq|rf_?\w*|remote|wsdykq|ykq', '🎛️'),
        'light' => array('dj|dd|dc|xdd|fwd|fsd|gyd|tyndj|tgq|tgkg|light|dimmer|sxd|bzyd', '💡'), 'openable' => array('cl|clkg|cover|curtain|mc|ckmkzq|ms|jtmspro|bxx|lock|mcs', '🚪'),
        'sensor' => array('wsdcg|pir|sj|ywbj|rqbj|co2bj|cobj|pm2?5|ldcg|qxj|hps|zd|jqbj|voc|sos|ylcg|zndb|dlq|ywcgq|jwbj|cgq\w*|sensor', '📟'),
        'climate' => array('wk|wkf|qn|kt|ktkzq|fs|fsd|jsq|cs|kj|xfj|rs|dbl|climate|thermostat|fan|heater|wkcz', '🌡️'),
        'socket' => array('cz|pc|kg|tdq|cjkg|switch|socket|outlet|qjdcz|wxkg|cwysj_kg|ggq|sfkzq', '🔌'), 'camera' => array('sp|sp_\w+|camera|ipc', '📹'),
        'media' => array('tv|yx|media\w*', '📺'), 'appliance' => array('sd|cwwsq|cwysj|cwtswsq|bh|xy|kfj|mb|mzj|xyj|gyj|xwj|ggj|cn|bx|ys|znyh|appliance', '🏠')
    );
    if ($ir) {
        $type = 'remote'; // whatever it controls
    }
    foreach ($list as $group => $row) {
        if (preg_match('/^(' . $row[0] . ')$/', $type)) {
            return array($group, preg_match('/^(cl|clkg|curtain|cover)$/', $type) ? '🪟' : $row[1]);
        }
    }
    foreach (array('light' => 'switch_led|bright_value|work_mode', 'openable' => 'doorcontact_state|percent_control|percent_state', 'climate' => 'temp_set|temp_current',
        'sensor' => 'va_temperature|va_humidity|pir|watersensor_state|smoke_sensor_status|presence_state|humidity_value|gas_sensor_status', 'socket' => 'switch|state|cur_power') as $group => $pattern) {
        if (preg_grep('/^(' . $pattern . ')$/', $codes)) {
            return array($group, $list[$group][1]);
        }
    }
    return array('other', '⚙️');
}

function messagesTuyaTypes()
{
    $list = array();
    foreach (messagesYandexWords('MESSAGES_TUYA_TYPES') + messagesYandexWords('MESSAGES_YANDEX_TYPES') as $key => $words) {
        $list[] = array('key' => $key, 'title' => $words[0]);
    }
    return $list;
}

// Remotes and their hub have data points that only carry the infrared code (send_ir, delay, a switch for every key):
// the module does not press keys with them, it has the learned codes in tuircommand
function messagesTuyaIrService($cmd)
{
    static $remotes = null;
    if ($remotes === null) {
        $remotes = array();
        foreach (SQLSelect("SELECT c.DEVICE_ID FROM tucommands c JOIN tudevices d ON d.ID=c.DEVICE_ID LEFT JOIN tuvalues v ON v.ID=c.ID"
            . " WHERE (d.IR_FLAG=1 AND c.ALIAS='control') OR c.ALIAS IN ('ir_code', 'ir_send', 'key_study') OR (c.ALIAS='control' AND v.VALUE IN ('send_ir', 'study', 'study_key', 'study_exit'))"
            . " UNION SELECT c.DEVICE_ID FROM tucommands c JOIN turange r ON r.COMMAND_ID=c.ID WHERE r.RANGE_DESCRIPTION='send_ir'") as $row) {
            $remotes[$row['DEVICE_ID']] = 1;
        }
    }
    // a hub can also be a thermometer
    return isset($remotes[$cmd['DEVICE_ID']]) && $cmd['TITLE'] != 'online' && !preg_match('/temperature|humidity|battery/', (string)$cmd['ALIAS']);
}

// Allowed words of a data point. The cloud may describe a lamp as a white one only: what it has and does says more
function messagesTuyaRange($cmd, $range, $colors)
{
    if ($cmd['VALUE_TYPE'] == 'enum' && messagesTuyaWritable($cmd)) {
        if (preg_match('/^work_mode(_v2)?$/', (string)$cmd['ALIAS']) && isset($colors[$cmd['DEVICE_ID']])) {
            $range = array_merge(count($range) && !in_array('white', $range, true) ? array() : array('white'), array('colour'), $range);
        }
        if (count($range) && preg_match('/^[a-z][\w.\-]*$/i', (string)$cmd['VALUE'])) {
            $range[] = (string)$cmd['VALUE'];
        }
    }
    return array_values(array_unique($range));
}

// Data points with their values and allowed words, $where - SQL
function messagesTuyaCommands($where = '1')
{
    $ranges = $list = array();
    foreach (SQLSelect("SELECT r.COMMAND_ID, r.RANGE_DESCRIPTION FROM turange r JOIN tucommands c ON c.ID=r.COMMAND_ID WHERE $where ORDER BY r.COMMAND_ID, r.RANGE_VALUE+0, r.ID") as $row) {
        // the values are put into a request: nothing but words
        if (preg_match('/^[\w.\-]+$/', (string)$row['RANGE_DESCRIPTION'])) {
            $ranges[$row['COMMAND_ID']][] = (string)$row['RANGE_DESCRIPTION'];
        }
    }
    $colors = array_flip(array_column(SQLSelect("SELECT DISTINCT DEVICE_ID FROM tucommands WHERE (ALIAS LIKE 'colour\\_data%' OR COLOR_CONVERT=1) AND MODE LIKE '%w%'"), 'DEVICE_ID'));
    foreach (SQLSelect("SELECT c.*, v.VALUE FROM tucommands c LEFT JOIN tuvalues v ON v.ID=c.ID WHERE $where ORDER BY c.DEVICE_ID, c.TITLE+0, c.TITLE, c.ID") as $row) {
        if (messagesTuyaIrService($row)) {
            continue;
        }
        $row['RANGE'] = messagesTuyaRange($row, isset($ranges[$row['ID']]) ? $ranges[$row['ID']] : array(), $colors);
        $list[] = $row;
    }
    return $list;
}

function messagesTuyaDevices()
{
    $commands = $rooms = $buttons = $list = array();
    foreach (messagesTuyaCommands() as $row) {
        $commands[$row['DEVICE_ID']][] = $row;
    }
    // Tuya gives no rooms: the room is the one of the linked MajorDoMo object
    foreach (SQLSelect("SELECT c.DEVICE_ID, l.TITLE FROM tucommands c JOIN objects o ON o.TITLE=c.LINKED_OBJECT JOIN locations l ON l.ID=o.LOCATION_ID"
        . " WHERE c.LINKED_OBJECT!='' ORDER BY c.ID DESC") as $row) {
        $rooms[$row['DEVICE_ID']] = (string)$row['TITLE'];
    }
    if (SQLSelectOne("SHOW TABLES LIKE 'tuircommand'")) {
        foreach (SQLSelect("SELECT ID, DEVICE_ID, TITLE FROM tuircommand WHERE TITLE!='' ORDER BY ID") as $row) {
            $buttons[$row['DEVICE_ID']][] = array('value' => (string)$row['ID'], 'title' => (string)$row['TITLE']);
        }
    }
    $devices = SQLSelect("SELECT ID, TITLE, TYPE, IR_FLAG, DEV_ID, MESH_ID FROM tudevices ORDER BY TITLE, ID");
    $hubs = array_flip(array_filter(array_column($devices, 'MESH_ID'), 'strlen'));
    foreach ($devices as $row) {
        $mine = isset($commands[$row['ID']]) ? $commands[$row['ID']] : array();
        $codes = $switches = array();
        foreach ($mine as $cmd) {
            $code = messagesTuyaCode($cmd);
            $codes[] = $code[0];
            if ($code[0] == 'switch' && messagesTuyaWritable($cmd)) {
                $switches[] = $cmd['ID'];
            }
        }
        list($type, $icon) = messagesTuyaType((string)$row['TYPE'], !empty($row['IR_FLAG']), $codes);
        $device = array('id' => (int)$row['ID'], 'title' => (string)$row['TITLE'], 'room' => isset($rooms[$row['ID']]) ? $rooms[$row['ID']] : '', 'house' => '',
            'type' => $type, 'icon' => $icon, 'online' => 1, 'controls' => array(), 'sensors' => array());
        if ($row['TYPE'] == 'scene') {
            $device['run'] = 1;
        }
        foreach ($mine as $cmd) {
            if ($cmd['TITLE'] == 'online') {
                $device['online'] = (string)$cmd['VALUE'] === '0' ? 0 : 1;
                continue;
            }
            $control = messagesTuyaControl($cmd);
            if (empty($control)) {
                if ($sensor = messagesTuyaSensor($cmd)) {
                    $device['sensors'][] = $sensor;
                }
                continue;
            }
            list($code, $number) = messagesTuyaCode($cmd);
            if ($number == '1' && count($switches) < 2) {
                $control['name'] = messagesTuyaName(array('ALIAS' => $code) + $cmd); // the only line
            }
            if (count($switches) > 1 && in_array($cmd['ID'], $switches)) {
                $control['top'] = 1; // several lines: all of them at hand
            } elseif ($control['type'] == 'buttons' || $code == 'percent_control') {
                $control['top'] = 1;
            } elseif (empty($device['on']) && $control['type'] == 'toggle' && preg_match('/^(switch|switch_led|switch_on|power|Power|power_go|state|1)$/', $code)) {
                $device['on'] = array('type' => 'on_off') + $control;
                continue;
            }
            $device['controls'][] = $control;
        }
        if (isset($buttons[$row['ID']])) {
            $device['controls'][] = array('id' => (int)$row['ID'], 'type' => 'buttons', 'command' => 'ir', 'name' => '', 'value' => '', 'items' => $buttons[$row['ID']], 'keys' => 1, 'chart' => 0);
        } elseif (!empty($row['IR_FLAG']) && !isset($hubs[$row['DEV_ID']]) && !count($device['controls']) && empty($device['on'])) {
            $device['controls'][] = array('id' => (int)$row['ID'], 'type' => 'buttons', 'command' => 'ir_load', 'name' => '', 'value' => '', 'top' => 1, 'chart' => 0,
                'items' => array(array('value' => '1', 'title' => messagesLang('MESSAGES_TUYA_KEYS_LOAD'))));
        }
        $list[] = $device;
    }
    return $list;
}

function messagesTuyaList($owner)
{
    $devices = messagesTuyaDevices();
    $rooms = array_filter(array_column($devices, 'room'), 'strlen');
    return array('devices' => $devices, 'types' => messagesTuyaTypes(),
        'view' => messagesYandexView($owner != '' ? 'tuya:' . $owner : '', count($rooms) ? 'room' : 'type')) + messagesTuyaState();
}

// Runs a method of the module: it prints errors and only warns about a lost connection. Returns '' or an error: tuya, offline, auth
function messagesTuyaCall($call)
{
    ob_start();
    set_error_handler(function ($code, $text) {
        if (strpos($text, 'socket_connect') === 0) {
            throw new Exception('offline');
        }
        return true;
    });
    try {
        $result = $call(messagesTuyaModule());
    } catch (Throwable $e) {
        $result = $e->getMessage() == 'offline' ? 'offline' : 'tuya';
        DebMes('Tuya: ' . $e->getMessage(), 'app_messages');
    }
    restore_error_handler();
    ob_end_clean();
    return $result;
}

function messagesTuyaCloudError($json)
{
    $result = json_decode((string)$json, true);
    if (!empty($result['success'])) {
        return '';
    }
    $code = isset($result['errorCode']) ? (string)$result['errorCode'] : '';
    DebMes('Tuya cloud: ' . ($code != '' ? $code : 'no answer'), 'app_messages');
    return strpos($code, 'SESSION') !== false ? 'auth' : ($code == 'DEVICE_OFFLINE' ? 'offline' : 'tuya');
}

// $command: '' - a new value of a data point, scene - run it, ir - press a button of a remote, ir_load - get its buttons. Returns '' or an error
function messagesTuyaSet($id, $value, $command = '')
{
    if ($command == 'scene' || $command == 'ir' || $command == 'ir_load') {
        $device = SQLSelectOne("SELECT ID, TITLE, DEV_ID, TYPE, IR_FLAG FROM tudevices WHERE ID=" . (int)$id);
        if (empty($device['ID']) || ($command == 'scene' && $device['TYPE'] != 'scene') || ($command == 'ir_load' && empty($device['IR_FLAG']))) {
            return 'not_found';
        }
        $error = $command == 'scene' ? messagesTuyaScene($device) : ($command == 'ir' ? messagesTuyaButton($device, (int)$value) : messagesTuyaKeysLoad($device));
        DebMes('Tuya: ' . $device['TITLE'] . ', ' . $command . ($error == '' ? '' : ': ' . $error), 'app_messages');
        return $error;
    }
    $cmd = messagesTuyaCommands('c.ID=' . (int)$id);
    $cmd = count($cmd) ? $cmd[0] : array();
    $control = count($cmd) ? messagesTuyaControl($cmd) : array();
    $device = count($cmd) ? SQLSelectOne("SELECT * FROM tudevices WHERE ID=" . (int)$cmd['DEVICE_ID']) : array();
    if (empty($control) || empty($device['ID'])) {
        return 'not_found';
    }
    if ($control['type'] == 'range') {
        if (!is_numeric($value)) {
            return 'value';
        }
        list($by) = messagesTuyaScale($cmd);
        $raw = (int)max($cmd['VALUE_MIN'], min($cmd['VALUE_MAX'], round($value * $by)));
    } elseif ($control['type'] == 'list' || $control['type'] == 'buttons') {
        $raw = (string)$value;
        if (!in_array($raw, $cmd['RANGE'], true)) {
            return 'value';
        }
    } elseif ($control['type'] == 'color') {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', (string)$value, $m)) {
            return 'value';
        }
        $v2 = !empty($cmd['COLOR_V2']) || preg_match('/_v2$/', (string)$cmd['ALIAS']) || strlen((string)$cmd['VALUE']) == 12;
        $raw = messagesTuyaModule()->RGB_to_Tuya($m[1], $v2);
    } else {
        $raw = $value ? 1 : 0;
    }
    $error = '';
    if ($control['type'] == 'color') {
        // a lamp shows the color only in the color mode
        foreach (messagesTuyaCommands('c.DEVICE_ID=' . (int)$device['ID']) as $row) {
            if (preg_match('/^work_mode(_v2)?$/', (string)$row['ALIAS']) && $row['VALUE'] != 'colour' && in_array('colour', $row['RANGE'], true) && messagesTuyaWritable($row)) {
                $error = messagesTuyaSend($device, $row, 'colour');
            }
        }
    }
    if ($error == '') {
        $error = messagesTuyaSend($device, $cmd, $raw);
    }
    DebMes('Tuya: ' . $device['TITLE'] . ', ' . $cmd['TITLE'] . ' = ' . $raw . ($error == '' ? '' : ': ' . $error), 'app_messages');
    return $error;
}

// The same as propertySetHandle() of the module, which can do it only for linked properties
function messagesTuyaSend($device, $cmd, $raw)
{
    $title = $cmd['TITLE'] == 'state' ? '1' : (string)$cmd['TITLE'];
    $mesh = (string)$device['MESH_ID'];
    $local = (int)$device['CONTROL'] != 0 && ($mesh != '' ? $device['MAC'] != '' || $device['UUID'] != '' : $device['LOCAL_KEY'] != '' && $device['DEV_IP'] != '');
    $error = messagesTuyaCall(function ($module) use ($device, $cmd, $raw, $title, $mesh, $local) {
        if (!$local) {
            return messagesTuyaCloudError($module->Tuya_Web_DP($device['DEV_ID'], $raw, $title, $device['GID_ID'], $mesh));
        }
        $dev_id = $device['DEV_ID'];
        $part = strpos($dev_id, '_');
        if ($part > 0) {
            $title = $cmd['TITLE'] == 'state' ? substr($dev_id, $part + 1) : $title;
            $dev_id = substr($dev_id, 0, $part);
        }
        if ($cmd['VALUE_TYPE'] == 'bool' || $cmd['TITLE'] == 'state') {
            $value = $raw ? 'true' : 'false';
        } else {
            $value = $cmd['VALUE_TYPE'] == 'value' ? (int)$raw : '"' . $raw . '"';
        }
        $gate = $device;
        $cid = '';
        if ($mesh != '') {
            $gate = SQLSelectOne("SELECT * FROM tudevices WHERE DEV_ID='" . DBSafe($mesh) . "'");
            if (empty($gate['ID']) || $gate['DEV_IP'] == '' || $gate['LOCAL_KEY'] == '') {
                return 'offline';
            }
            $cid = $device['MAC'];
            if ($gate['TUYA_VER'] != '3.3') {
                $cid = $device['UUID'];
                $dev_id = $gate['DEV_ID'];
            }
        }
        $module->TuyaLocalMsg('SET', $dev_id, $gate['LOCAL_KEY'], $gate['DEV_IP'], '{"' . $title . '":' . $value . '}', $cid, $gate['TUYA_VER']);
        return '';
    });
    // the cloud is asked rarely, the local cycle and MQTT bring the new state themselves
    if ($error == '' && (int)$device['STATUS'] == 0) {
        messagesTuyaCall(function ($module) use ($device, $cmd, $raw) {
            $module->processCommand($device['ID'], $cmd['TITLE'], $raw);
            return '';
        });
    }
    return $error;
}

function messagesTuyaScene($device)
{
    return messagesTuyaCall(function ($module) use ($device) {
        $homes = $module->TuyaWebRequest(array('action' => 'tuya.m.location.list', 'requiresSID' => 1));
        $list = json_decode((string)$homes, true);
        if (empty($list['result'][0]['groupId'])) {
            return messagesTuyaCloudError($homes) ?: 'tuya';
        }
        return messagesTuyaCloudError($module->TuyaWebRequest(array('action' => 'tuya.m.linkage.rule.trigger', 'gid' => $list['result'][0]['groupId'],
            'data' => array('ruleId' => $device['DEV_ID']), 'requiresSID' => 1)));
    });
}

// The module asks the cloud for the buttons when its page of remotes is opened: the same is done here
function messagesTuyaKeysLoad($device)
{
    $error = messagesTuyaCall(function ($module) {
        $tab = isset($GLOBALS['tab']) ? $GLOBALS['tab'] : null;
        $GLOBALS['tab'] = 'ir';
        $out = array();
        try {
            $module->search_tudevices($out);
        } finally {
            $GLOBALS['tab'] = $tab;
        }
        return '';
    });
    if ($error != '') {
        return $error;
    }
    return SQLSelectOne("SELECT ID FROM tuircommand WHERE TITLE!='' AND DEVICE_ID=" . (int)$device['ID']) ? '' : 'keys';
}

function messagesTuyaButton($device, $id)
{
    $button = SQLSelectOne("SELECT TITLE FROM tuircommand WHERE ID=" . (int)$id . " AND DEVICE_ID=" . (int)$device['ID']);
    if (empty($button['TITLE'])) {
        return 'not_found';
    }
    return messagesTuyaCall(function () use ($device, $button) {
        if (!function_exists('TuyaIR')) {
            include_once(ROOT . 'lib/tuyaFunctions.php');
        }
        TuyaIR($device['DEV_ID'], DBSafe($button['TITLE'])); // the function puts the name into SQL as it is
        return '';
    });
}

// Every minute from processSubscription(), as for the Yandex devices: numbers every 5 minutes, states every minute
function messagesTuyaRecord($config)
{
    if (messagesTuyaAccess($config) == 'off' || !messagesTuyaEnabled()) {
        return;
    }
    $cycles = messagesTuyaCycles();
    $devices = array();
    foreach (SQLSelect("SELECT ID, STATUS FROM tudevices") as $row) {
        $devices[$row['ID']] = !empty($cycles[(int)$row['STATUS']]);
    }
    $commands = messagesTuyaCommands();
    foreach ($commands as $cmd) {
        if ($cmd['TITLE'] == 'online' && (string)$cmd['VALUE'] === '0') {
            $devices[$cmd['DEVICE_ID']] = false;
        }
    }
    $now = time();
    $numbers = (int)date('i') % (MESSAGES_YANDEX_STEP / 60) == 0;
    $last = messagesYandexHistoryLast('messages_tuya_history');
    $values = array();
    foreach ($commands as $cmd) {
        $value = !empty($devices[$cmd['DEVICE_ID']]) && $cmd['TITLE'] != 'online' ? messagesTuyaNumber($cmd, $cmd['VALUE']) : null;
        if ($value === null || (!$numbers && !count(messagesTuyaStates($cmd)))) {
            continue;
        }
        $old = isset($last[$cmd['ID']]) ? $last[$cmd['ID']] : array();
        if (empty($old) || abs($old['VALUE'] - $value) > 0.0001 * max(1, abs($value)) || $now - $old['ADDED'] >= MESSAGES_YANDEX_BEAT) {
            $values[] = '(' . (int)$cmd['ID'] . ', ' . str_replace(',', '.', (string)$value) . ', ' . $now . ')';
        }
    }
    if (count($values)) {
        SQLExec("INSERT INTO messages_tuya_history (CAP_ID, VALUE, ADDED) VALUES " . implode(', ', $values));
    }
}

// Records for messagesYandexHistory() and the files; array() - not found
function messagesTuyaRaw($id, $hours)
{
    $cmd = messagesTuyaCommands('c.ID=' . (int)$id);
    $cmd = count($cmd) ? $cmd[0] : array();
    $states = count($cmd) ? messagesTuyaStates($cmd) : array();
    list($code) = count($cmd) ? messagesTuyaCode($cmd) : array('');
    if (!count($cmd) || $cmd['TITLE'] == 'online' || messagesTuyaHidden($code) || (!count($states) && messagesTuyaNumber($cmd, '1') === null)) {
        return array();
    }
    $words = array();
    $names = messagesYandexWords('MESSAGES_TUYA_VALUES');
    foreach ($states as $n => $value) {
        $words[] = isset($names[$code . '.' . $value]) || $states[1] !== '1' ? messagesTuyaWord($code, $value)
            : messagesLang(messagesTuyaWritable($cmd) ? ($n ? 'MESSAGES_YANDEX_ON' : 'MESSAGES_YANDEX_OFF') : ($n ? 'MESSAGES_TUYA_YES' : 'MESSAGES_TUYA_NO'));
    }
    $device = SQLSelectOne("SELECT TITLE FROM tudevices WHERE ID=" . (int)$cmd['DEVICE_ID']);
    if ($cmd['REPLACE_LIST'] != '') {
        $cmd['LINKED_OBJECT'] = ''; // the property has other values
    }
    return messagesYandexRecords($cmd, $hours, count($states) > 0, 'messages_tuya_history', 'messagesTuyaNumber')
        + array('states' => $words, 'unit' => count($states) ? '' : messagesTuyaUnit($cmd), 'title' => $device['TITLE'] . ' - ' . messagesTuyaName($cmd), 'file' => $code);
}
