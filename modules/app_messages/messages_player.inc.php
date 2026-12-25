<?php
/*
 * Remote control of the players of terminals (the "Music" chat): state, pause, next and previous track, volume.
 * Commands go through app_player::usual(), so the queue of the "Terminals" module postpones them while the terminal speaks.
 * A player that was given one track has nothing to go on to: the last item started here is kept in messages_players,
 * and the next track of its playlist is started instead. For scripts: messagesPlayerCommand('Kitchen', 'pause').
 */

// The table appears after dbInstall()
function messagesPlayerReady()
{
    static $ready = false;
    if (!$ready) {
        $ready = (bool)SQLSelectOne("SHOW TABLES LIKE 'messages_players'");
    }
    return $ready;
}

function messagesPlayerItem($terminal_id)
{
    $row = messagesPlayerReady() ? SQLSelectOne("SELECT ITEM FROM messages_players WHERE TERMINAL_ID=" . (int)$terminal_id) : array();
    return !empty($row['ITEM']) ? messagesMusicDecode($row['ITEM']) : array();
}

function messagesPlayerRemember($terminal_id, $item)
{
    if (!messagesPlayerReady()) {
        return;
    }
    $row = SQLSelectOne("SELECT * FROM messages_players WHERE TERMINAL_ID=" . (int)$terminal_id);
    $row['TERMINAL_ID'] = (int)$terminal_id;
    $row['ITEM'] = json_encode($item);
    if (!empty($row['ID'])) {
        SQLUpdate('messages_players', $row);
    } else {
        SQLInsert('messages_players', $row);
    }
}

function messagesPlayerType($rec)
{
    $type = preg_replace('/\W/', '', (string)$rec['PLAYER_TYPE']);
    return ($type != '') ? $type : 'vlc'; // as in app_player
}

// Some players wait for a switched off device without a limit
function messagesPlayerReachable($rec)
{
    $ports = array('vlc' => 80, 'vlcweb' => 8080, 'kodi' => 8080, 'mpd' => 6600, 'lms' => 9000, 'chromecast' => 8009, 'foobar' => 8888, 'ghn' => 8091, 'majordroid' => 7999);
    $type = messagesPlayerType($rec);
    $host = trim((string)$rec['HOST']) != '' ? trim((string)$rec['HOST']) : 'localhost';
    $port = !empty($rec['PLAYER_PORT']) ? (int)$rec['PLAYER_PORT'] : (isset($ports[$type]) ? $ports[$type] : 0);
    if (!empty($rec['PLAYER_CONTROL_ADDRESS']) && $type == 'dnla') {
        $host = parse_url($rec['PLAYER_CONTROL_ADDRESS'], PHP_URL_HOST);
        $port = (int)parse_url($rec['PLAYER_CONTROL_ADDRESS'], PHP_URL_PORT);
        $port = $port ? $port : 80;
    }
    if (!$host || !$port) {
        return true;
    }
    $fp = @fsockopen($host, $port, $errno, $error, 2);
    if (!$fp) {
        return false;
    }
    fclose($fp);
    return true;
}

// One command of app_player: array(success, message, data)
function messagesPlayerCall($rec, $command, $param = '')
{
    global $session;
    include_once(DIR_MODULES . 'app_player/app_player.class.php');
    // app_player writes the terminal to the session of the site: that must not change what the user has chosen there
    $saved = is_object($session) ? (isset($session->data) ? $session->data : null) : false;
    if ($saved === false) {
        $session = new stdClass();
        $session->data = array();
    }
    $player = new app_player();
    $player->play_terminal = $rec['NAME'];
    $player->command = $command;
    // app_player takes "0" for a missing parameter
    $player->param = ((string)$param === '0') ? '00' : $param;
    $player->ajax = true;
    $player->intCall = true;
    $out = array();
    $error = '';
    ob_start();
    try {
        $player->usual($out);
    } catch (Exception $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    ob_end_clean();
    if ($saved === false) {
        $session = null;
    } else {
        $session->data = $saved;
    }
    if ($error != '' || !isset($player->json) || !is_array($player->json)) {
        return array('success' => false, 'message' => $error, 'data' => null);
    }
    return $player->json;
}

// What this type of player can do: names of the methods of its addon
function messagesPlayerFeatures($rec)
{
    $res = messagesPlayerCall($rec, 'features');
    return ($res['success'] && is_array($res['data'])) ? $res['data'] : array();
}

// File and name of the track that is playing, array('', '') - the player does not tell
function messagesPlayerTrack($rec, $track_id)
{
    $list = messagesPlayerCall($rec, 'pl_get');
    $list = ($list['success'] && is_array($list['data'])) ? $list['data'] : array();
    if (messagesPlayerType($rec) == 'mpd') {
        // the addon gives the position in the list here, not the ID
        $list = isset($list[(int)$track_id]) ? array($list[(int)$track_id]) : array();
    }
    foreach ($list as $row) {
        if (isset($row['id'], $row['file']) && ((int)$row['id'] === (int)$track_id || count($list) == 1)) {
            return array(rawurldecode((string)$row['file']), isset($row['name']) ? (string)$row['name'] : '');
        }
    }
    return array('', '');
}

// Track of yamusic by the address that messagesMusicDeviceUrl() gives to players, or by its page on Yandex Music (Yandex speakers)
function messagesPlayerSong($file)
{
    if (preg_match('#^https://music\.yandex\.[a-z]+/track/(\d+)$#', $file, $m)) {
        return messagesMusicFind($m[1]);
    }
    if (strpos($file, '/yamusic/pl.php') === false || !messagesMusicEnabled()) {
        return array();
    }
    parse_str((string)parse_url($file, PHP_URL_QUERY), $query);
    return messagesMusicFind(array('owner' => isset($query['owner']) ? $query['owner'] : '', 'playlist' => isset($query['playlistID']) ? $query['playlistID'] : '',
        'song' => isset($query['songID']) ? $query['songID'] : '-'));
}

// State for the page. $known - the track the page has already got the title of: the list of the player is not requested again
function messagesPlayerStatus($rec, $known = '')
{
    if (!messagesPlayerReachable($rec)) {
        return array('ok' => 0, 'error' => 'offline');
    }
    $features = messagesPlayerFeatures($rec);
    $item = messagesPlayerItem($rec['ID']);
    $out = array('ok' => 1, 'state' => '', 'volume' => null, 'time' => 0, 'length' => 0, 'track' => '',
        'can' => array('pause' => in_array('pause', $features) ? 1 : 0, 'volume' => in_array('set_volume', $features) ? 1 : 0,
            'step' => (in_array('next', $features) || (!empty($item) && $item['type'] == 'track')) ? 1 : 0));
    $local = in_array(strtolower(trim((string)$rec['HOST'])), array('', 'localhost', '127.0.0.1'), true);
    $status = in_array('status', $features) ? messagesPlayerCall($rec, 'status') : array('success' => false);
    if (!$status['success'] || !is_array($status['data'])) {
        // the player does not tell its state
        if (!in_array('status', $features)) {
            $out['volume'] = $local ? (int)getGlobal('ThisComputer.volumeMediaLevel') : null;
            $out['title'] = !empty($item) ? messagesMusicTitle($item) : '';
            return $out;
        }
        return array('ok' => 0, 'error' => 'offline');
    }
    $data = $status['data'];
    $state = isset($data['state']) ? strtolower((string)$data['state']) : '';
    $states = array('playing' => 'playing', 'buffering' => 'playing', 'transitioning' => 'playing', 'paused' => 'paused', 'paused_playback' => 'paused',
        'stopped' => 'stopped', 'idle' => 'stopped', 'no_media_present' => 'stopped');
    $out['state'] = isset($states[$state]) ? $states[$state] : '';
    $out['volume'] = isset($data['volume']) ? max(0, min(100, (int)$data['volume'])) : null;
    $out['time'] = isset($data['time']) ? max(0, (int)$data['time']) : 0;
    $out['length'] = isset($data['length']) ? max(0, (int)$data['length']) : 0;
    $out['track'] = $out['state'] == 'stopped' ? 'stopped' : (isset($data['track_id']) ? (int)$data['track_id'] : 0) . '/' . $out['length'];
    if ($out['track'] !== (string)$known) {
        $out['title'] = $name = $file = '';
        if ($out['state'] != 'stopped') {
            list($file, $name) = in_array('pl_get', $features) ? messagesPlayerTrack($rec, isset($data['track_id']) ? $data['track_id'] : -1) : array('', '');
            $song = messagesPlayerSong($file);
            // some players give the address instead of the name
            $name = preg_match('#^[a-z]+://#i', $name) ? basename((string)parse_url($name, PHP_URL_PATH)) : $name;
            $out['title'] = !empty($song) ? messagesMusicTitle($song) : ($name != 'pl.php' && $name != 'm3u.php' ? $name : '');
        }
        if (strpos((string)$name, 'cast_') === 0 || (isset($file) && strpos($file, '/' . MESSAGES_READER_DIR . '/') !== false)) {
            $cast = messagesReaderCastOf($rec['ID']);
            $book = $cast ? SQLSelectOne("SELECT TITLE FROM messages_books WHERE ID=" . (int)$cast['BOOK_ID']) : array();
            $out['title'] = isset($book['TITLE']) ? $book['TITLE'] : messagesLang('MESSAGES_READER');
        }
        if ($out['title'] == '' && !empty($item) && ($out['state'] == 'stopped' || empty($file) || strpos($file, '/yamusic/') !== false)) {
            $out['title'] = messagesMusicTitle($item);
        }
    }
    return $out;
}

// Next ($step 1) or previous (-1) track of the playlist of $item, array() - there is none
function messagesPlayerNeighbour($item, $step)
{
    $now = messagesMusicEnabled() ? SQLSelectOne("SELECT MAX(ID) AS ID FROM yamusic_music WHERE OWNER='" . DBSafe($item['owner']) . "' AND PLAYLISTID='" . DBSafe($item['playlist'])
        . "' AND SONGID='" . DBSafe($item['song']) . "'") : array();
    if (empty($now['ID'])) {
        return array();
    }
    // the first track of a playlist has the biggest ID
    $row = SQLSelectOne("SELECT * FROM yamusic_music WHERE OWNER='" . DBSafe($item['owner']) . "' AND PLAYLISTID='" . DBSafe($item['playlist']) . "' AND ID"
        . ($step > 0 ? '<' : '>') . (int)$now['ID'] . " ORDER BY ID " . ($step > 0 ? 'DESC' : 'ASC') . " LIMIT 1");
    return !empty($row['ID']) ? messagesMusicItemOf($row) : array();
}

// pause (again - go on), next, previous, stop, volume (0-100). Returns '' - done, 'queued' - will be done after the messages
// of the terminal, or an error: terminal, offline, last (no more tracks), unsupported
function messagesPlayerCommand($terminal, $command, $value = '')
{
    $rec = messagesTerminal($terminal);
    if (empty($rec['ID']) || !(int)$rec['CANPLAY']) {
        return 'terminal';
    }
    if (!in_array($command, array('pause', 'next', 'previous', 'stop', 'volume'), true)) {
        return 'unsupported';
    }
    if (!messagesPlayerReachable($rec)) {
        return 'offline';
    }
    // a book is being read there
    if ($command != 'volume' && ($cast = messagesReaderCastOf($rec['ID']))) {
        return messagesReaderCastCommand($cast['RUN'], $command);
    }
    $item = messagesPlayerItem($rec['ID']);
    if ($command == 'pause' && !empty($item)) {
        // after a stop there is nothing to go on with: start the last item again
        $status = in_array('status', messagesPlayerFeatures($rec)) ? messagesPlayerCall($rec, 'status') : array('success' => false);
        if ($status['success'] && isset($status['data']['state']) && in_array(strtolower((string)$status['data']['state']), array('stopped', 'idle', 'no_media_present'), true)) {
            return messagesMusicPlay($rec['NAME'], $item) == '' ? '' : 'last';
        }
    }
    if (($command == 'next' || $command == 'previous') && !empty($item) && $item['type'] == 'track') {
        // one track was started from here; something else may have been started on the player since then
        $status = messagesPlayerCall($rec, 'status');
        list($file) = ($status['success'] && isset($status['data']['track_id'])) ? messagesPlayerTrack($rec, $status['data']['track_id']) : array('');
        $song = messagesPlayerSong($file);
        if ($file == '' || (!empty($song) && $song['song'] === $item['song'])) {
            $to = messagesPlayerNeighbour($item, $command == 'next' ? 1 : -1);
            return !empty($to) ? messagesMusicPlay($rec['NAME'], $to) : 'last';
        }
    }
    if ($command == 'volume') {
        $res = messagesPlayerCall($rec, 'set_volume', (string)max(0, min(100, (int)$value)));
    } else {
        $res = messagesPlayerCall($rec, $command);
    }
    if (!$res['success']) {
        DebMes('player of ' . $rec['TITLE'] . ', ' . $command . ': ' . messagesLogSafe((string)$res['message']), 'app_messages');
        return 'unsupported';
    }
    return ($res['message'] === 'queued') ? 'queued' : '';
}
