<?php
/*
 * Who has the tools and the add-ons: a rule for everybody (all, users, admins, off) and exceptions of users and terminals.
 * The rules are the settings MESSAGES_..._ACCESS, the exceptions are in MESSAGES_ACCESS_OWN: {"user:1": {"mqtt": 1, "tuya": 0}}.
 * "off" turns a chat off for everybody, exceptions too.
 */

// kind => the name of the setting, the function that cleans it, the title, the group, whether there is a rule "all", the function that says that the module is there
function messagesAccessKinds()
{
    return array(
        'mqtt' => array('MQTT', 'messagesMqttAccess', 'MESSAGES_MQ', 'tools', false, ''),
        'mqtt_write' => array('MQTT_WRITE', 'messagesMqttWrite', 'MESSAGES_ACCESS_MQTT_WRITE', 'tools', false, ''),
        'geo' => array('GEO', 'messagesGeoAccess', 'MESSAGES_GEO', 'tools', false, ''),
        'bluetooth' => array('BLUETOOTH', '', 'MESSAGES_BT', 'tools', true, ''),
        'wifi' => array('WIFI', '', 'MESSAGES_WIFI', 'tools', true, ''),
        'net' => array('NET', '', 'MESSAGES_NET', 'tools', true, ''),
        'cell' => array('CELL', '', 'MESSAGES_CELL', 'tools', true, ''),
        'device' => array('DEVICE', '', 'MESSAGES_DEV', 'tools', true, ''),
        'music' => array('MUSIC', 'messagesMusicAccess', 'MESSAGES_MUSIC', 'addons', true, 'messagesMusicEnabled'),
        'charts' => array('CHARTS', 'messagesChartsAccess', 'MESSAGES_CHARTS', 'addons', true, 'messagesChartsEnabled'),
        'rss' => array('RSS', 'messagesRssAccess', 'MESSAGES_RSS', 'addons', true, 'messagesRssEnabled'),
        'yandex' => array('YANDEX', 'messagesYandexAccess', 'MESSAGES_YANDEX', 'addons', true, 'messagesYandexEnabled'),
        'tuya' => array('TUYA', 'messagesTuyaAccess', 'MESSAGES_TUYA', 'addons', true, 'messagesTuyaEnabled'),
        'mqttd' => array('MQTTD', 'messagesMqttdAccess', 'MESSAGES_MQTTD', 'addons', true, 'messagesMqttdCount'),
        'keenetic' => array('KEENETIC', 'messagesKeeneticAccess', 'MESSAGES_KN', 'addons', false, 'messagesKeeneticEnabled'),
        'reader' => array('READER', 'messagesReaderAccess', 'MESSAGES_READER', 'addons', true, 'messagesReaderEngines'),
    );
}

function messagesAccessSetting($kind)
{
    $kinds = messagesAccessKinds();
    return $kind == 'mqtt_write' ? 'MESSAGES_MQTT_WRITE' : 'MESSAGES_' . $kinds[$kind][0] . '_ACCESS';
}

// The rule for everybody: all, users, admins, off
function messagesAccessRule($config, $kind)
{
    $kinds = messagesAccessKinds();
    if ($kinds[$kind][1] != '') {
        $rule = call_user_func($kinds[$kind][1], $config);
    } else {
        $name = messagesAccessSetting($kind);
        $rule = isset($config[$name]) && in_array($config[$name], array('users', 'admins', 'off'), true) ? $config[$name] : '';
    }
    return $rule == '' ? 'all' : $rule;
}

function messagesAccessFits($rule, $user_id, $is_admin)
{
    return $rule != 'off' && ($is_admin || $rule == 'all' || ($rule == 'users' && $user_id));
}

// All the exceptions: who ("user:ID", "terminal:ID") => array(kind => 1 | 0)
function messagesAccessAll($config)
{
    $all = isset($config['MESSAGES_ACCESS_OWN']) ? json_decode((string)$config['MESSAGES_ACCESS_OWN'], true) : null;
    return is_array($all) ? array_filter($all, 'is_array') : array();
}

// A chat for this user or terminal. $check - a function of the chat (config, user_id, is_admin): it knows the rule and whether the module is there,
// a permission is the right of an administrator to see this chat and nothing more
function messagesAccessHas($config, $who, $kind, $user_id, $is_admin, $check = null)
{
    $all = messagesAccessAll($config);
    $own = $who != '' && isset($all[$who][$kind]) ? (int)$all[$who][$kind] : null;
    if ($own === 0) {
        return false;
    }
    $as_admin = $is_admin || $own === 1;
    return $check ? (bool)call_user_func($check, $config, $user_id, $as_admin) : messagesAccessFits(messagesAccessRule($config, $kind), $user_id, $as_admin);
}

// Saves what has come from the form: $values - kind => a rule
function messagesAccessSaveRules($config, $values)
{
    foreach (messagesAccessKinds() as $kind => $about) {
        if (isset($values[$kind]) && is_string($values[$kind])) {
            $name = messagesAccessSetting($kind);
            $value = $values[$kind] == 'all' && !$about[4] ? '' : $values[$kind];
            $config[$name] = messagesAccessRule(array($name => $value), $kind);
        }
    }
    return $config;
}

// $values - kind => '' | '1' | '0'; what was not in the form stays; null - no exceptions any more
function messagesAccessSaveOwn($config, $who, $values)
{
    $all = messagesAccessAll($config);
    $own = $values !== null && isset($all[$who]) ? $all[$who] : array();
    foreach (messagesAccessKinds() as $kind => $about) {
        if (!isset($values[$kind]) || !is_string($values[$kind])) {
            continue;
        }
        unset($own[$kind]);
        if ($values[$kind] === '1' || $values[$kind] === '0') {
            $own[$kind] = (int)$values[$kind];
        }
    }
    unset($all[$who]);
    if ($own) {
        $all[$who] = $own;
    }
    $config['MESSAGES_ACCESS_OWN'] = json_encode($all);
    return $config;
}

// Users and terminals for the settings: who => array(title, user_id, is_admin)
function messagesAccessPeople()
{
    $people = array();
    foreach (SQLSelect("SELECT * FROM users ORDER BY NAME") as $u) {
        $people['user:' . $u['ID']] = array($u['NAME'] != '' ? $u['NAME'] : $u['USERNAME'], (int)$u['ID'], !empty($u['IS_ADMIN']));
    }
    foreach (SQLSelect("SELECT ID, NAME, TITLE FROM terminals ORDER BY TITLE") as $t) {
        $people['terminal:' . $t['ID']] = array($t['TITLE'] != '' ? $t['TITLE'] : $t['NAME'], 0, false);
    }
    return $people;
}
