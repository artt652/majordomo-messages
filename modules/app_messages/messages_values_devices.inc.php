<?php
// Readings of the tools sorted by the device they come from, and simple devices of MajorDoMo made for them

// The sensor or the network device of a reading, '' - the phone itself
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

function messagesValuesLinked($row)
{
    return $row['LINKED_OBJECT'] != '' && getObject($row['LINKED_OBJECT']);
}

// What can be made of a group: array(ID => array(ROW, NAME, TYPE, PROPERTY, SET, WITH - goes to the device of that row, CHOSEN))
function messagesValuesPlan($group)
{
    $devices = messagesValuesDevices();
    $plan = array();
    $by = array();
    $minor = array('voltage', 'current', 'impedance', 'dewpoint', 'battery_low', 'count', 'hottest', 'memory', 'temperature_phone', 'accuracy', 'rsrq', 'sinr', 'speed');
    foreach ($group['ROWS'] as $row) {
        $type = messagesValuesLinked($row) ? array() : messagesValuesType($row);
        if (!$type) {
            continue;
        }
        $kind = messagesValuesKind($row);
        $names = messagesValuesNames($row);
        $name = $group['TOOL'] == 'wifi' && $group['PART'] != '' ? $names[0] . ' · ' . $names[1] . ' · ' . $row['SOURCE'] : ($group['PART'] != '' ? ($row['TOOL'] == 'net' ? $names[0] : $names[0] . ' · ' . $names[1]) : $row['SOURCE'] . ' · ' . $names[1]);
        $whole = $group['TOOL'] == 'device' && $kind == 'temperature' ? 'temperature_phone' : $kind;
        $plan[$row['ID']] = array('ROW' => $row, 'NAME' => trim($name, ' ·'), 'TYPE' => $type[0], 'PROPERTY' => $type[1], 'SET' => $type[2], 'WITH' => 0, 'CHOSEN' => !in_array($whole, $minor));
        $by[$kind][] = $row['ID'];
    }
    // one device for the temperature and the humidity of one sensor
    if ($group['PART'] != '' && isset($by['temperature']) && isset($by['humidity']) && !empty($devices->device_types['sensor_temphum'])) {
        $first = $by['temperature'][0];
        $plan[$first]['TYPE'] = 'sensor_temphum';
        $plan[$first]['NAME'] = $group['NAME'];
        $plan[$by['humidity'][0]] = array('TYPE' => 'sensor_temphum', 'PROPERTY' => 'valueHumidity', 'WITH' => $first) + $plan[$by['humidity'][0]];
    }
    // the battery of a sensor is a property of its device
    if ($group['TOOL'] == 'bluetooth' && isset($by['battery'])) {
        $plan[$by['battery'][0]] = array('PROPERTY' => 'batteryLevel', 'WITH' => -1) + $plan[$by['battery'][0]];
    }
    // the only device of a sensor has its name
    $main = array_keys(array_filter($plan, function ($item) { return $item['WITH'] == 0 && $item['CHOSEN']; }));
    if ($group['NAME'] != '' && count($main) == 1) {
        $plan[$main[0]]['NAME'] = $group['NAME'];
    }
    uasort($plan, function ($a, $b) {
        $key = function ($item) { return array($item['WITH'] ? $item['WITH'] : (int)$item['ROW']['ID'], $item['WITH'] ? 1 : 0); };
        $x = $key($a);
        $y = $key($b);
        return $x[0] < 0 || $y[0] < 0 ? ($x[0] < 0 ? 1 : 0) - ($y[0] < 0 ? 1 : 0) : ($x == $y ? 0 : ($x < $y ? -1 : 1));
    });
    return $plan;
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
    $plan = messagesValuesPlan($group);
    $room = $room && SQLSelectOne("SELECT ID FROM locations WHERE ID=" . (int)$room) ? (int)$room : 0;
    $objects = array();
    $battery = array();
    $write = array();
    $count = 0;
    $link = function ($item, $object) use (&$write) {
        messagesValuesLink($item['ROW'], $object, $item['PROPERTY']);
        if ($item['ROW']['UPDATED'] > time() - 900) {
            $write[$object . '.' . $item['PROPERTY']] = $item['ROW']['VALUE'];
        }
    };
    foreach ($plan as $id => $item) {
        if (!in_array($id, $chosen) || $item['WITH'] > 0 && in_array($item['WITH'], $chosen)) {
            continue;
        }
        if ($item['WITH'] < 0) {
            $battery = $item;
            continue;
        }
        // the humidity alone
        if ($item['WITH'] > 0) {
            $item['TYPE'] = 'sensor_humidity';
            $item['PROPERTY'] = 'value';
        }
        $pair = array_filter(array_keys($plan), function ($other) use ($plan, $id, $chosen) {
            return $plan[$other]['WITH'] == $id && in_array($other, $chosen);
        });
        if ($item['TYPE'] == 'sensor_temphum' && !$pair) {
            $item['TYPE'] = 'sensor_temp';
        }
        $title = messagesValuesText(isset($names[$id]) ? $names[$id] : '', 100);
        $object = messagesValuesAddDevice($item['TYPE'], $title != '' ? $title : $item['NAME'], $room);
        if ($object == '') {
            continue;
        }
        $count++;
        $objects[] = $object;
        foreach ($item['SET'] as $property => $value) {
            setGlobal($object . '.' . $property, $value);
        }
        $link($item, $object);
        foreach ($pair as $other) {
            $link($plan[$other], $object);
        }
    }
    if ($battery) {
        // a device made or linked earlier will do
        foreach ($group['ROWS'] as $row) {
            if (!$objects && messagesValuesLinked($row) && SQLSelectOne("SELECT ID FROM devices WHERE LINKED_OBJECT='" . DBSafe($row['LINKED_OBJECT']) . "'")) {
                $objects[] = $row['LINKED_OBJECT'];
            }
        }
        if (!$objects) {
            $battery['PROPERTY'] = 'value';
            $title = messagesValuesText(isset($names[$battery['ROW']['ID']]) ? $names[$battery['ROW']['ID']] : '', 100);
            $object = messagesValuesAddDevice($battery['TYPE'], $title != '' ? $title : $battery['NAME'], $room);
            $count += $object != '' ? 1 : 0;
        } else {
            $object = $objects[0];
            setGlobal($object . '.batteryOperated', 1);
        }
        if ($object != '') {
            $link($battery, $object);
        }
    }
    messagesValuesWrite($write);
    return $count;
}
