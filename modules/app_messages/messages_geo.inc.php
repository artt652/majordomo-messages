<?php
// The "Location" chat: positions of the users marked by the Android app. Works alone, with the GPS module (app_gpstrack) the
// points also go there: its places, actions and user properties work as with any other tracker, its devices are seen in the chat.

define('MESSAGES_GEO_DAYS', 30);
define('MESSAGES_GEO_TILES', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png');

// Who has the chat and marks a position: users (default) | admins | off
function messagesGeoAccess($config)
{
    $access = isset($config['MESSAGES_GEO_ACCESS']) ? (string)$config['MESSAGES_GEO_ACCESS'] : '';
    return in_array($access, array('admins', 'off'), true) ? $access : 'users';
}

function messagesGeoAllowed($config, $user_id, $is_admin)
{
    $access = messagesGeoAccess($config);
    return $access != 'off' && ($is_admin || ($access == 'users' && $user_id));
}

// Address of the map pictures, '' - the default one
function messagesGeoTilesClean($url)
{
    $url = trim((string)$url);
    if (!preg_match('~^https?://[^\s"\'<>\\\\]+$~', $url) || !strpos($url, '{z}') || !strpos($url, '{x}') || !strpos($url, '{y}') || strpos($url, 'YOUR_API_KEY')) {
        return '';
    }
    // tiles of Yandex are of another projection unless asked: places would be drawn kilometers away
    if (messagesGeoTilesYandex($url)) {
        $url = preg_replace('~([?&])projection=[^&]*&?~', '$1', $url);
        $url = rtrim($url, '?&') . (strpos($url, '?') ? '&' : '?') . 'projection=web_mercator';
    }
    return $url;
}

function messagesGeoTilesYandex($url)
{
    return (bool)preg_match('~^https?://tiles\.api-maps\.yandex\.~', $url);
}

// Zoom of the pictures of one place, 0 - each its own
function messagesGeoZoom($config)
{
    $zoom = isset($config['MESSAGES_GEO_ZOOM']) ? (int)$config['MESSAGES_GEO_ZOOM'] : 0;
    return $zoom >= 10 && $zoom <= 19 ? $zoom : 0;
}

function messagesGeoTiles($config)
{
    $url = messagesGeoTilesClean(isset($config['MESSAGES_GEO_TILES']) ? $config['MESSAGES_GEO_TILES'] : '');
    return $url != '' ? $url : MESSAGES_GEO_TILES;
}

function messagesGeoReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_geo (ID int(10) unsigned NOT NULL auto_increment, USER_ID int(10) NOT NULL DEFAULT '0',"
            . " LAT double NOT NULL DEFAULT '0', LON double NOT NULL DEFAULT '0', ACCURACY int(10) NOT NULL DEFAULT '0', SPEED float NOT NULL DEFAULT '0',"
            . " BATTERY int(5) NOT NULL DEFAULT '-1', CHARGING int(3) NOT NULL DEFAULT '0', SINCE int(10) NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0',"
            . " PRIMARY KEY (ID), KEY USER_ID (USER_ID, ADDED), KEY ADDED (ADDED))");
        $ready = true;
    }
}

function messagesGeoModule()
{
    static $has = null;
    if ($has === null) {
        $has = is_file(DIR_MODULES . 'app_gpstrack/app_gpstrack.class.php') && SQLSelectOne("SHOW TABLES LIKE 'gpsdevices'") && SQLSelectOne("SHOW TABLES LIKE 'gpslog'");
    }
    return $has;
}

function messagesGeoWay($lat1, $lon1, $lat2, $lon2)
{
    $r = M_PI / 180;
    $a = pow(sin(($lat2 - $lat1) * $r / 2), 2) + cos($lat1 * $r) * cos($lat2 * $r) * pow(sin(($lon2 - $lon1) * $r / 2), 2);
    return 12742000 * asin(min(1, sqrt($a)));
}

// $in - fields of the request; -> array('error' => ...) or the point
function messagesGeoPoint($in)
{
    $number = function ($name, $min, $max) use ($in) {
        return (isset($in[$name]) && is_numeric($in[$name]) && $in[$name] >= $min && $in[$name] <= $max) ? (float)$in[$name] : null;
    };
    $point = array('lat' => $number('lat', -90, 90), 'lon' => $number('lon', -180, 180));
    if ($point['lat'] === null || $point['lon'] === null || ($point['lat'] == 0 && $point['lon'] == 0)) {
        return array('error' => 'point');
    }
    $point['accuracy'] = (int)$number('accuracy', 0, 1000000);
    $point['alt'] = (float)$number('alt', -1000, 100000);
    $point['speed'] = round((float)$number('speed', 0, 2000), 1);
    $battery = $number('battery', 0, 100);
    $point['battery'] = $battery === null ? -1 : (int)$battery;
    $point['charging'] = empty($in['charging']) ? 0 : 1;
    $point['provider'] = isset($in['provider']) ? preg_replace('/\W+/', '', (string)$in['provider']) : '';
    return $point;
}

// While the person stays in one place there are two points of it: the first and the last one
function messagesGeoSave($user_id, $point)
{
    messagesGeoReady();
    $now = time();
    $rec = array('USER_ID' => (int)$user_id, 'LAT' => $point['lat'], 'LON' => $point['lon'], 'ACCURACY' => $point['accuracy'], 'SPEED' => $point['speed'],
        'BATTERY' => $point['battery'], 'CHARGING' => $point['charging'], 'SINCE' => $now, 'ADDED' => $now);
    $last = SQLSelect("SELECT * FROM messages_geo WHERE USER_ID=" . (int)$user_id . " ORDER BY ID DESC LIMIT 2");
    $same = function ($row) use ($point) {
        return messagesGeoWay($row['LAT'], $row['LON'], $point['lat'], $point['lon']) <= max(30, min(300, max($row['ACCURACY'], $point['accuracy'])));
    };
    if (count($last) == 2 && $same($last[0]) && $same($last[1])) {
        $rec['ID'] = $last[0]['ID'];
        $rec['SINCE'] = $last[0]['SINCE'];
        SQLUpdate('messages_geo', $rec);
    } else {
        SQLInsert('messages_geo', $rec);
    }
}

// The rest of MajorDoMo: the GPS module, without it - the same properties of the object of the user. May run scenarios
function messagesGeoTell($user, $point)
{
    if (messagesGeoModule()) {
        $id = 'app_messages_' . (int)$user['ID'];
        if (!SQLSelectOne("SELECT ID FROM gpsdevices WHERE DEVICEID='" . $id . "'")) {
            $device = array('TITLE' => trim($user['NAME'] . ' (' . messagesLang('MESSAGES_TITLE') . ')'), 'USER_ID' => (int)$user['ID'], 'DEVICEID' => $id);
            SQLInsert('gpsdevices', $device);
        }
        $fields = array('latitude' => $point['lat'], 'longitude' => $point['lon'], 'altitude' => $point['alt'], 'accuracy' => $point['accuracy'], 'speed' => $point['speed'],
            'battlevel' => max(0, $point['battery']), 'charging' => $point['charging'], 'provider' => $point['provider'], 'deviceid' => $id, 'location' => '', 'address' => '', 'token' => '');
        $saved = $_REQUEST;
        $_REQUEST = $fields; // the module reads the request itself
        ob_start();
        include_once(DIR_MODULES . 'app_gpstrack/app_gpstrack.class.php');
        $module = new app_gpstrack();
        $module->processIncomingLogData();
        ob_end_clean();
        $_REQUEST = $saved;
        return;
    }
    $object = isset($user['LINKED_OBJECT']) ? trim((string)$user['LINKED_OBJECT']) : '';
    if ($object == '' || !getObject($object)) {
        return;
    }
    setGlobal($object . '.Coordinates', $point['lat'] . ',' . $point['lon']);
    setGlobal($object . '.CoordinatesUpdated', date('H:i'));
    setGlobal($object . '.CoordinatesUpdatedTimestamp', time());
    setGlobal($object . '.CurrentSpeed', $point['speed']);
    if ($point['battery'] >= 0) {
        setGlobal($object . '.BattLevel', $point['battery']);
        setGlobal($object . '.Charging', $point['charging']);
    }
}

// Places of the GPS module
function messagesGeoZones()
{
    $zones = array();
    if (messagesGeoModule()) {
        foreach (SQLSelect("SELECT * FROM gpslocations ORDER BY TITLE") as $row) {
            $zones[] = array('title' => $row['TITLE'], 'lat' => (float)$row['LAT'], 'lon' => (float)$row['LON'], 'range' => $row['RANGE'] > 0 ? (int)$row['RANGE'] : 500, 'home' => empty($row['IS_HOME']) ? 0 : 1);
        }
    }
    return $zones;
}

// The last point of every user, the newest of the app and of the trackers of the GPS module
function messagesGeoList($users)
{
    messagesGeoReady();
    $list = $zones = array();
    foreach (SQLSelect("SELECT g.* FROM messages_geo g INNER JOIN (SELECT MAX(ID) AS ID FROM messages_geo GROUP BY USER_ID) t ON g.ID=t.ID") as $row) {
        $list[(int)$row['USER_ID']] = array('lat' => (float)$row['LAT'], 'lon' => (float)$row['LON'], 'accuracy' => (int)$row['ACCURACY'], 'speed' => (float)$row['SPEED'],
            'battery' => (int)$row['BATTERY'], 'charging' => (int)$row['CHARGING'], 'since' => (int)$row['SINCE'], 'ts' => (int)$row['ADDED']);
    }
    if (messagesGeoModule()) {
        foreach (SQLSelect("SELECT * FROM gpsdevices WHERE USER_ID>0 AND DEVICEID NOT LIKE 'app\\_messages\\_%'") as $row) {
            $ts = (int)strtotime((string)$row['UPDATED']);
            $id = (int)$row['USER_ID'];
            if ($ts > 0 && (float)$row['LAT'] != 0 && (empty($list[$id]) || $list[$id]['ts'] < $ts)) {
                $list[$id] = array('lat' => (float)$row['LAT'], 'lon' => (float)$row['LON'], 'accuracy' => 0, 'speed' => (float)$row['SPEED'],
                    'battery' => (int)$row['BATTLEVEL'] > 0 ? (int)$row['BATTLEVEL'] : -1, 'charging' => 0, 'since' => 0, 'ts' => $ts, 'device' => $row['TITLE']);
            }
        }
        $zones = messagesGeoZones();
    }
    $res = array();
    foreach ($list as $id => $row) {
        if (!isset($users[$id])) {
            continue;
        }
        $row['id'] = $id;
        $row['ago'] = max(0, time() - $row['ts']); // the clock of the phone may be wrong
        $row['place'] = '';
        $best = 0;
        foreach ($zones as $zone) {
            $way = messagesGeoWay($row['lat'], $row['lon'], $zone['lat'], $zone['lon']);
            if ($way <= $zone['range'] && ($row['place'] == '' || $way < $best)) {
                $row['place'] = $zone['title'];
                $best = $way;
            }
        }
        $res[] = $row;
    }
    usort($res, function ($a, $b) {
        return $b['ts'] - $a['ts'];
    });
    return array('users' => $res, 'zones' => $zones);
}

// The way of a user for the last day: [[time, lat, lon], ...]
function messagesGeoTrack($user_id)
{
    messagesGeoReady();
    $from = time() - 86400;
    $track = array();
    foreach (SQLSelect("SELECT LAT, LON, SINCE, ADDED FROM messages_geo WHERE USER_ID=" . (int)$user_id . " AND ADDED>=" . $from . " ORDER BY ID LIMIT 2000") as $row) {
        $track[] = array((int)$row['ADDED'], (float)$row['LAT'], (float)$row['LON']);
    }
    if (messagesGeoModule()) {
        $rows = SQLSelect("SELECT gpslog.LAT, gpslog.LON, UNIX_TIMESTAMP(gpslog.ADDED) AS TS FROM gpslog, gpsdevices WHERE gpslog.DEVICE_ID=gpsdevices.ID AND gpsdevices.USER_ID=" . (int)$user_id
            . " AND gpsdevices.DEVICEID NOT LIKE 'app\\_messages\\_%' AND gpslog.ADDED>='" . date('Y-m-d H:i:s', $from) . "' ORDER BY gpslog.ID LIMIT 5000");
        // two devices of one person are not one way: the one with more points
        if (count($rows) > count($track)) {
            $track = array();
            foreach ($rows as $row) {
                $track[] = array((int)$row['TS'], (float)$row['LAT'], (float)$row['LON']);
            }
        }
    }
    return $track;
}

// Pictures of Yandex Maps (Static API): the key is of the owner of the site, '' - off
function messagesGeoYandexKey($config)
{
    $key = isset($config['MESSAGES_GEO_YANDEX_KEY']) ? trim((string)$config['MESSAGES_GEO_YANDEX_KEY']) : '';
    return preg_match('/^[\w-]{10,100}$/', $key) ? $key : '';
}

// Requests a day: 100 are free
function messagesGeoYandexLimit($config)
{
    return isset($config['MESSAGES_GEO_YANDEX_LIMIT']) && (int)$config['MESSAGES_GEO_YANDEX_LIMIT'] > 0 ? (int)$config['MESSAGES_GEO_YANDEX_LIMIT'] : 100;
}

// Counts one more request, false - the limit of the day is over
function messagesGeoYandexCount($limit)
{
    $file = fopen(ROOT . 'cms/cached/app_messages_geo_yandex', 'c+');
    if (!$file) {
        return true;
    }
    flock($file, LOCK_EX);
    $was = explode(' ', (string)fgets($file));
    $count = $was[0] == date('Y-m-d') && isset($was[1]) ? (int)$was[1] : 0;
    if ($count < $limit) {
        ftruncate($file, 0);
        rewind($file);
        fwrite($file, date('Y-m-d') . ' ' . ($count + 1));
    }
    fclose($file);
    return $count < $limit;
}

// The same line of fewer points (Douglas-Peucker): what is closer to it than $gap degrees is left out
function messagesGeoThin($track, $gap)
{
    $last = count($track) - 1;
    $wide = cos($track[0][1] * M_PI / 180);
    $keep = array(0 => true, $last => true);
    $parts = array(array(0, $last));
    while ($parts) {
        list($a, $b) = array_pop($parts);
        $dx = ($track[$b][2] - $track[$a][2]) * $wide;
        $dy = $track[$b][1] - $track[$a][1];
        $length = $dx * $dx + $dy * $dy;
        $far = $gap;
        $at = 0;
        for ($i = $a + 1; $i < $b; $i++) {
            $x = ($track[$i][2] - $track[$a][2]) * $wide;
            $y = $track[$i][1] - $track[$a][1];
            $k = $length > 0 ? max(0, min(1, ($x * $dx + $y * $dy) / $length)) : 0;
            $way = sqrt(pow($x - $k * $dx, 2) + pow($y - $k * $dy, 2));
            if ($way > $far) {
                $far = $way;
                $at = $i;
            }
        }
        if ($at) {
            $keep[$at] = true;
            $parts[] = array($a, $at);
            $parts[] = array($at, $b);
        }
    }
    ksort($keep);
    return array_values(array_intersect_key($track, $keep));
}

// Parameters of the picture: a way (up to 5 lines and 100 points in all, a paler line is an older one) or one place
function messagesGeoYandexParams($track, $fade, $zoom = 17)
{
    $at = function ($p) {
        return sprintf('%.6F,%.6F', $p[2], $p[1]);
    };
    if (count($track) < 2) {
        return array('ll' => $at($track[0]), 'z' => $zoom, 'pt' => $at($track[0]) . ',pm2rdm');
    }
    $lat = array_column($track, 1);
    $lon = array_column($track, 2);
    $high = max(0.0015, (max($lat) - min($lat)) * 0.15);
    $wide = max(0.003, (max($lon) - min($lon)) * 0.15);
    $thin = $track;
    for ($gap = 0.00002; count($thin) > 96; $gap *= 1.5) {
        $thin = messagesGeoThin($track, $gap);
    }
    $lines = array();
    $was = -1;
    $from = $thin[0][0];
    $span = max(1, $thin[count($thin) - 1][0] - $from);
    foreach ($thin as $i => $p) {
        if (!$i) {
            continue;
        }
        $part = $fade ? min(3, (int)floor(($p[0] - $from) / $span * 4)) : 3;
        if ($part != $was) {
            $colors = array('55', '88', 'BB', 'FF');
            $lines[] = 'c:E53935' . $colors[$part] . ',w:5,' . $at($thin[$i - 1]);
        }
        $was = $part;
        $lines[count($lines) - 1] .= ',' . $at($p);
    }
    return array(
        'bbox' => sprintf('%.6F,%.6F~%.6F,%.6F', min($lon) - $wide, min($lat) - $high, max($lon) + $wide, max($lat) + $high),
        'pl' => implode('~', $lines),
        'pt' => $at($track[0]) . ',pm2am~' . $at($track[count($track) - 1]) . ',pm2bm',
    );
}

// The picture as Yandex gives it, with its logo. $error: key, limit, silent, map
function messagesGeoYandexPicture($config, $track, $fade, &$error)
{
    $error = '';
    if (!messagesGeoYandexCount(messagesGeoYandexLimit($config))) {
        $error = 'limit';
        return '';
    }
    $site = defined('SETTINGS_SITE_LANGUAGE') ? SETTINGS_SITE_LANGUAGE : '';
    $query = http_build_query(messagesGeoYandexParams($track, $fade, messagesGeoZoom($config) ? messagesGeoZoom($config) : 17) + array('size' => '650,450', 'lang' => $site == 'ru' ? 'ru_RU' : ($site == 'ua' ? 'uk_UA' : 'en_US'), 'apikey' => messagesGeoYandexKey($config)));
    $ch = curl_init((defined('MESSAGES_GEO_YANDEX_URL') ? MESSAGES_GEO_YANDEX_URL : 'https://static-maps.yandex.ru/v1') . '?' . $query);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20));
    $picture = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($code == 200 && strncmp($picture, "\x89PNG", 4) === 0) {
        return $picture;
    }
    $error = $code == 403 ? 'key' : ($code == 429 ? 'limit' : ($code ? 'map' : 'silent'));
    DebMes('Yandex Static API: ' . $code . ' ' . ($code ? trim(strip_tags(substr($picture, 0, 300))) : curl_error($ch)), 'app_messages');
    return '';
}

// Everything this module keeps about the user; the log of the GPS module written by the app too
function messagesGeoForget($user_id)
{
    messagesGeoReady();
    SQLExec("DELETE FROM messages_geo WHERE USER_ID=" . (int)$user_id);
    messagesValuesReady();
    SQLExec("UPDATE messages_values SET VALUE='' WHERE DEVICE='user:" . (int)$user_id . "' AND TOOL='geo'");
    if (messagesGeoModule()) {
        $device = SQLSelectOne("SELECT ID FROM gpsdevices WHERE DEVICEID='app_messages_" . (int)$user_id . "'");
        if (!empty($device['ID'])) {
            SQLExec("DELETE FROM gpslog WHERE DEVICE_ID=" . (int)$device['ID']);
            SQLExec("DELETE FROM gpsdevices WHERE ID=" . (int)$device['ID']);
        }
    }
}

function messagesGeoCleanup()
{
    if (SQLSelectOne("SHOW TABLES LIKE 'messages_geo'")) {
        SQLExec("DELETE FROM messages_geo WHERE ADDED<" . (time() - MESSAGES_GEO_DAYS * 86400));
        SQLExec("DELETE FROM messages_geo WHERE USER_ID NOT IN (SELECT ID FROM users)");
    }
}
