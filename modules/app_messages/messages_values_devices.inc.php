<?php
// Readings of the tools sorted by the device they come from, and simple devices of MajorDoMo made for them

// The sensor, the person ("@Name") or the network device of a reading, '' - the phone itself
function messagesValuesPart($row)
{
    $part = (string)strtok($row['VKEY'], '/');
    return in_array($row['TOOL'], array('bluetooth', 'net')) || ($row['TOOL'] == 'wifi' && $part != 'me') ? $part : '';
}

function messagesValuesGroup($row)
{
    return $row['TOOL'] . '|' . $row['DEVICE'] . '|' . messagesValuesPart($row);
}

// What is measured: "me/battery", "AA:BB/temperature#2", "sim1/level", "speed"
function messagesValuesKind($row)
{
    $parts = explode('/', $row['VKEY']);
    return preg_replace('/#\d+$/', '', count($parts) > 1 ? $parts[1] : $parts[0]);
}

// "Bedroom · Temperature" -> array("Bedroom", "Temperature")
function messagesValuesNames($row)
{
    $title = $row['TITLE'] != '' ? $row['TITLE'] : $row['VKEY'];
    $at = in_array($row['TOOL'], array('bluetooth', 'wifi')) && messagesValuesPart($row) != '' ? strrpos($title, ' · ') : false;
    if ($at !== false) {
        return array(substr($title, 0, $at), substr($title, $at + strlen(' · ')));
    }
    return $row['TOOL'] == 'net' ? array($title, messagesLang('MESSAGES_TL_ONLINE')) : array('', $title);
}

// Groups with their rows: by the device that has sent them, then by the tool. What several phones can see comes last
function messagesValuesGroups()
{
    $order = array_flip(array_keys(messagesValuesTools()));
    $groups = array();
    foreach (SQLSelect("SELECT * FROM messages_values ORDER BY TITLE, VKEY") as $row) {
        $id = messagesValuesGroup($row);
        if (!isset($groups[$id])) {
            $names = messagesValuesNames($row);
            $groups[$id] = array('TOOL' => $row['TOOL'], 'DEVICE' => $row['DEVICE'], 'SOURCE' => '', 'PART' => messagesValuesPart($row), 'NAME' => $names[0], 'UPDATED' => 0, 'ROWS' => array());
        }
        if ($row['UPDATED'] >= $groups[$id]['UPDATED']) {
            $groups[$id]['UPDATED'] = (int)$row['UPDATED'];
            $groups[$id]['SOURCE'] = $row['SOURCE'];
        }
        $groups[$id]['ROWS'][] = $row;
    }
    uasort($groups, function ($a, $b) use ($order) {
        $key = function ($g) use ($order) {
            return array($g['DEVICE'] == '' ? 1 : 0, $g['DEVICE'] == '' ? '' : mb_strtolower($g['SOURCE'], 'UTF-8') . $g['DEVICE'], isset($order[$g['TOOL']]) ? $order[$g['TOOL']] : 99, mb_strtolower($g['NAME'], 'UTF-8'), $g['PART']);
        };
        $x = $key($a);
        $y = $key($b);
        return $x == $y ? 0 : ($x < $y ? -1 : 1);
    });
    return $groups;
}

function messagesValuesDevices()
{
    static $devices = null;
    if ($devices === null) {
        $devices = false;
        $file = DIR_MODULES . 'devices/devices.class.php';
        if (is_file($file)) {
            include_once($file);
            $made = new devices();
            $made->setDictionary();
            $devices = !empty($made->device_types) ? $made : false;
        }
    }
    return $devices;
}

// array(type of a simple device, its property, settings to make at once) or array(); texts have no device
function messagesValuesType($row)
{
    $devices = messagesValuesDevices();
    if (!$devices || !is_numeric($row['VALUE'])) {
        return array();
    }
    $kind = messagesValuesKind($row);
    $phone = array('s5' => 'illuminance', 's12' => 'humidity', 's13' => 'temperature', 'hottest' => 'temperature');
    $kind = $row['TOOL'] == 'device' && isset($phone[$kind]) ? $phone[$kind] : $kind;
    $unit = array('unit' => $row['UNIT']);
    $types = array(
        'temperature' => array('sensor_temp', 'value'), 'dewpoint' => array('sensor_temp', 'value'), 'humidity' => array('sensor_humidity', 'value'), 'moisture' => array('sensor_moisture', 'value'),
        'co2' => array('sensor_co2', 'value'), 'voltage' => array('sensor_voltage', 'value'), 'power' => array('sensor_power', 'value'), 'illuminance' => array('sensor_light', 'value', $unit),
        'battery' => array('sensor_percentage', 'value'), 'memory' => array('sensor_percentage', 'value'),
        'opening' => array('openclose', 'status', array('ncno' => 'no')), 'motion' => array('motion', 'status'), 'moving' => array('motion', 'status'), 'leak' => array('leak', 'status'), 'smoke' => array('smoke', 'status'),
    );
    if ($row['TOOL'] == 'bluetooth') {
        $types['current'] = array('sensor_current', 'value');
    }
    $states = array('state', 'switch', 'battery_low', 'charging', 'co', 'cold', 'connected', 'gas', 'heat', 'light', 'lock', 'presence', 'plug', 'problem', 'running', 'safety', 'sound', 'tamper', 'vibration');
    $type = isset($types[$kind]) ? $types[$kind] : (in_array($kind, $states) ? array('sensor_state', 'value') : array());
    if (!$type || empty($devices->device_types[$type[0]])) {
        $type = array('sensor_general', 'value', $unit);
    }
    return empty($devices->device_types[$type[0]]) ? array() : $type + array(2 => array());
}

// "@Name/weight": a reading of a person, not of a sensor
function messagesValuesPersonal($row)
{
    return $row['TOOL'] == 'bluetooth' && substr($row['VKEY'], 0, 1) == '@';
}

// A person whose reading goes to the device of the scales, as it used to be, has no device of his own yet
function messagesValuesMixed($row)
{
    return messagesValuesPersonal($row) && $row['LINKED_OBJECT'] != ''
        && SQLSelectOne("SELECT ID FROM messages_values WHERE LINKED_OBJECT='" . DBSafe($row['LINKED_OBJECT']) . "' AND TOOL='bluetooth' AND VKEY NOT LIKE '@%' LIMIT 1");
}

// The main property of the scales was taken by a person: now it is for their own main reading. -> what to write
function messagesValuesFree($object)
{
    $rows = SQLSelect("SELECT * FROM messages_values WHERE LINKED_OBJECT='" . DBSafe($object) . "'");
    foreach ($rows as $row) {
        if ($row['LINKED_PROPERTY'] == 'value') {
            return array();
        }
    }
    foreach (messagesValuesSorted($rows) as $row) {
        if (!messagesValuesPersonal($row) && is_numeric($row['VALUE'])) {
            messagesValuesLink($row, $object, 'value');
            return $row['UPDATED'] > time() - 900 ? array($object . '.value' => $row['VALUE']) : array();
        }
    }
    return array();
}

function messagesValuesLinked($row)
{
    return $row['LINKED_OBJECT'] != '' && !messagesValuesMixed($row) && getObject($row['LINKED_OBJECT']);
}

// All readings of a sensor, of a network device and of a network go to one device; those of the phone itself - each to its own
function messagesValuesOne($group)
{
    return in_array($group['TOOL'], array('bluetooth', 'net', 'wifi'));
}

// What can be made of a group: array(ID => array(ROW, NAME, TYPE, PROPERTY, SET, WITH - 1: a property of the device, CHOSEN))
function messagesValuesPlan($group)
{
    if (messagesValuesOne($group)) {
        return messagesValuesPlanSensor($group);
    }
    $plan = array();
    $minor = array('voltage', 'current', 'impedance', 'dewpoint', 'battery_low', 'count', 'hottest', 'memory', 'temperature_phone', 'accuracy', 'rsrq', 'sinr', 'speed');
    foreach ($group['ROWS'] as $row) {
        $type = messagesValuesLinked($row) ? array() : messagesValuesType($row);
        if (!$type) {
            continue;
        }
        $kind = messagesValuesKind($row);
        $names = messagesValuesNames($row);
        $name = $row['SOURCE'] . ' · ' . $names[1];
        $whole = $group['TOOL'] == 'device' && $kind == 'temperature' ? 'temperature_phone' : $kind;
        $plan[$row['ID']] = array('ROW' => $row, 'NAME' => trim($name, ' ·'), 'TYPE' => $type[0], 'PROPERTY' => $type[1], 'SET' => $type[2], 'WITH' => 0, 'CHOSEN' => !in_array($whole, $minor));
    }
    return $plan;
}

// The lower, the more it tells what the device is
function messagesValuesRank($row)
{
    $kinds = array('opening', 'motion', 'moving', 'leak', 'smoke', 'temperature', 'humidity', 'moisture', 'weight', 'co2', 'power', 'illuminance', 'presence', 'connected');
    $last = array('count', 'dewpoint', 'impedance', 'current', 'voltage', 'battery', 'battery_low');
    $kind = messagesValuesKind($row);
    $at = array_search($kind, $kinds);
    $end = array_search($kind, $last);
    return $at !== false ? $at : ($end !== false ? 100 + $end : 50);
}

function messagesValuesSorted($rows)
{
    usort($rows, function ($a, $b) {
        $x = array(messagesValuesRank($a), strlen($a['VKEY']), (int)$a['ID']);
        $y = array(messagesValuesRank($b), strlen($b['VKEY']), (int)$b['ID']);
        return $x == $y ? 0 : ($x < $y ? -1 : 1);
    });
    return $rows;
}

// Simple devices the readings of a sensor go to, the main one first: array(object => title)
function messagesValuesObjects($group)
{
    $objects = array();
    foreach (array(true, false) as $main) {
        foreach (messagesValuesSorted($group['ROWS']) as $row) {
            if ($main != in_array($row['LINKED_PROPERTY'], array('value', 'status')) || isset($objects[$row['LINKED_OBJECT']]) || !messagesValuesLinked($row)) {
                continue;
            }
            $device = SQLSelectOne("SELECT TITLE FROM devices WHERE LINKED_OBJECT='" . DBSafe($row['LINKED_OBJECT']) . "'");
            if (isset($device['TITLE'])) {
                $objects[$row['LINKED_OBJECT']] = $device['TITLE'];
            }
        }
    }
    return $objects;
}

// One sensor, network device or network is one device: its main reading gives the type, the others are properties of the same device
function messagesValuesPlanSensor($group)
{
    $rows = array_filter($group['ROWS'], function ($row) { return !messagesValuesLinked($row); });
    $made = messagesValuesObjects($group);
    $main = 0;
    $plan = array();
    $title = $group['NAME'] != '' ? $group['NAME'] : $group['PART'];
    if ($group['TOOL'] == 'wifi') {
        // every phone has its own signal of the same network
        $title = $group['PART'] != '' ? $title . ' · ' . $group['SOURCE'] : $group['SOURCE'] . ' · ' . messagesLang('MESSAGES_WIFI_MINE');
    }
    foreach (messagesValuesSorted($rows) as $row) {
        $type = messagesValuesType($row);
        if (!$main && !$made && $type) {
            $main = $row['ID'];
        }
        $plan[$row['ID']] = array('ROW' => $row, 'NAME' => $title, 'TYPE' => $type ? $type[0] : '', 'PROPERTY' => $type ? $type[1] : '',
            'SET' => $type ? $type[2] : array(), 'WITH' => $main == $row['ID'] ? 0 : 1, 'CHOSEN' => true);
    }
    if (!$main) {
        // texts alone do not make a device
        return $made ? $plan : array();
    }
    $devices = messagesValuesDevices();
    $humidity = array_filter($rows, function ($row) { return messagesValuesKind($row) == 'humidity'; });
    if ($plan[$main]['TYPE'] == 'sensor_temp' && $humidity && !empty($devices->device_types['sensor_temphum'])) {
        $plan[$main]['TYPE'] = 'sensor_temphum';
    }
    return array($main => $plan[$main]) + $plan;
}

// "battery_low" -> "batteryLow"; what the class uses itself is left alone, except for the battery and the second value of a climate sensor
function messagesValuesProperty($row, $object, &$taken)
{
    $kind = messagesValuesKind($row);
    $own = array();
    foreach (getClassProperties($object->class_id) as $property) {
        $own[] = strtolower($property['TITLE']);
    }
    $special = array('battery' => 'batteryLevel', 'humidity' => 'valueHumidity');
    if (isset($special[$kind]) && in_array(strtolower($special[$kind]), $own) && !in_array(strtolower($special[$kind]), $taken)) {
        $name = $special[$kind];
    } else {
        $name = lcfirst(str_replace(' ', '', ucwords(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $kind)))));
        $name = $name == '' || is_numeric($name[0]) ? 'reading' . $name : $name;
        $name .= in_array(strtolower($name), $own) ? 'Reading' : '';
        // the second temperature of the sensor: "temperature#2"
        $name .= preg_match('/#(\d+)$/', $row['VKEY'], $m) ? $m[1] : '';
        for ($first = $name, $n = 2; in_array(strtolower($name), $taken); $n++) {
            $name = $first . $n;
        }
    }
    $taken[] = strtolower($name);
    return $name;
}

// Readings become properties of one object. -> what to write
function messagesValuesAttach($rows, $title, $group)
{
    $object = getObject($title);
    if (!$object) {
        return array();
    }
    $ids = array_map(function ($row) { return $row['ID']; }, $rows);
    $taken = array();
    foreach ($group['ROWS'] as $row) {
        if (!in_array($row['ID'], $ids) && strcasecmp($row['LINKED_OBJECT'], $title) == 0) {
            $taken[] = strtolower($row['LINKED_PROPERTY']);
        }
    }
    $write = array();
    foreach (messagesValuesSorted($rows) as $row) {
        $name = messagesValuesProperty($row, $object, $taken);
        if ($name == 'batteryLevel') {
            setGlobal($title . '.batteryOperated', 1);
        } elseif (!$object->getPropertyByName($name, $object->class_id, $object->id)) {
            $names = messagesValuesNames($row);
            $rec = array('TITLE' => $name, 'CLASS_ID' => 0, 'OBJECT_ID' => $object->id, 'DESCRIPTION' => $names[1] . ($row['UNIT'] != '' ? ', ' . $row['UNIT'] : ''), 'KEEP_HISTORY' => is_numeric($row['VALUE']) ? 365 : 0);
            SQLInsert('properties', $rec);
        }
        messagesValuesLink($row, $title, $name);
        if ($row['UPDATED'] > time() - 900) {
            $write[$title . '.' . $name] = $row['VALUE'];
        }
    }
    return $write;
}

// Readings of one sensor that go to several devices are gathered in the main one; -> array(title of it, titles of those not needed any more)
function messagesValuesJoin($group)
{
    $objects = messagesValuesOne($group) ? messagesValuesObjects($group) : array();
    if (count($objects) < 2) {
        return array();
    }
    $titles = array_values($objects);
    $names = array_keys($objects);
    $rows = array_filter($group['ROWS'], function ($row) use ($names) {
        return $row['LINKED_OBJECT'] != $names[0] && in_array($row['LINKED_OBJECT'], $names);
    });
    messagesValuesWrite(messagesValuesAttach($rows, $names[0], $group));
    return array($titles[0], array_slice($titles, 1));
}

function messagesValuesLink($row, $object, $property)
{
    $rec = array('ID' => $row['ID'], 'LINKED_OBJECT' => $object, 'LINKED_PROPERTY' => $property);
    SQLUpdate('messages_values', $rec);
}

// The object of a new simple device; addDevice() does not tell it
function messagesValuesAddDevice($type, $title, $room)
{
    $devices = messagesValuesDevices();
    $last = SQLSelectOne("SELECT MAX(ID) AS ID FROM devices");
    $options = array('TITLE' => $title);
    if ($room) {
        $options['LOCATION_ID'] = $room;
    }
    $devices->addDevice($type, $options);
    $made = SQLSelectOne("SELECT LINKED_OBJECT FROM devices WHERE ID>" . (int)$last['ID'] . " AND TYPE='" . DBSafe($type) . "' AND TITLE='" . DBSafe($title) . "' ORDER BY ID DESC LIMIT 1");
    return !empty($made['LINKED_OBJECT']) ? $made['LINKED_OBJECT'] : '';
}

// $chosen: IDs of readings, $names: ID => title; -> how many devices are made
function messagesValuesCreate($group, $chosen, $names, $room)
{
    $plan = array_intersect_key(messagesValuesPlan($group), array_flip($chosen));
    $room = $room && SQLSelectOne("SELECT ID FROM locations WHERE ID=" . (int)$room) ? (int)$room : 0;
    $made = messagesValuesOne($group) ? array_keys(messagesValuesObjects($group)) : array();
    $rest = array();
    $left = array();
    foreach ($plan as $item) {
        if ($item['ROW']['LINKED_PROPERTY'] == 'value' && messagesValuesMixed($item['ROW'])) {
            $left[] = $item['ROW']['LINKED_OBJECT'];
        }
    }
    if (messagesValuesOne($group)) {
        $title = is_array($names) && $names ? reset($names) : '';
        $rest = array_map(function ($item) { return $item['ROW']; }, $plan);
        // the main reading may be not chosen: the next one takes its place
        $plan = $made ? array() : array_slice(array_filter($plan, function ($item) { return $item['TYPE'] != ''; }), 0, 1, true);
        foreach ($plan as $id => $item) {
            unset($rest[$id]);
            $names = array($id => $title);
            $humidity = array_filter($rest, function ($row) { return messagesValuesKind($row) == 'humidity'; });
            if ($item['TYPE'] == 'sensor_temphum' && !$humidity) {
                $plan[$id]['TYPE'] = 'sensor_temp';
            }
        }
    }
    $write = array();
    $count = 0;
    foreach ($plan as $id => $item) {
        $title = messagesValuesText(isset($names[$id]) ? $names[$id] : '', 100);
        $object = messagesValuesAddDevice($item['TYPE'], $title != '' ? $title : $item['NAME'], $room);
        if ($object == '') {
            continue;
        }
        $count++;
        $made[] = $object;
        foreach ($item['SET'] as $property => $value) {
            setGlobal($object . '.' . $property, $value);
        }
        messagesValuesLink($item['ROW'], $object, $item['PROPERTY']);
        if ($item['ROW']['UPDATED'] > time() - 900) {
            $write[$object . '.' . $item['PROPERTY']] = $item['ROW']['VALUE'];
        }
    }
    if ($rest && $made) {
        $groups = messagesValuesGroups();
        $write += messagesValuesAttach($rest, $made[0], $groups[messagesValuesGroup(reset($rest))]);
    }
    foreach ($made ? array_unique($left) : array() as $object) {
        $write += messagesValuesFree($object);
    }
    messagesValuesWrite($write);
    return $count;
}
