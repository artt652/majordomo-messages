<?php
/*
 * Music on the "Messages" page - from the yamusic module (Yandex Music, artt652/majordomo_yamusic).
 * The module is used as it is: its tables (accounts, playlists, tracks), yamusic::getDirectLink() for the browser and
 * its own addresses pl.php / m3u.php for the players of the terminals. No module or no account - no "Music" chat.
 * An item of a message (messages_history.MUSIC, JSON): type (track|playlist), owner, playlist, song, title, artists, cover,
 * duration (seconds) or count. There is no link to the sound in it: Yandex gives one for a short time, it is asked for at playback.
 */

function messagesMusicEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = false;
        if (messagesMusicReady() && is_file(DIR_MODULES . 'yamusic/yamusic.class.php')) {
            $enabled = true;
            foreach (array('yamusic_users', 'yamusic_playlist', 'yamusic_music') as $table) {
                $enabled = $enabled && SQLSelectOne("SHOW TABLES LIKE '$table'");
            }
            $enabled = $enabled && SQLSelectOne("SELECT ID FROM yamusic_users WHERE TOKEN!='' LIMIT 1");
        }
    }
    return $enabled;
}

// The column appears after dbInstall()
function messagesMusicReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW COLUMNS FROM messages_history LIKE 'MUSIC'");
    }
    return $ready;
}

// Who has the "Music" chat: '' - everyone, users - users of MajorDoMo, admins, off
function messagesMusicAccess($config)
{
    $access = isset($config['MESSAGES_MUSIC_ACCESS']) ? (string)$config['MESSAGES_MUSIC_ACCESS'] : '';
    return in_array($access, array('users', 'admins', 'off'), true) ? $access : '';
}

// Crossfade of the player of the page, seconds: 0 - off
function messagesMusicFades()
{
    return array(0, 3, 5, 8, 12);
}

function messagesMusicFade($config)
{
    $fade = isset($config['MESSAGES_MUSIC_FADE']) && $config['MESSAGES_MUSIC_FADE'] !== '' ? (int)$config['MESSAGES_MUSIC_FADE'] : 5;
    return in_array($fade, messagesMusicFades(), true) ? $fade : 5;
}

function messagesMusicAllowed($config, $user_id, $is_admin)
{
    $access = messagesMusicAccess($config);
    return messagesMusicEnabled() && $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin);
}

// IDs of yamusic: digits, -1<uid>, chart<uid>, pl<uid>_<kind>, alb<id>, UUID
function messagesMusicId($id)
{
    return (is_string($id) || is_int($id)) && preg_match('/^[A-Za-z0-9:_\-]{1,100}$/', (string)$id) ? (string)$id : '';
}

// Playlists that have tracks loaded, of the accounts that are signed in
function messagesMusicPlaylists()
{
    $list = array();
    $seen = array();
    foreach (SQLSelect("SELECT p.OWNER, p.PLAYLISTID, p.TITLE, p.COVER, u.FULLNAME, m.TOTAL FROM yamusic_playlist p"
        . " JOIN yamusic_users u ON u.UID=p.OWNER AND u.TOKEN!=''"
        . " JOIN (SELECT OWNER, PLAYLISTID, COUNT(*) AS TOTAL FROM yamusic_music GROUP BY OWNER, PLAYLISTID) m ON m.OWNER=p.OWNER AND m.PLAYLISTID=p.PLAYLISTID"
        . " ORDER BY u.SELECTED DESC, p.ID DESC") as $row) {
        $key = $row['OWNER'] . '|' . $row['PLAYLISTID'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = 1;
        $list[] = array('type' => 'playlist', 'owner' => (string)$row['OWNER'], 'playlist' => (string)$row['PLAYLISTID'], 'title' => (string)$row['TITLE'],
            'cover' => messagesMusicCover($row['COVER']), 'count' => (int)$row['TOTAL'], 'account' => (string)$row['FULLNAME']);
    }
    return $list;
}

function messagesMusicCover($cover)
{
    $cover = (string)$cover;
    if (preg_match('#^/[^/]#', $cover)) {
        return rtrim(ROOTHTML, '/') . $cover;
    }
    return preg_match('#^https://#i', $cover) ? $cover : '';
}

function messagesMusicItemOf($row)
{
    return array('type' => 'track', 'owner' => (string)$row['OWNER'], 'playlist' => (string)$row['PLAYLISTID'], 'song' => (string)$row['SONGID'],
        'title' => (string)$row['NAMESONG'], 'artists' => (string)$row['ARTISTS'], 'cover' => messagesMusicCover($row['COVER']),
        'duration' => (int)round((int)$row['DURATION'] / 1000));
}

// Tracks of a playlist in the order of the yamusic player, or tracks of all playlists found by $search
function messagesMusicTracks($owner, $playlist, $search = '', $offset = 0, $limit = 100)
{
    $where = "m.OWNER IN (SELECT UID FROM yamusic_users WHERE TOKEN!='')";
    if ($playlist != '') {
        $where .= " AND m.OWNER='" . DBSafe($owner) . "' AND m.PLAYLISTID='" . DBSafe($playlist) . "'";
    }
    foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
        $where .= " AND LOCATE('" . DBSafe1($word) . "', CONCAT(m.ARTISTS, ' ', m.NAMESONG))>0";
    }
    $group = ($playlist != '') ? '' : ' GROUP BY m.SONGID';
    $total = SQLSelectOne("SELECT COUNT(" . ($playlist != '' ? '*' : 'DISTINCT m.SONGID') . ") AS TOTAL FROM yamusic_music m WHERE $where");
    $tracks = array();
    foreach (SQLSelect("SELECT m.* FROM yamusic_music m JOIN (SELECT MAX(m.ID) AS ID FROM yamusic_music m WHERE $where" . ($group != '' ? $group : ' GROUP BY m.ID')
        . " ORDER BY 1 DESC LIMIT " . (int)$offset . ", " . (int)$limit . ") f ON f.ID=m.ID ORDER BY m.ID DESC") as $row) {
        $tracks[] = messagesMusicItemOf($row);
    }
    return array('total' => (int)$total['TOTAL'], 'tracks' => $tracks);
}

// What to send or play: track or playlist from the tables of yamusic. $what - array(owner, playlist, song) or an ID of a track
function messagesMusicFind($what)
{
    if (!messagesMusicEnabled()) {
        return array();
    }
    $what = is_array($what) ? $what : array('song' => $what);
    foreach (array('owner', 'playlist', 'song') as $field) {
        $what[$field] = messagesMusicId(isset($what[$field]) ? $what[$field] : '');
    }
    if ($what['song'] != '') {
        // the exact place first: the playlist could have been reloaded without this track
        $row = SQLSelectOne("SELECT m.* FROM yamusic_music m JOIN yamusic_users u ON u.UID=m.OWNER AND u.TOKEN!='' WHERE m.SONGID='" . DBSafe($what['song']) . "'"
            . " ORDER BY (m.OWNER='" . DBSafe($what['owner']) . "') DESC, (m.PLAYLISTID='" . DBSafe($what['playlist']) . "') DESC, m.ID DESC LIMIT 1");
        return !empty($row['ID']) ? messagesMusicItemOf($row) : array();
    }
    foreach ($what['playlist'] != '' ? messagesMusicPlaylists() : array() as $item) {
        if ($item['playlist'] === $what['playlist'] && ($what['owner'] == '' || $item['owner'] === $what['owner'])) {
            unset($item['account']);
            return $item;
        }
    }
    return array();
}

// messages_history.MUSIC -> item, array() - not music
function messagesMusicDecode($json)
{
    $item = ((string)$json != '') ? json_decode((string)$json, true) : null;
    return (is_array($item) && !empty($item['type']) && isset($item['title'])) ? $item : array();
}

// "Artist - Title" for devices and Telegram
function messagesMusicTitle($item)
{
    if ($item['type'] == 'playlist') {
        return messagesLang('MESSAGES_MUSIC_PLAYLIST') . ': ' . $item['title'];
    }
    return ($item['artists'] != '' ? $item['artists'] . ' — ' : '') . $item['title'];
}

// Page of the track on Yandex Music; tracks uploaded by the user have none
function messagesMusicPage($item)
{
    return ($item['type'] == 'track' && preg_match('/^\d+/', $item['song'], $m) && strpos($item['song'], '-') === false) ? 'https://music.yandex.ru/track/' . $m[0] : '';
}

function messagesMusicModule()
{
    static $module = null;
    if ($module === null) {
        include_once(DIR_MODULES . 'yamusic/yamusic.class.php');
        $module = class_exists('yamusic') ? new yamusic() : false;
    }
    return $module;
}

// Direct link to the sound, works for a short time. The account of the track, or any other if it has been removed
function messagesMusicLink($item)
{
    $song = messagesMusicId(isset($item['song']) ? $item['song'] : '');
    if (!messagesMusicEnabled() || $song == '') {
        return '';
    }
    $user = SQLSelectOne("SELECT UID FROM yamusic_users WHERE TOKEN!='' ORDER BY (UID='" . DBSafe(messagesMusicId($item['owner'])) . "') DESC, SELECTED DESC LIMIT 1");
    $link = '';
    ob_start();
    try {
        $module = messagesMusicModule();
        $link = $module ? $module->getDirectLink($song, $user['UID']) : '';
    } catch (Exception $e) {
        DebMes('music: ' . $e->getMessage(), 'app_messages');
    } catch (Throwable $e) {
        DebMes('music: ' . $e->getMessage(), 'app_messages');
    }
    ob_end_clean();
    if (!is_string($link) || !preg_match('#^https?://[^/\s]+/#i', $link)) {
        DebMes('music: no link to track ' . $song, 'app_messages');
        return '';
    }
    return $link;
}

// Address of a track or a playlist for the player of a terminal: the files of yamusic get a new link at every start
function messagesMusicDeviceUrl($item)
{
    $found = messagesMusicFind($item);
    if (empty($found)) {
        return ($item['type'] == 'track') ? messagesMusicLink($item) : '';
    }
    $module = messagesMusicModule();
    $base = ($module && method_exists($module, 'internalBase')) ? $module->internalBase() : BASE_URL;
    $base = rtrim($base, '/') . '/modules/yamusic/';
    if ($found['type'] == 'track') {
        return $base . 'pl.php?playlistID=' . rawurlencode($found['playlist']) . '&owner=' . rawurlencode($found['owner']) . '&songID=' . rawurlencode($found['song']);
    }
    // the previous versions of yamusic have no m3u.php
    return is_file(DIR_MODULES . 'yamusic/m3u.php') ? $base . 'm3u.php?playlist=' . rawurlencode($found['playlist']) . '&owner=' . rawurlencode($found['owner']) : '';
}

// Terminals that have a player. The core sends the sound to another terminal if this one has none
function messagesMusicTerminals()
{
    $list = array();
    foreach (SQLSelect("SELECT NAME, TITLE FROM terminals WHERE CANPLAY=1 ORDER BY TITLE") as $row) {
        $list[] = array('name' => $row['NAME'], 'title' => $row['TITLE']);
    }
    return $list;
}

// Play on a terminal; $what - as in messagesMusicFind() or an item of a message. Returns '' or an error: terminal, not_found, offline
function messagesMusicPlay($terminal, $what)
{
    $rec = messagesTerminal($terminal);
    if (empty($rec['ID']) || !(int)$rec['CANPLAY']) {
        return 'terminal';
    }
    $item = (is_array($what) && !empty($what['type'])) ? $what : messagesMusicFind($what);
    // these players take a link to a playlist for a track: give them the tracks. MPD - all of them, the others have no list
    $type = messagesPlayerType($rec);
    if (!empty($item) && $item['type'] == 'playlist' && in_array($type, array('mpd', 'chromecast', 'dnla'), true)) {
        $list = messagesMusicTracks($item['owner'], $item['playlist'], '', 0, $type == 'mpd' ? 100 : 1);
        if (!count($list['tracks'])) {
            return 'not_found';
        }
        if ($type == 'mpd') {
            if (!messagesPlayerReachable($rec)) {
                return 'offline';
            }
            DebMes('music on ' . $rec['TITLE'] . ': ' . messagesLogSafe(messagesMusicTitle($item)), 'app_messages');
            foreach ($list['tracks'] as $i => $track) {
                $res = messagesPlayerCall($rec, $i ? 'pl_add' : 'play', messagesMusicDeviceUrl($track));
                if (!$i && !$res['success']) {
                    return 'offline';
                }
            }
            messagesPlayerRemember($rec['ID'], $item);
            return '';
        }
        $item = $list['tracks'][0];
    }
    $url = !empty($item) ? messagesMusicDeviceUrl($item) : '';
    if ($url == '') {
        return 'not_found';
    }
    DebMes('music on ' . $rec['TITLE'] . ': ' . messagesLogSafe(messagesMusicTitle($item)), 'app_messages');
    playMedia($url, $rec['NAME']);
    messagesPlayerRemember($rec['ID'], $item);
    return '';
}
