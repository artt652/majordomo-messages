<?php
/*
 * Keenetic: speeds and load are written while nobody looks at the chat (optional, off by default). scripts/cycle_app_messages_keenetic.php
 * asks the routers once in a period; speeds are counted from the counters of traffic, so they are the average of the period.
 */

define('MESSAGES_KEENETIC_CYCLE', 'cycle_app_messages_keenetic');

// How many days are kept; 0 - nothing is written
function messagesKeeneticLogDays($config)
{
    $days = isset($config['MESSAGES_KEENETIC_LOG']) ? (int)$config['MESSAGES_KEENETIC_LOG'] : 0;
    return in_array($days, array(1, 7, 30), true) ? $days : 0;
}

// Minutes between the questions
function messagesKeeneticLogPeriod($config)
{
    $period = isset($config['MESSAGES_KEENETIC_LOG_PERIOD']) ? (int)$config['MESSAGES_KEENETIC_LOG_PERIOD'] : 1;
    return in_array($period, array(1, 5, 10), true) ? $period : 1;
}

function messagesKeeneticLogOn($config)
{
    return messagesKeeneticAccess($config) != 'off' ? messagesKeeneticLogDays($config) : 0;
}

function messagesKeeneticLogReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_keenetic_log (ID int(10) unsigned NOT NULL auto_increment, ROUTER_ID int(10) NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0',"
            . " CPU float NOT NULL DEFAULT '0', MEMORY float NOT NULL DEFAULT '0', WAN varchar(60) NOT NULL DEFAULT '', DOWN float NOT NULL DEFAULT '-1', UP float NOT NULL DEFAULT '-1',"
            . " HOSTS mediumtext, PRIMARY KEY (ID), KEY ROUTER_ID (ROUTER_ID, ADDED), KEY ADDED (ADDED))");
        $ready = true;
    }
}

function messagesKeeneticLogConfig()
{
    $module = new app_messages();
    $module->getConfig();
    return is_array($module->config) ? $module->config : array();
}

function messagesKeeneticLogCode()
{
    clearstatcache();
    return filemtime(__FILE__) . ':' . filemtime(dirname(__FILE__) . '/messages_keenetic.inc.php');
}

// MajorDoMo starts a cycle in half a minute after it is asked
function messagesKeeneticLogStart($now = false)
{
    if ((int)getGlobal(MESSAGES_KEENETIC_CYCLE . 'Run') < time() - 120 && ($now || time() - (int)getGlobal(MESSAGES_KEENETIC_CYCLE . 'Asked') > 120)) {
        setGlobal(MESSAGES_KEENETIC_CYCLE . 'Asked', time());
        setGlobal(MESSAGES_KEENETIC_CYCLE . 'Control', 'start');
    }
}

// Mbit/s between two answers; null - not known: the first answer, the counters began anew, too long ago
function messagesKeeneticLogSpeed(&$before, $key, $t, $bytes, $longest)
{
    $was = isset($before[$key]) ? $before[$key] : null;
    $before[$key] = array($t, $bytes);
    if (!$was || $t - $was[0] < 1 || $t - $was[0] > $longest || $bytes[0] < $was[1][0] || $bytes[1] < $was[1][1]) {
        return null;
    }
    return array(round(($bytes[0] - $was[1][0]) * 8e-6 / ($t - $was[0]), 3), round(($bytes[1] - $was[1][1]) * 8e-6 / ($t - $was[0]), 3));
}

// One answer of a router -> a row of the log. $state: what is remembered between the answers. -> '' or why there is no answer
function messagesKeeneticLogWrite($router, &$state, $longest)
{
    $state += array('wan' => '', 'apart' => false, 'before' => array());
    $why = '';
    $live = messagesKeeneticLive($router, $state['wan'], $state['apart'], $why);
    if (!$live) {
        return $why != '' ? $why : 'answer';
    }
    $state['apart'] = !empty($live['apart']);
    $rec = array('ROUTER_ID' => (int)$router['ID'], 'ADDED' => (int)$live['t'], 'CPU' => $live['cpu'], 'MEMORY' => !empty($live['memory'][1]) ? round($live['memory'][0] / $live['memory'][1] * 100, 1) : 0);
    if (isset($live['wan'])) {
        $state['wan'] = $rec['WAN'] = $live['wan']['id'];
        if (isset($live['wan']['bytes'])) {
            $speed = messagesKeeneticLogSpeed($state['before'], 'wan:' . $rec['WAN'], isset($live['wan_t']) ? $live['wan_t'] : $live['t'], $live['wan']['bytes'], $longest);
            if ($speed) {
                list($rec['DOWN'], $rec['UP']) = $speed;
            }
        }
    }
    $hosts = array();
    foreach ($live['hosts'] as $mac => $host) {
        $speed = messagesKeeneticLogSpeed($state['before'], $mac, $live['t'], $host['bytes'], $longest);
        // silent devices are not written: most of them are silent most of the time
        if ($speed && $speed[0] + $speed[1] >= 0.005) {
            $hosts[$mac] = $speed;
        }
    }
    $rec['HOSTS'] = $hosts ? json_encode($hosts) : '';
    SQLInsert('messages_keenetic_log', $rec);
    return '';
}

// The work of the cycle; $tick() returns false when it is time to exit
function messagesKeeneticLogLoop($tick)
{
    messagesKeeneticLogReady();
    $code = messagesKeeneticLogCode();
    $states = $next = array();
    $looked = $cleaned = $period = 0;
    while ($tick()) {
        if (time() - $looked >= 30) {
            $looked = time();
            $config = messagesKeeneticLogConfig();
            $days = messagesKeeneticLogOn($config);
            if (!$days) {
                echo date('H:i:s') . ' Writing is turned off' . PHP_EOL;
                return;
            }
            if (messagesKeeneticLogCode() != $code) { // the files of the module are new
                setGlobal(MESSAGES_KEENETIC_CYCLE . 'Control', 'restart');
                return;
            }
            if ($period != messagesKeeneticLogPeriod($config) * 60) {
                $period = messagesKeeneticLogPeriod($config) * 60;
                $next = array();
            }
            if (time() - $cleaned >= 3600) {
                $cleaned = time();
                SQLExec("DELETE FROM messages_keenetic_log WHERE ADDED<" . (time() - $days * 86400));
            }
        }
        foreach (SQLSelect("SELECT ID FROM keenetic_routers ORDER BY ID") as $row) {
            $id = (int)$row['ID'];
            if (isset($next[$id]) && time() < $next[$id]) {
                continue;
            }
            $router = messagesKeeneticRouter($id);
            if (!$router || !$tick()) {
                continue;
            }
            if (!isset($states[$id])) {
                $states[$id] = array();
            }
            $began = time();
            $why = messagesKeeneticLogWrite($router, $states[$id], $period * 3);
            // a router that does not let in may take frequent questions for guessing the password
            $next[$id] = $began + ($why == 'login' ? max($period, 600) : $period);
        }
        sleep(1);
    }
}

// Lines for the page: $keys - "load", "wan:<connection>", MAC of a device; $minutes - how long ago they begin.
// -> array('now', 'step' - seconds between the points, 'lines' => key => [[time, value, value], ...])
function messagesKeeneticLogLines($router, $minutes, $keys, $config)
{
    messagesKeeneticLogReady();
    $now = time();
    $from = $now - $minutes * 60;
    $step = max(messagesKeeneticLogPeriod($config) * 60, (int)ceil($minutes * 60 / 180));
    $where = "ROUTER_ID=" . (int)$router['ID'];
    $lines = array();
    $macs = array();
    foreach (array_slice(array_unique($keys), 0, 20) as $key) {
        if ($key == 'load' || strpos($key, 'wan:') === 0) {
            $wan = $key != 'load';
            $lines[$key] = array();
            foreach (SQLSelect("SELECT ROUND(AVG(ADDED)) T, AVG(" . ($wan ? 'DOWN' : 'CPU') . ") A, AVG(" . ($wan ? 'UP' : 'MEMORY') . ") B FROM messages_keenetic_log WHERE " . $where . " AND ADDED>" . $from
                . ($wan ? " AND DOWN>=0 AND WAN='" . DBSafe(substr($key, 4)) . "'" : '') . " GROUP BY FLOOR(ADDED/" . $step . ") ORDER BY T") as $row) {
                $lines[$key][] = array((int)$row['T'], round($row['A'], 3), round($row['B'], 3));
            }
        } elseif (preg_match('/^[0-9a-f:]{17}$/', $key)) {
            $macs[$key] = array();
        }
    }
    if ($macs) {
        // by days: a month of rows with all devices is too much for the memory at once
        for ($at = $from; $at < $now; $at += 86400) {
            foreach (SQLSelect("SELECT ADDED, HOSTS FROM messages_keenetic_log WHERE " . $where . " AND DOWN>=0 AND ADDED>" . $at . " AND ADDED<=" . min($now, $at + 86400) . " ORDER BY ADDED") as $row) {
                $hosts = $row['HOSTS'] != '' ? json_decode($row['HOSTS'], true) : array();
                $part = (int)floor($row['ADDED'] / $step);
                foreach ($macs as $mac => $parts) {
                    $speed = isset($hosts[$mac]) ? $hosts[$mac] : array(0, 0);
                    $sum = isset($parts[$part]) ? $parts[$part] : array(0, 0, 0, 0);
                    $macs[$mac][$part] = array($sum[0] + $row['ADDED'], $sum[1] + $speed[0], $sum[2] + $speed[1], $sum[3] + 1);
                }
            }
        }
        foreach ($macs as $mac => $parts) {
            $lines[$mac] = array();
            foreach ($parts as $sum) {
                $lines[$mac][] = array((int)round($sum[0] / $sum[3]), round($sum[1] / $sum[3], 3), round($sum[2] / $sum[3], 3));
            }
        }
    }
    return array('now' => $now, 'step' => $step, 'lines' => $lines);
}
