<?php
/*
 * "Reader" on the players of terminals (also Yandex speakers with the yastation player).
 * The book goes in portions: 15 seconds first, then up to 2 minutes, each is one MP3 file made while the previous one plays.
 * The page may be closed: the next step is a job of the scheduler, a portion is made by a background request to this module.
 * For the queue of the "Terminals" module a portion is music: messages interrupt it and it goes on after them.
 */

define('MESSAGES_READER_CAST_MAX', 120); // seconds in a portion

function messagesReaderCastReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_reader_casts (ID int(10) unsigned NOT NULL auto_increment, RUN varchar(32) NOT NULL DEFAULT '',"
            . " TERMINAL_ID int(10) NOT NULL DEFAULT '0', OWNER varchar(50) NOT NULL DEFAULT '', BOOK_ID int(10) NOT NULL DEFAULT '0',"
            . " CHECK_AT int(10) NOT NULL DEFAULT '0', DATA mediumtext, PRIMARY KEY (ID), KEY RUN (RUN), KEY TERMINAL_ID (TERMINAL_ID))");
        $ready = true;
    }
}

function messagesReaderCastRow($where)
{
    messagesReaderCastReady();
    $row = SQLSelectOne("SELECT * FROM messages_reader_casts WHERE $where ORDER BY ID DESC LIMIT 1");
    if (empty($row['ID'])) {
        return array();
    }
    $row['DATA'] = json_decode($row['DATA'], true);
    return is_array($row['DATA']) ? $row : array();
}

function messagesReaderCastByRun($run)
{
    return preg_match('/^[a-f0-9]{32}$/', (string)$run) ? messagesReaderCastRow("RUN='" . $run . "'") : array();
}

function messagesReaderCastOf($terminal_id)
{
    return messagesReaderCastRow('TERMINAL_ID=' . (int)$terminal_id);
}

function messagesReaderCastSave($cast)
{
    // not $cast itself: its DATA is a reference where this is called
    $row = array('ID' => $cast['ID'], 'CHECK_AT' => $cast['CHECK_AT'], 'DATA' => json_encode($cast['DATA']));
    SQLUpdate('messages_reader_casts', $row);
}

function messagesReaderCastLock($terminal_id, $wait = 10)
{
    $row = SQLSelectOne("SELECT GET_LOCK('messages_cast_" . (int)$terminal_id . "', " . (int)$wait . ") AS OK");
    return !empty($row['OK']);
}

function messagesReaderCastUnlock($terminal_id)
{
    SQLSelectOne("SELECT RELEASE_LOCK('messages_cast_" . (int)$terminal_id . "') AS OK");
}

function messagesReaderCastTerminal($cast)
{
    return SQLSelectOne("SELECT * FROM terminals WHERE ID=" . (int)$cast['TERMINAL_ID']);
}

function messagesReaderCastJob($cast)
{
    return 'app_messages_reader_' . $cast['TERMINAL_ID'];
}

function messagesReaderCastLater(&$cast, $seconds)
{
    $seconds = max(1, (int)ceil($seconds));
    $cast['CHECK_AT'] = time() + $seconds;
    setTimeOut(messagesReaderCastJob($cast), "include_once(DIR_MODULES . 'app_messages/app_messages.class.php'); messagesReaderCastStep('" . $cast['RUN'] . "');", $seconds);
}

// The address that a device in the home network can open
function messagesReaderDeviceUrl($file)
{
    $base = rtrim(BASE_URL, '/');
    $host = (string)parse_url($base, PHP_URL_HOST);
    if (in_array($host, array('', 'localhost', '127.0.0.1'), true) && ($ip = getLocalIp())) {
        $port = parse_url($base, PHP_URL_PORT);
        $base = 'http://' . $ip . ($port ? ':' . $port : '');
    }
    return $base . ROOTHTML . MESSAGES_READER_DIR . '/' . basename($file);
}

// Files that were made by messagesReaderSound() as one; '' - failed. $speed is changed to 1 when it cannot be applied
function messagesReaderJoinSound($files, &$speed)
{
    $dir = ROOT . MESSAGES_READER_DIR;
    $name = $dir . '/cast_' . md5(uniqid('', true) . mt_rand());
    $list = '';
    foreach ($files as $file) {
        $list .= "file '" . str_replace("'", "'\\''", $file) . "'\n";
    }
    if (function_exists('exec') && @file_put_contents($name . '.txt', $list) !== false) {
        $output = array();
        $code = 1;
        @exec(messagesReaderFfmpeg() . ' -y -v error -f concat -safe 0 -i ' . escapeshellarg($name . '.txt') . ($speed != 1 ? ' -af atempo=' . sprintf('%.2F', $speed) : '')
            . ' -ac 1 -ar 44100 -b:a 64k ' . escapeshellarg($name . '.mp3') . ' 2>&1', $output, $code);
        @unlink($name . '.txt');
        if ($code === 0 && @filesize($name . '.mp3') > 100) {
            return $name . '.mp3';
        }
        @unlink($name . '.mp3');
    }
    // without ffmpeg: WAV files of one voice have the same format
    $speed = 1;
    $head = '';
    $data = '';
    foreach ($files as $file) {
        $wav = strtolower(substr($file, -4)) == '.wav' ? (string)@file_get_contents($file) : '';
        $at = strpos($wav, 'data', 12);
        if ($at === false || $at > 4096) {
            return count($files) == 1 ? $file : '';
        }
        $head = $head == '' ? substr($wav, 12, $at - 12) : $head;
        $data .= substr($wav, $at + 8);
    }
    $wav = 'RIFF' . pack('V', strlen($head) + strlen($data) + 12) . 'WAVE' . $head . 'data' . pack('V', strlen($data)) . $data;
    return @file_put_contents($name . '.wav', $wav) ? $name . '.wav' : '';
}

// Length in seconds of a file made here: MP3 has a constant bitrate of 64 kbit/s
function messagesReaderSeconds($file)
{
    if (strtolower(substr($file, -4)) == '.mp3') {
        return filesize($file) / 8000;
    }
    $rate = unpack('V', (string)@file_get_contents($file, false, null, 28, 4));
    return !empty($rate[1]) ? (filesize($file) - 44) / $rate[1] : 0;
}

// The next portion of a book, not longer than the chapter: file, length, chapter, parts (fragment, second), next (place or null - the end of the book).
// array('next' => null) - there is nothing more to read, array('error')
function messagesReaderPortion($owner, $book_id, $voice, $speed, $chapter, $fragment, $seconds)
{
    $counts = array();
    foreach (SQLSelect("SELECT FRAGMENTS FROM messages_book_chapters WHERE BOOK_ID=" . (int)$book_id . " ORDER BY NUM") as $row) {
        $counts[] = (int)$row['FRAGMENTS'];
    }
    $files = array();
    $parts = array();
    $length = 0;
    $error = '';
    while (isset($counts[$chapter]) && $length < $seconds) {
        if ($fragment >= $counts[$chapter]) {
            if ($files) {
                break;
            }
            $chapter++;
            $fragment = 0;
            continue;
        }
        $sound = messagesReaderSoundFile($owner, $book_id, $chapter, $fragment, $voice);
        if (!empty($sound['error'])) {
            $error = $sound['error'];
            break; // what is ready is played, the error comes with the next portion
        }
        if (empty($sound['skip'])) {
            $files[] = $sound['file'];
            $parts[] = array($fragment, round($length, 2));
            $length += messagesReaderSeconds($sound['file']);
        }
        $fragment++;
    }
    if (!$files) {
        return $error != '' ? array('error' => $error) : array('next' => null);
    }
    $speed = max(0.5, min(2, (float)$speed));
    $file = messagesReaderJoinSound($files, $speed);
    if ($file == '') {
        return array('error' => 'sound');
    }
    foreach ($parts as $i => $part) {
        $parts[$i][1] = round($part[1] / $speed, 2);
    }
    $next = $fragment < $counts[$chapter] ? array($chapter, $fragment) : (isset($counts[$chapter + 1]) ? array($chapter + 1, 0) : null);
    return array('file' => basename($file), 'length' => round(messagesReaderSeconds($file), 2), 'chapter' => $chapter, 'parts' => $parts, 'next' => $next);
}

// Read a book on a terminal from a place. $sleep: minutes, 'end' - to the end of the chapter, 0. Returns '' or an error:
// terminal, offline, not_found, sound, voice, disk
function messagesReaderCastStart($owner, $book_id, $terminal, $chapter, $fragment, $voice, $speed = 1, $sleep = 0)
{
    $rec = messagesTerminal($terminal);
    if (empty($rec['ID']) || !(int)$rec['CANPLAY']) {
        return 'terminal';
    }
    $book = messagesReaderBook($owner, $book_id);
    if (!$book) {
        return 'not_found';
    }
    if (!messagesPlayerReachable($rec)) {
        return 'offline';
    }
    @set_time_limit(180);
    $portion = messagesReaderPortion($owner, $book_id, $voice, $speed, max(0, (int)$chapter), max(0, (int)$fragment), 15);
    if (empty($portion['file'])) {
        return !empty($portion['error']) ? $portion['error'] : 'not_found';
    }
    messagesReaderCastReady();
    // the same book is read in one place; another book on this terminal gives way
    foreach (SQLSelect("SELECT RUN, TERMINAL_ID FROM messages_reader_casts WHERE TERMINAL_ID=" . (int)$rec['ID'] . " OR (OWNER='" . DBSafe($owner) . "' AND BOOK_ID=" . (int)$book_id . ")") as $row) {
        messagesReaderCastStop($row['RUN'], $row['TERMINAL_ID'] != $rec['ID']);
    }
    if (!messagesReaderCastLock($rec['ID'])) {
        return 'offline';
    }
    $data = array('voice' => $voice, 'speed' => (float)$speed, 'state' => 'playing', 'now' => null, 'next' => $portion, 'from' => $portion['next'], 'making' => 0, 'size' => 15,
        'pos' => 0, 'at' => 0, 'odd' => 0, 'features' => messagesPlayerFeatures($rec), 'sleep' => $sleep === 'end' ? 'end' : ((int)$sleep ? time() + 60 * min(600, (int)$sleep) : 0));
    $cast = array('RUN' => md5(uniqid('', true) . mt_rand() . $rec['ID']), 'TERMINAL_ID' => $rec['ID'], 'OWNER' => $owner, 'BOOK_ID' => (int)$book_id, 'CHECK_AT' => time(), 'DATA' => json_encode($data));
    $cast['ID'] = SQLInsert('messages_reader_casts', $cast);
    $cast['DATA'] = $data;
    DebMes('reader on ' . $rec['TITLE'] . ': book ' . (int)$book_id . ', chapter ' . ($portion['chapter'] + 1), 'app_messages');
    $error = messagesReaderCastNext($cast, $rec);
    messagesReaderCastUnlock($rec['ID']);
    return $error;
}

// Play the portion that is ready or wait for it. Inside of the lock
function messagesReaderCastNext(&$cast, $rec)
{
    $d = &$cast['DATA'];
    if (!empty($d['next']) && $d['sleep'] === 'end' && !empty($d['now']) && $d['next']['chapter'] != $d['now']['chapter']) {
        messagesReaderCastEnd($cast, $rec, false, array($d['next']['chapter'], 0));
        return '';
    }
    if (empty($d['next'])) {
        if (empty($d['from'])) {
            // the end of the book
            $row = SQLSelectOne("SELECT NUM, FRAGMENTS FROM messages_book_chapters WHERE BOOK_ID=" . (int)$cast['BOOK_ID'] . " ORDER BY NUM DESC LIMIT 1");
            messagesReaderCastEnd($cast, $rec, false, isset($row['NUM']) ? array($row['NUM'], $row['FRAGMENTS']) : null);
            return '';
        }
        if (!empty($d['error'])) {
            DebMes('reader on ' . $rec['TITLE'] . ' stopped: ' . $d['error'], 'app_messages');
            messagesReaderCastEnd($cast, $rec, false, $d['from']);
            return $d['error'];
        }
        $d['state'] = 'waiting';
        messagesReaderCastMake($cast);
        messagesReaderCastLater($cast, 3);
        messagesReaderCastSave($cast);
        return '';
    }
    $url = messagesReaderDeviceUrl($d['next']['file']);
    $res = messagesPlayerCall($rec, 'play', $url);
    if (empty($res['success'])) {
        DebMes('reader on ' . $rec['TITLE'] . ', play: ' . messagesLogSafe((string)$res['message']), 'app_messages');
        messagesReaderCastEnd($cast, $rec, false, array($d['next']['chapter'], $d['next']['parts'][0][0]));
        return 'offline';
    }
    $d['now'] = $d['next'];
    $d['next'] = null;
    $d['state'] = 'playing';
    $d['pos'] = 0;
    $d['odd'] = 0;
    $d['at'] = $d['began'] = microtime(true);
    messagesReaderCastPlace($cast);
    messagesReaderCastMake($cast);
    messagesReaderCastLater($cast, min(15, max(1, $d['now']['length'])));
    messagesReaderCastSave($cast);
    return '';
}

// Ask for the next portion in the background; the answer is not waited for
function messagesReaderCastMake(&$cast)
{
    $d = &$cast['DATA'];
    // a request that has been lost is repeated
    if (empty($d['from']) || !empty($d['next']) || time() - $d['making'] < 10) {
        return;
    }
    $free = SQLSelectOne("SELECT IS_FREE_LOCK('messages_make_" . $cast['TERMINAL_ID'] . "') AS OK");
    if (empty($free['OK'])) {
        return;
    }
    $d['making'] = time();
    $d['size'] = min(MESSAGES_READER_CAST_MAX, $d['now']['length'] * $d['speed'] * 2 + 10);
    messagesReaderCastSave($cast);
    getURLBackground(rtrim(BASE_URL, '/') . ROOTHTML . 'popup/app_messages.html?reader_make=' . $cast['RUN']);
}

// The background request
function messagesReaderCastMade($run)
{
    ignore_user_abort(true);
    @set_time_limit(600);
    $cast = messagesReaderCastByRun($run);
    if (!$cast || empty($cast['DATA']['from']) || !empty($cast['DATA']['next'])) {
        return;
    }
    // the same portion is not made twice
    $lock = SQLSelectOne("SELECT GET_LOCK('messages_make_" . $cast['TERMINAL_ID'] . "', 0) AS OK");
    if (empty($lock['OK'])) {
        return;
    }
    $d = $cast['DATA'];
    $portion = messagesReaderPortion($cast['OWNER'], $cast['BOOK_ID'], $d['voice'], $d['speed'], $d['from'][0], $d['from'][1], $d['size']);
    SQLSelectOne("SELECT RELEASE_LOCK('messages_make_" . $cast['TERMINAL_ID'] . "') AS OK");
    if (!messagesReaderCastLock($cast['TERMINAL_ID'], 30)) {
        return;
    }
    $now = messagesReaderCastByRun($run);
    if ($now && empty($now['DATA']['next']) && $now['DATA']['from'] == $d['from']) {
        $now['DATA']['making'] = 0;
        if (!empty($portion['error'])) {
            $now['DATA']['error'] = $portion['error'];
        } else {
            $now['DATA']['next'] = !empty($portion['file']) ? $portion : null;
            $now['DATA']['from'] = $portion['next'];
        }
        messagesReaderCastSave($now);
        if ($now['DATA']['state'] == 'waiting') {
            messagesReaderCastNext($now, messagesReaderCastTerminal($now));
        }
    }
    messagesReaderCastUnlock($cast['TERMINAL_ID']);
}

// Messages are being played on the terminal, the queue will bring the music back after them: since when, 0 - no messages
function messagesReaderCastBusy($terminal_id)
{
    if (!messagesHasApi()) {
        return 0;
    }
    $tid = (int)$terminal_id;
    $row = SQLSelectOne("SELECT SAVED AS T FROM terminals_state WHERE TERMINAL_ID=$tid LIMIT 1");
    if (!isset($row['T'])) {
        $row = SQLSelectOne("SELECT STARTED AS T FROM terminals_queue WHERE TERMINAL_ID=$tid AND LANE!='image' AND (PAUSED=1 OR (STARTED>0 AND FINISH>" . time() . ")) ORDER BY STARTED LIMIT 1");
    }
    return isset($row['T']) ? max(1, is_numeric($row['T']) ? (int)$row['T'] : (int)strtotime($row['T'])) : 0;
}

// The job of the scheduler: where the player is, whether it is time for the next portion
function messagesReaderCastStep($run)
{
    $cast = messagesReaderCastByRun($run);
    if (!$cast || !messagesReaderCastLock($cast['TERMINAL_ID'], 2)) {
        return;
    }
    $cast = messagesReaderCastByRun($run);
    $rec = $cast ? messagesReaderCastTerminal($cast) : array();
    if ($cast && empty($rec['ID'])) {
        messagesReaderCastEnd($cast, array(), false);
    } elseif ($cast) {
        messagesReaderCastCheck($cast, $rec);
    }
    messagesReaderCastUnlock($rec ? $rec['ID'] : $cast['TERMINAL_ID']);
}

function messagesReaderCastCheck(&$cast, $rec)
{
    $d = &$cast['DATA'];
    $t = microtime(true);
    if ($d['state'] == 'waiting') {
        messagesReaderCastNext($cast, $rec);
        return;
    }
    if ($busy = messagesReaderCastBusy($rec['ID'])) {
        $d['pos'] += $d['state'] == 'playing' ? max(0, min($t, $busy) - $d['at']) : 0;
        $d['at'] = $t;
        messagesReaderCastLater($cast, 3);
        messagesReaderCastSave($cast);
        return;
    }
    $length = $d['now']['length'];
    // the place by the clock
    $clock = $d['pos'] + ($d['state'] == 'playing' ? $t - $d['at'] : 0);
    $ended = $d['state'] == 'playing' && $clock >= $length + 1;
    $wait = 0;
    if (!$ended && in_array('status', $d['features'])) {
        $status = messagesPlayerReachable($rec) ? messagesPlayerCall($rec, 'status') : array('success' => false);
        $s = !empty($status['success']) && is_array($status['data']) ? $status['data'] : array();
        $state = isset($s['state']) ? strtolower((string)$s['state']) : '';
        $time = isset($s['time']) ? (int)$s['time'] : 0;
        $near = $d['state'] == 'playing' && $clock >= $length - 3;
        $other = isset($s['length']) && $s['length'] > 0 && abs($s['length'] - $length) > 3 && in_array('pl_get', $d['features'])
            ? messagesPlayerTrack($rec, isset($s['track_id']) ? $s['track_id'] : -1) : array('');
        if ($other[0] != '' && strpos($other[0], $d['now']['file']) === false) {
            // a voice message of the previous "Terminals" is waited for, other music takes the place of the book
            $wait = 3;
            if (strpos($other[0], '/cached/') === false && ++$d['odd'] > 1) {
                messagesReaderCastEnd($cast, $rec, false);
                return;
            }
            $clock = $d['pos'];
        } elseif (in_array($state, array('stopped', 'idle', 'no_media_present'), true)) {
            if ($near) {
                $ended = true;
            } elseif (++$d['odd'] > 2) {
                // stopped by somebody
                messagesReaderCastEnd($cast, $rec, false);
                return;
            } else {
                $wait = 2;
            }
        } elseif (in_array($state, array('paused', 'paused_playback'), true)) {
            // some players are "paused" at the end of a file
            if ($near || ($time && $time >= $length - 2)) {
                $ended = true;
            } else {
                $clock = $time ? $time : $clock;
                $d['state'] = 'paused';
                $wait = 15;
            }
        } elseif ($state != '') {
            $d['odd'] = 0;
            $d['state'] = 'playing';
            // whole seconds: the clock is more exact while they agree
            if (isset($s['time']) && ($time || $clock < 5) && abs($clock - $time) > 2) {
                $clock = $time;
            }
        }
    } elseif (!$ended && $d['state'] == 'paused') {
        $wait = 15;
    }
    $d['pos'] = min($clock, $length);
    $d['at'] = $t;
    if (is_int($d['sleep']) && $d['sleep'] && time() >= $d['sleep']) {
        messagesReaderCastEnd($cast, $rec, true);
        return;
    }
    if ($ended) {
        messagesReaderCastNext($cast, $rec);
        return;
    }
    messagesReaderCastPlace($cast);
    messagesReaderCastMake($cast);
    messagesReaderCastLater($cast, $wait ? $wait : min(15, max(1, $length - $d['pos'])));
    messagesReaderCastSave($cast);
}

// The fragment that is being read now: array(chapter, fragment)
function messagesReaderCastNow($cast)
{
    $d = $cast['DATA'];
    $now = $d['now'];
    if (empty($now)) {
        return $d['from'];
    }
    if ($d['state'] == 'waiting') {
        return $d['from'] ? $d['from'] : array($now['chapter'], $now['parts'][count($now['parts']) - 1][0]);
    }
    $busy = messagesReaderCastBusy($cast['TERMINAL_ID']);
    $pos = $d['pos'] + ($d['state'] == 'playing' ? max(0, min(20, ($busy ? $busy : microtime(true)) - $d['at'])) : 0);
    $fragment = $now['parts'][0][0];
    foreach ($now['parts'] as $part) {
        if ($part[1] <= $pos) {
            $fragment = $part[0];
        }
    }
    return array($now['chapter'], $fragment);
}

function messagesReaderCastPlace($cast, $place = null)
{
    $place = $place ? $place : messagesReaderCastNow($cast);
    if ($place) {
        messagesReaderPlace($cast['OWNER'], $cast['BOOK_ID'], $place[0], $place[1], $cast['DATA']['voice'], $cast['DATA']['speed']);
    }
}

// Inside of the lock. $stop - stop the player too
function messagesReaderCastEnd($cast, $rec, $stop, $place = null)
{
    messagesReaderCastPlace($cast, $place);
    SQLExec("DELETE FROM messages_reader_casts WHERE ID=" . (int)$cast['ID']);
    clearTimeOut(messagesReaderCastJob($cast));
    if ($stop && !empty($rec['ID'])) {
        messagesPlayerCall($rec, 'stop');
    }
}

function messagesReaderCastStop($run, $stop = true)
{
    $cast = messagesReaderCastByRun($run);
    if (!$cast || !messagesReaderCastLock($cast['TERMINAL_ID'])) {
        return;
    }
    if ($now = messagesReaderCastByRun($run)) {
        messagesReaderCastEnd($now, messagesReaderCastTerminal($now), $stop);
    }
    messagesReaderCastUnlock($cast['TERMINAL_ID']);
}

// pause (again - go on), stop, next, previous (a fragment), sleep (minutes, 'end' or 0). Returns '' or an error
function messagesReaderCastCommand($run, $command, $value = '')
{
    $cast = messagesReaderCastByRun($run);
    $rec = $cast ? messagesReaderCastTerminal($cast) : array();
    if (empty($rec['ID'])) {
        return 'not_found';
    }
    if ($command == 'stop') {
        messagesReaderCastStop($run);
        return '';
    }
    if ($command == 'next' || $command == 'previous') {
        list($chapter, $fragment) = messagesReaderCastNow($cast);
        $count = SQLSelectOne("SELECT FRAGMENTS FROM messages_book_chapters WHERE BOOK_ID=" . (int)$cast['BOOK_ID'] . " AND NUM=" . (int)$chapter);
        $fragment += $command == 'next' ? 1 : -1;
        if ($fragment >= $count['FRAGMENTS']) {
            $chapter++;
            $fragment = 0;
        }
        return messagesReaderCastAgain($cast, $chapter, max(0, $fragment));
    }
    if ($command == 'sleep') {
        if (messagesReaderCastLock($cast['TERMINAL_ID'])) {
            if ($cast = messagesReaderCastByRun($run)) {
                $cast['DATA']['sleep'] = $value === 'end' ? 'end' : ((int)$value ? time() + 60 * min(600, (int)$value) : 0);
                messagesReaderCastSave($cast);
            }
            messagesReaderCastUnlock($rec['ID']);
        }
        return '';
    }
    if ($command != 'pause' || !in_array('pause', $cast['DATA']['features'])) {
        return 'unsupported';
    }
    if (!messagesReaderCastLock($cast['TERMINAL_ID'])) {
        return 'offline';
    }
    $error = '';
    if ($cast = messagesReaderCastByRun($run)) {
        $d = &$cast['DATA'];
        $res = messagesPlayerCall($rec, 'pause');
        if (empty($res['success'])) {
            $error = 'offline';
        } elseif ($d['state'] != 'waiting') {
            $t = microtime(true);
            $d['pos'] = min($d['now']['length'], $d['pos'] + ($d['state'] == 'playing' ? $t - $d['at'] : 0));
            $d['at'] = $t;
            $d['state'] = $d['state'] == 'playing' ? 'paused' : 'playing';
            messagesReaderCastPlace($cast);
            messagesReaderCastLater($cast, 3);
            messagesReaderCastSave($cast);
        }
    }
    messagesReaderCastUnlock($rec['ID']);
    return $error;
}

// The same reading from another place
function messagesReaderCastAgain($cast, $chapter, $fragment)
{
    $rec = messagesReaderCastTerminal($cast);
    $sleep = $cast['DATA']['sleep'];
    return messagesReaderCastStart($cast['OWNER'], $cast['BOOK_ID'], $rec['NAME'], $chapter, $fragment, $cast['DATA']['voice'], $cast['DATA']['speed'],
        is_int($sleep) && $sleep ? max(1, ceil(($sleep - time()) / 60)) : $sleep);
}

// For the page: what is read on terminals for this owner, a book => the state
function messagesReaderCasts($owner)
{
    messagesReaderCastReady();
    $casts = array();
    foreach (SQLSelect("SELECT c.RUN, t.NAME, t.TITLE FROM messages_reader_casts c JOIN terminals t ON t.ID=c.TERMINAL_ID WHERE c.OWNER='" . DBSafe($owner) . "'") as $row) {
        if ($cast = messagesReaderCastByRun($row['RUN'])) {
            $place = messagesReaderCastNow($cast);
            $sleep = $cast['DATA']['sleep'];
            $casts[(int)$cast['BOOK_ID']] = array('terminal' => $row['NAME'], 'title' => $row['TITLE'], 'state' => $cast['DATA']['state'], 'chapter' => (int)$place[0], 'fragment' => (int)$place[1],
                'left' => $sleep === 'end' ? 'end' : ($sleep ? max(1, (int)ceil(($sleep - time()) / 60)) : 0));
        }
    }
    return $casts;
}

// MINUTELY: jobs that were lost (a restart of the scheduler), readings paused long ago
function messagesReaderCastWatch()
{
    messagesReaderCastReady();
    foreach (SQLSelect("SELECT RUN FROM messages_reader_casts WHERE CHECK_AT<" . (time() - 30)) as $row) {
        messagesReaderCastStep($row['RUN']);
    }
    foreach (SQLSelect("SELECT RUN FROM messages_reader_casts") as $row) {
        $cast = messagesReaderCastByRun($row['RUN']);
        if ($cast && $cast['DATA']['state'] == 'paused' && !empty($cast['DATA']['began']) && time() - $cast['DATA']['began'] > 21600) {
            messagesReaderCastStop($row['RUN'], false);
        }
    }
}
