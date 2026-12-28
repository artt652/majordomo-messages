<?php
/*
 * Keenetic routers on the "Messages" page - from the keenetic module (whitevast/majordomo-keenetic).
 * The module is used as it is: its tables are read, requests and commands go through its own methods. The password,
 * the cookies and the serial number of the router never leave the server.
 */

function messagesKeeneticEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = is_file(DIR_MODULES . 'keenetic/keenetic.class.php') && SQLSelectOne("SHOW TABLES LIKE 'keenetic_routers'")
            && SQLSelectOne("SHOW TABLES LIKE 'keenetic_devices'") && SQLSelectOne("SHOW TABLES LIKE 'keenetic_connections'")
            && SQLSelectOne("SELECT ID FROM keenetic_routers LIMIT 1");
    }
    return (bool)$enabled;
}

// Who has the chat: admins (by default: it is the router of the house), users, off
function messagesKeeneticAccess($config)
{
    $access = isset($config['MESSAGES_KEENETIC_ACCESS']) ? (string)$config['MESSAGES_KEENETIC_ACCESS'] : '';
    return in_array($access, array('users', 'off'), true) ? $access : 'admins';
}

function messagesKeeneticAllowed($config, $user_id, $is_admin)
{
    $access = messagesKeeneticAccess($config);
    return $access != 'off' && ($is_admin || ($access == 'users' && $user_id)) && messagesKeeneticEnabled();
}

function messagesKeeneticModule()
{
    static $module = null;
    if ($module === null) {
        include_once(DIR_MODULES . 'keenetic/keenetic.class.php');
        $module = new keenetic();
        $module->getConfig();
    }
    return $module;
}

// Request to the router through the module; null - no answer. Warnings of the module must not get into the reply
function messagesKeeneticAsk($router, $path, $data, $save = false)
{
    ob_start();
    try {
        $res = messagesKeeneticModule()->getdata($router, $path, is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $save);
    } catch (Throwable $e) {
        $res = null;
    }
    ob_end_clean();
    return is_array($res) ? $res : null;
}

function messagesKeeneticRouter($id)
{
    $router = SQLSelectOne("SELECT * FROM keenetic_routers WHERE ID=" . (int)$id);
    return !empty($router['ID']) ? $router : null;
}

function messagesKeeneticRouters()
{
    $list = array();
    foreach (SQLSelect("SELECT ID, TITLE, MODEL FROM keenetic_routers ORDER BY ID") as $row) {
        $list[] = array('id' => (int)$row['ID'], 'title' => $row['TITLE'] != '' ? $row['TITLE'] : $row['MODEL']);
    }
    return $list;
}

function messagesKeeneticYes($value)
{
    return $value === true || $value === 1 || in_array(strtolower((string)$value), array('true', 'yes', 'up', '1'), true);
}

function messagesKeeneticBand($id)
{
    $bands = array('0' => '2.4', '1' => '5', '2' => '6');
    return (preg_match('/^WifiMaster(\d)/', (string)$id, $m) && isset($bands[$m[1]])) ? $bands[$m[1]] : '';
}

function messagesKeeneticStat($data)
{
    $stat = isset($data['show']['interface']['stat']) ? $data['show']['interface']['stat'] : null;
    return (is_array($stat) && isset($stat['rxbytes'], $stat['txbytes'])) ? array((float)$stat['rxbytes'], (float)$stat['txbytes']) : null;
}

// Why there is no answer: the module does not tell it. -> array(HTTP code, error of curl, bytes of the answer)
function messagesKeeneticProbe($router)
{
    $module = messagesKeeneticModule();
    $ch = curl_init(($module->isIP($router['ADDRESS']) ? 'http://' : 'https://') . $router['ADDRESS'] . '/rci/show/version');
    curl_setopt_array($ch, array(CURLOPT_COOKIE => (string)$router['COOKIES'], CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 6));
    $body = curl_exec($ch);
    $res = array((int)curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_errno($ch), strlen((string)$body));
    curl_close($ch);
    return $res;
}

// The session is over and the refusal has no text: the module takes this for silence and does not sign in again
function messagesKeeneticSignIn($router)
{
    ob_start();
    try {
        $cookies = messagesKeeneticModule()->auth($router['ADDRESS'], $router['LOGIN'], $router['PASSWORD']);
    } catch (Throwable $e) {
        $cookies = '';
    }
    ob_end_clean();
    if (!is_string($cookies) || $cookies == '') {
        return false;
    }
    $rec = array('ID' => $router['ID'], 'COOKIES' => $cookies);
    SQLUpdate('keenetic_routers', $rec);
    return true;
}

// The request for the page. A miss is looked into and asked again at once. $apart: the counters and the Mesh system are asked separately.
// $why: '' or why there is no answer: login, timeout, connect, code of the answer
function messagesKeeneticShow($router, $show, $wan, &$apart, &$why)
{
    $began = microtime(true);
    $good = function ($answer) { return !empty($answer[0]['show']['system']); };
    $request = function ($apart) use ($show, $wan) {
        if ($apart) {
            unset($show['mws']);
        }
        $list = array(array('show' => $show));
        if ($wan != '' && !$apart) {
            $list[] = array('show' => array('interface' => array('stat' => array('name' => $wan))));
        }
        return $list;
    };
    $why = '';
    $answer = messagesKeeneticAsk($router, '', $request($apart));
    if ($good($answer)) {
        return $answer;
    }
    $first = microtime(true) - $began;
    // the cycle of the module may have signed in meanwhile
    $router = messagesKeeneticRouter($router['ID']);
    list($code, $error, $size) = messagesKeeneticProbe($router);
    $refused = in_array($code, array(401, 403));
    if ($refused) {
        // with a text the module has tried it already: not twice, the router may block the address
        $why = $size || !messagesKeeneticSignIn($router) ? 'login' : '';
    } elseif ($code != 200) {
        $why = $code ? (string)$code : ($error == 28 ? 'timeout' : 'connect');
    } elseif ($first > 8) {
        $why = 'timeout';
    }
    if ($why == '') {
        $router = $refused ? messagesKeeneticRouter($router['ID']) : $router;
        $answer = messagesKeeneticAsk($router, '', $request($apart));
        if (!$good($answer) && !$apart) {
            $answer = messagesKeeneticAsk($router, '', $request(true));
            $apart = $good($answer);
        }
        $why = $good($answer) ? '' : 'answer';
    }
    // the cycle that writes charts asks all day long: the same trouble is written once an hour
    static $said = array();
    $trouble = $router['ID'] . $code . $error . $why;
    if (isset($said[$trouble]) && time() - $said[$trouble] < 3600) {
        return $why == '' ? $answer : null;
    }
    $said[$trouble] = time();
    DebMes('Keenetic ' . $router['ID'] . ': no answer in ' . round($first, 1) . ' s, short request: HTTP ' . $code . ', curl ' . $error . ', ' . $size . ' bytes; '
        . ($why != '' ? 'given up: ' . $why : 'asked again: ok' . ($apart ? ', counters and Mesh apart' : '')), 'app_messages');
    return $why == '' ? $answer : null;
}

// What the router tells now. $wan - the active connection of the previous answer: its counters come in the same request
function messagesKeeneticLive($router, $wan = '', $apart = false, &$why = '')
{
    $wan = preg_match('~^[\w/.-]{1,60}$~', (string)$wan) ? (string)$wan : '';
    $stat = function ($name) {
        return array('show' => array('interface' => array('stat' => array('name' => $name))));
    };
    $empty = new stdClass();
    $show = array('system' => $empty, 'version' => $empty, 'internet' => array('status' => $empty), 'interface' => $empty, 'ip' => array('hotspot' => $empty));
    if (!empty($router['MWS'])) {
        $show['mws'] = array('member' => $empty);
    }
    $answer = messagesKeeneticShow($router, $show, $wan, $apart, $why);
    if (!$answer) {
        return null;
    }
    $now = microtime(true);
    if ($apart) {
        $wan = '';
        $router = messagesKeeneticRouter($router['ID']);
        $more = !empty($router['MWS']) ? messagesKeeneticAsk($router, '', array('show' => array('mws' => array('member' => $empty)))) : null;
        if (isset($more['show']['mws'])) {
            $answer[0]['show']['mws'] = $more['show']['mws'];
        }
    }
    $show = $answer[0]['show'] + array('interface' => array(), 'version' => array(), 'internet' => array(), 'ip' => array(), 'mws' => array());
    $system = $show['system'] + array('cpuload' => 0, 'uptime' => 0, 'memory' => '');
    $live = array('t' => round($now, 2), 'apart' => $apart ? 1 : 0, 'cpu' => (int)$system['cpuload'], 'uptime' => (int)$system['uptime'], 'host' => isset($system['hostname']) ? (string)$system['hostname'] : '',
        'fw' => isset($show['version']['title']) ? (string)$show['version']['title'] : '');
    if (preg_match('~^(\d+)/(\d+)$~', (string)$system['memory'], $m) && $m[2] > 0) {
        $live['memory'] = array((int)$m[1] * 1024, (int)$m[2] * 1024);
    }
    if (isset($system['conntotal'], $system['connfree'])) {
        $live['sessions'] = array((int)$system['conntotal'] - (int)$system['connfree'], (int)$system['conntotal']);
    }

    $status = isset($show['internet']['status']) && is_array($show['internet']['status']) ? $show['internet']['status'] : array();
    $live['internet'] = messagesKeeneticYes(isset($status['internet']) ? $status['internet'] : false) ? 1 : 0;
    $faces = array();
    $masters = array();
    $ports = array();
    $ssids = array();
    $gate = '';
    foreach ((array)$show['interface'] as $key => $face) {
        if (!is_array($face)) {
            continue;
        }
        $face += array('id' => (string)$key, 'type' => '', 'description' => '', 'state' => '', 'connected' => '', 'link' => '');
        $id = (string)$face['id'];
        if (isset($face['port']) && is_array($face['port'])) {
            foreach (isset($face['port']['id']) ? array($face['port']) : $face['port'] as $port) {
                if (is_array($port)) {
                    $label = isset($port['label']) ? (string)$port['label'] : (isset($port['id']) ? (string)$port['id'] : '');
                    $ports[$label] = array('label' => $label, 'up' => messagesKeeneticYes(isset($port['link']) ? $port['link'] : '') ? 1 : 0, 'speed' => isset($port['speed']) ? (int)$port['speed'] : 0,
                        'half' => isset($port['duplex']) && $port['duplex'] == 'half' ? 1 : 0);
                }
            }
        }
        if ($face['type'] == 'WifiMaster') {
            $masters[$id] = array('band' => messagesKeeneticBand($id), 'on' => messagesKeeneticYes($face['state']) ? 1 : 0, 'channel' => isset($face['channel']) ? (int)$face['channel'] : 0,
                'width' => isset($face['bandwidth']) ? (int)$face['bandwidth'] : 0, 'temp' => isset($face['temperature']) ? (float)$face['temperature'] : 0, 'nets' => array());
        }
        if ($face['type'] == 'AccessPoint' && isset($face['ssid'])) {
            $ssids[$id] = (string)$face['ssid'];
        }
        $global = messagesKeeneticYes(isset($face['global']) ? $face['global'] : false);
        $faces[$id] = array('id' => $id, 'title' => (string)$face['description'], 'type' => (string)$face['type'], 'on' => messagesKeeneticYes($face['state']) ? 1 : 0, 'up' => messagesKeeneticYes($face['connected']) ? 1 : 0,
            'ip' => isset($face['address']) ? (string)$face['address'] : '', 'uptime' => isset($face['uptime']) ? (int)$face['uptime'] : 0, 'global' => $global ? 1 : 0, 'priority' => isset($face['priority']) ? (int)$face['priority'] : 0);
        if ($global && messagesKeeneticYes(isset($face['defaultgw']) ? $face['defaultgw'] : false) && $faces[$id]['up']) {
            $gate = $id;
        }
    }
    foreach ($ssids as $id => $ssid) {
        $master = strtok($id, '/');
        if (isset($masters[$master]) && $faces[$id]['on']) {
            $masters[$master]['nets'][] = $ssid;
        }
    }
    ksort($ports, SORT_NATURAL);
    $live['wifi'] = array_values($masters);
    $live['ports'] = array_values($ports);
    if ($gate == '' && isset($status['gateway']['interface']) && !empty($faces[$status['gateway']['interface']]['up'])) {
        $gate = (string)$status['gateway']['interface'];
    }
    if ($gate != '') {
        $live['wan'] = $faces[$gate];
        $counters = $gate == $wan ? messagesKeeneticStat(isset($answer[1]) ? $answer[1] : null) : null;
        if (!$counters && $gate != $wan) {
            $more = messagesKeeneticAsk($router, '', array($stat($gate)));
            $counters = messagesKeeneticStat(isset($more[0]) ? $more[0] : null);
            $live['wan_t'] = round(microtime(true), 2);
        }
        if ($counters) {
            $live['wan']['bytes'] = $counters;
        }
    }

    // extenders of a Mesh system
    $members = array();
    $live['mesh'] = array();
    foreach (isset($show['mws']['member']) && is_array($show['mws']['member']) ? $show['mws']['member'] : array() as $member) {
        if (!is_array($member)) {
            continue;
        }
        $title = !empty($member['known-host']) ? (string)$member['known-host'] : (isset($member['model']) ? (string)$member['model'] : '');
        if (isset($member['cid'])) {
            $members[(string)$member['cid']] = $title;
        }
        $live['mesh'][] = array('title' => $title, 'model' => isset($member['model']) ? (string)$member['model'] : '', 'ip' => isset($member['ip']) ? (string)$member['ip'] : '', 'fw' => isset($member['fw']) ? (string)$member['fw'] : '',
            'clients' => isset($member['associations']) && is_numeric($member['associations']) ? (int)$member['associations'] : -1,
            'cpu' => isset($member['system']['cpuload']) ? (int)$member['system']['cpuload'] : -1, 'uptime' => isset($member['system']['uptime']) ? (int)$member['system']['uptime'] : 0);
    }

    $live['hosts'] = array();
    foreach (isset($show['ip']['hotspot']['host']) && is_array($show['ip']['hotspot']['host']) ? $show['ip']['hotspot']['host'] : array() as $host) {
        if (!is_array($host) || empty($host['mac'])) {
            continue;
        }
        $far = isset($host['mws']) && is_array($host['mws']) ? $host['mws'] : array();
        $air = $far + $host;
        $name = !empty($host['name']) ? (string)$host['name'] : (isset($host['hostname']) ? (string)$host['hostname'] : '');
        $ip = isset($host['ip']) && $host['ip'] != '0.0.0.0' ? (string)$host['ip'] : '';
        $wifi = !empty($air['ap']);
        $active = !empty($host['active']);
        // as the module counts it: a WiFi device has no link at all when it is gone
        $online = $ip != '' && $active && (isset($host['link']) ? $host['link'] == 'up' : !$wifi);
        $item = array('name' => $name, 'host' => isset($host['hostname']) ? (string)$host['hostname'] : '', 'ip' => $ip, 'online' => $online ? 1 : 0,
            'wifi' => $wifi ? 1 : 0, 'known' => empty($host['registered']) ? 0 : 1, 'blocked' => isset($host['access']) && $host['access'] == 'deny' ? 1 : 0,
            'uptime' => isset($host['uptime']) ? (int)$host['uptime'] : 0, 'net' => isset($host['interface']['description']) ? (string)$host['interface']['description'] : '',
            'bytes' => array(isset($host['txbytes']) ? (float)$host['txbytes'] : 0, isset($host['rxbytes']) ? (float)$host['rxbytes'] : 0)); // to the device, from the device
        if (isset($host['last-seen']) && !$item['online']) {
            $item['seen'] = (int)$host['last-seen'];
        }
        if ($wifi) {
            $item += array('band' => messagesKeeneticBand($air['ap']), 'ssid' => isset($air['ssid']) ? (string)$air['ssid'] : (isset($ssids[$air['ap']]) ? $ssids[$air['ap']] : ''), 'rssi' => isset($air['rssi']) ? (int)$air['rssi'] : 0,
                'rate' => isset($air['txrate']) ? (int)$air['txrate'] : 0, 'width' => isset($air['ht']) ? (int)$air['ht'] : 0, 'mode' => isset($air['mode']) ? (string)$air['mode'] : '');
            if (isset($far['cid'], $members[(string)$far['cid']])) {
                $item['via'] = $members[(string)$far['cid']];
            }
        } elseif (isset($host['speed'])) {
            $item['rate'] = (int)$host['speed'];
        }
        $live['hosts'][strtolower((string)$host['mac'])] = $item;
    }
    $live['faces'] = $faces;
    return $live;
}

// Everything for the page: the tables of the module and the live data on top of them
function messagesKeeneticState($router, $wan, $is_admin, $apart = false)
{
    $why = '';
    $live = messagesKeeneticLive($router, $wan, $apart, $why);
    $hosts = $live ? $live['hosts'] : array();
    $faces = $live ? $live['faces'] : array();
    $link = (string)$router['HREF_FW'];
    $new = (string)$router['NEW_FIRMWARE'];
    $res = array('ok' => 1, 'id' => (int)$router['ID'], 'routers' => messagesKeeneticRouters(), 'admin' => $is_admin ? 1 : 0,
        'title' => $router['TITLE'], 'model' => $router['MODEL'], 'online' => $live ? 1 : 0, 'why' => $why, 'internet' => $live ? $live['internet'] : ((int)$router['STATUS'] && (int)$router['INET_STATUS'] ? 1 : 0),
        'fw' => ($live && $live['fw'] != '') ? $live['fw'] : $router['FIRMWARE'], 'fw_new' => ($new != '' && $new != $router['FIRMWARE']) ? $new : '', 'fw_link' => preg_match('~^https?://~', $link) ? $link : '',
        'cycle' => (int)$router['REQ_PERIOD'] > 0 && time() - (int)gg('cycle_keeneticRun') < 120 ? 1 : 0, 'log' => '', 'devices' => array(), 'links' => array());
    foreach (SQLSelect("SELECT ID, TITLE, MAC, IP, STATUS, TYPE_CONNECT, REGISTERED, LOG, UPDATED FROM keenetic_devices WHERE ROUTER_ID=" . (int)$router['ID']) as $row) {
        $log = implode("\n", array_slice(preg_split('/\R/u', trim((string)$row['LOG'])), 0, 30));
        if ($row['MAC'] == '0.0.0.0.0.0') { // the record "Internet" of the module
            $res['log'] = $log;
            continue;
        }
        $mac = strtolower($row['MAC']);
        $item = array('id' => (int)$row['ID'], 'mac' => $mac, 'log' => $log, 'changed' => max(0, (int)strtotime((string)$row['UPDATED'])));
        if (isset($hosts[$mac])) {
            $item += $hosts[$mac];
            unset($hosts[$mac]);
        } else {
            $item += array('name' => $row['TITLE'], 'ip' => $row['IP'] == '0.0.0.0' ? '' : $row['IP'], 'online' => (!$live && $row['STATUS']) ? 1 : 0, 'wifi' => (int)$row['TYPE_CONNECT'], 'known' => (int)$row['REGISTERED'], 'blocked' => 0);
        }
        $res['devices'][] = $item;
    }
    foreach ($hosts as $mac => $item) {
        $res['devices'][] = array('id' => 0, 'mac' => $mac, 'log' => '', 'changed' => 0) + $item;
    }
    foreach (SQLSelect("SELECT * FROM keenetic_connections WHERE ROUTER_ID=" . (int)$router['ID']) as $row) {
        $item = array('id' => (int)$row['ID'], 'face' => $row['CONN_ID'], 'changed' => max(0, (int)strtotime((string)$row['UPDATED'])));
        if (isset($faces[$row['CONN_ID']])) {
            $face = $faces[$row['CONN_ID']];
            unset($face['id']);
            $item += $face;
        } else {
            $item += array('title' => $row['TITLE'], 'type' => $row['TYPE'], 'on' => (int)$row['STATE'], 'up' => (int)$row['STATUS'], 'ip' => $row['ADDRESS'], 'uptime' => 0, 'global' => 0, 'priority' => 0);
        }
        $item['main'] = ($live && isset($live['wan']) && $live['wan']['id'] == $row['CONN_ID']) ? 1 : 0;
        $res['links'][] = $item;
    }
    if ($live) {
        unset($live['hosts'], $live['faces'], $live['fw'], $live['internet']);
        $res['live'] = $live;
    }
    return $res;
}

// Commands. -> '' or a code of the error
function messagesKeeneticDo($router, $do, $id, $on, $is_admin)
{
    if (!$is_admin && $do != 'wake') {
        return 'no_access';
    }
    $own = function ($table) use ($router, $id) {
        $row = SQLSelectOne("SELECT * FROM " . $table . " WHERE ID=" . (int)$id . " AND ROUTER_ID=" . (int)$router['ID']);
        return !empty($row['ID']) ? $row : null;
    };
    if ($do == 'link') {
        $row = $own('keenetic_connections');
        if (!$row) {
            return 'gone';
        }
        ob_start();
        try {
            $state = messagesKeeneticModule()->changeConnection($row['ID'], $on ? 1 : 0);
        } catch (Throwable $e) {
            $state = !$on;
        }
        ob_end_clean();
        return (bool)$state == (bool)$on ? '' : 'failed';
    }
    if ($do == 'wake' || $do == 'access') {
        $row = $own('keenetic_devices');
        if (!$row || !preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i', $row['MAC'])) {
            return 'gone';
        }
        if ($do == 'wake') {
            return messagesKeeneticAsk($router, 'ip/hotspot/wake', array('mac' => $row['MAC'])) === null ? 'failed' : '';
        }
        if (messagesKeeneticAsk($router, '', array('ip' => array('hotspot' => array('host' => array('mac' => $row['MAC'], $on ? 'permit' : 'deny' => true)))), true) === null) {
            return 'failed';
        }
        // the router says nothing about a field it did not understand: look at the result
        $now = messagesKeeneticAsk($router, '', array('show' => array('ip' => array('hotspot' => array('mac' => $row['MAC'])))));
        $host = isset($now['show']['ip']['hotspot']['host'][0]) ? $now['show']['ip']['hotspot']['host'][0] : array();
        return (isset($host['access']) && $host['access'] == ($on ? 'permit' : 'deny')) ? '' : 'failed';
    }
    if ($do == 'reboot' || $do == 'firmware') {
        if ($do == 'firmware' && ($router['NEW_FIRMWARE'] == '' || $router['NEW_FIRMWARE'] == $router['FIRMWARE'])) {
            return 'gone';
        }
        if (messagesKeeneticAsk($router, 'show/system', '') === null) {
            return 'failed';
        }
        // it may go down before it answers, so the answer is not looked at
        messagesKeeneticAsk(messagesKeeneticRouter($router['ID']), $do == 'reboot' ? 'system/reboot' : 'components/commit', '{}');
        return '';
    }
    return 'gone';
}
