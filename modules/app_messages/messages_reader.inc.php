<?php
/*
 * "Reader" on the "Messages" page: books and texts read aloud by the TTS modules of this server.
 * How to ask a module for the sound of a phrase - in reader/<module>.inc.php; no such module - no chat.
 * The text is in the database, the sound is made while listening and is kept for a short time in cms/cached/reader.
 */

include_once(DIR_MODULES . 'app_messages/messages_reader_books.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_reader_cast.inc.php');

define('MESSAGES_READER_DIR', 'cms/cached/reader');
define('MESSAGES_READER_CACHE_MAX', 209715200); // 200 MB of sound
define('MESSAGES_READER_CACHE_DAYS', 3);
define('MESSAGES_READER_BOOKS_MAX', 200); // of one user or terminal

// Installed TTS modules that the reader can use: name => adapter
function messagesReaderEngines()
{
    static $engines = null;
    if ($engines === null) {
        $engines = array();
        foreach ((array)glob(DIR_MODULES . 'app_messages/reader/*.inc.php') as $file) {
            $name = basename($file, '.inc.php');
            if (preg_match('/^\w+$/', $name) && is_file(DIR_MODULES . $name . '/' . $name . '.class.php')) {
                $engine = include $file;
                if (is_array($engine) && isset($engine['voices'], $engine['render'])) {
                    $engines[$name] = $engine;
                }
            }
        }
    }
    return $engines;
}

function messagesReaderAccess($config)
{
    $access = isset($config['MESSAGES_READER_ACCESS']) ? (string)$config['MESSAGES_READER_ACCESS'] : '';
    return in_array($access, array('users', 'admins', 'off'), true) ? $access : '';
}

function messagesReaderAllowed($config, $user_id, $is_admin)
{
    $access = messagesReaderAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesReaderEngines();
}

function messagesReaderReady()
{
    static $ready = false;
    if (!$ready) {
        SQLExec("CREATE TABLE IF NOT EXISTS messages_books (ID int(10) unsigned NOT NULL auto_increment, OWNER varchar(50) NOT NULL DEFAULT '',"
            . " TITLE varchar(255) NOT NULL DEFAULT '', AUTHOR varchar(255) NOT NULL DEFAULT '', LANG varchar(5) NOT NULL DEFAULT '', CHARS int(10) NOT NULL DEFAULT '0',"
            . " SHARED int(3) NOT NULL DEFAULT '0', TEMP int(3) NOT NULL DEFAULT '0', ADDED int(10) NOT NULL DEFAULT '0', PRIMARY KEY (ID), KEY OWNER (OWNER))");
        SQLExec("CREATE TABLE IF NOT EXISTS messages_book_chapters (ID int(10) unsigned NOT NULL auto_increment, BOOK_ID int(10) NOT NULL DEFAULT '0',"
            . " NUM int(10) NOT NULL DEFAULT '0', TITLE varchar(255) NOT NULL DEFAULT '', CHARS int(10) NOT NULL DEFAULT '0', FRAGMENTS int(10) NOT NULL DEFAULT '0',"
            . " BODY mediumtext, PRIMARY KEY (ID), KEY BOOK_ID (BOOK_ID, NUM))");
        SQLExec("CREATE TABLE IF NOT EXISTS messages_book_places (ID int(10) unsigned NOT NULL auto_increment, OWNER varchar(50) NOT NULL DEFAULT '',"
            . " BOOK_ID int(10) NOT NULL DEFAULT '0', CHAPTER int(10) NOT NULL DEFAULT '0', FRAGMENT int(10) NOT NULL DEFAULT '0', PERCENT float NOT NULL DEFAULT '0',"
            . " VOICE varchar(150) NOT NULL DEFAULT '', SPEED float NOT NULL DEFAULT '1', UPDATED int(10) NOT NULL DEFAULT '0', PRIMARY KEY (ID), KEY OWNER (OWNER, BOOK_ID))");
        if (!SQLSelectOne("SHOW COLUMNS FROM messages_books LIKE 'TEMP'")) {
            SQLExec("ALTER TABLE messages_books ADD TEMP int(3) NOT NULL DEFAULT '0'");
        }
        $ready = true;
    }
}

function messagesReaderCount($owner)
{
    messagesReaderReady();
    $row = SQLSelectOne("SELECT COUNT(*) AS N FROM messages_books WHERE TEMP=0 AND (OWNER='" . DBSafe($owner) . "' OR SHARED=1)");
    return (int)$row['N'];
}

// Own books and the shared ones, the last read first
function messagesReaderList($owner)
{
    messagesReaderReady();
    $casts = messagesReaderCasts($owner);
    $places = array();
    foreach (SQLSelect("SELECT BOOK_ID, PERCENT, UPDATED FROM messages_book_places WHERE OWNER='" . DBSafe($owner) . "'") as $row) {
        $places[(int)$row['BOOK_ID']] = $row;
    }
    $books = array();
    foreach (SQLSelect("SELECT * FROM messages_books WHERE TEMP=0 AND (OWNER='" . DBSafe($owner) . "' OR SHARED=1)") as $row) {
        $id = (int)$row['ID'];
        $books[] = array('id' => $id, 'title' => $row['TITLE'], 'author' => $row['AUTHOR'], 'own' => $row['OWNER'] == $owner ? 1 : 0, 'shared' => (int)$row['SHARED'],
            'on' => isset($casts[$id]) ? $casts[$id]['title'] : '',
            'percent' => isset($places[$id]) ? round($places[$id]['PERCENT'], 1) : -1, 'time' => max((int)$row['ADDED'], isset($places[$id]) ? (int)$places[$id]['UPDATED'] : 0));
    }
    usort($books, function ($a, $b) {
        return $b['time'] - $a['time'] ?: $b['id'] - $a['id'];
    });
    return $books;
}

function messagesReaderBook($owner, $id)
{
    messagesReaderReady();
    $row = SQLSelectOne("SELECT * FROM messages_books WHERE ID=" . (int)$id . " AND (OWNER='" . DBSafe($owner) . "' OR SHARED=1)");
    return empty($row['ID']) ? array() : $row;
}

// The book for the page: chapters without the text, the place, the voice
function messagesReaderOpen($owner, $id)
{
    $book = messagesReaderBook($owner, $id);
    if (!$book) {
        return array('error' => 'not_found');
    }
    $chapters = array();
    foreach (SQLSelect("SELECT TITLE, CHARS, FRAGMENTS FROM messages_book_chapters WHERE BOOK_ID=" . (int)$id . " ORDER BY NUM") as $row) {
        $chapters[] = array('title' => $row['TITLE'], 'chars' => (int)$row['CHARS'], 'count' => (int)$row['FRAGMENTS']);
    }
    $place = SQLSelectOne("SELECT * FROM messages_book_places WHERE OWNER='" . DBSafe($owner) . "' AND BOOK_ID=" . (int)$id);
    $voices = messagesReaderVoices();
    $ids = array_column($voices, 'id');
    $speed = 1;
    $voice = !empty($place['ID']) && in_array($place['VOICE'], $ids, true) ? $place['VOICE'] : '';
    // a new book: the last voice for this language, then the voice of the module, then any for the language
    $last = SQLSelectOne("SELECT p.VOICE, p.SPEED FROM messages_book_places p, messages_books b WHERE b.ID=p.BOOK_ID AND p.OWNER='" . DBSafe($owner)
        . "' AND b.LANG='" . DBSafe($book['LANG']) . "' AND p.VOICE!='' ORDER BY p.UPDATED DESC LIMIT 1");
    if ($voice == '' && !empty($last['VOICE']) && in_array($last['VOICE'], $ids, true)) {
        $voice = $last['VOICE'];
    }
    foreach (array('default', 'lang', '') as $by) {
        foreach ($voice == '' ? $voices : array() as $v) {
            if ($voice == '' && ($by == '' || ($v['lang'] == $book['LANG'] && ($by == 'lang' || $v['default'])))) {
                $voice = $v['id'];
            }
        }
    }
    if (!empty($place['ID']) || !empty($last['SPEED'])) {
        $speed = (float)(!empty($place['ID']) ? $place['SPEED'] : $last['SPEED']);
    }
    $casts = messagesReaderCasts($owner);
    return array('id' => (int)$id, 'temp' => (int)$book['TEMP'], 'cast' => isset($casts[(int)$id]) ? $casts[(int)$id] : null, 'title' => $book['TITLE'], 'author' => $book['AUTHOR'], 'lang' => $book['LANG'], 'chapters' => $chapters, 'voices' => $voices, 'voice' => $voice,
        'speed' => $speed, 'chapter' => !empty($place['ID']) ? (int)$place['CHAPTER'] : 0, 'fragment' => !empty($place['ID']) ? (int)$place['FRAGMENT'] : 0);
}

function messagesReaderText($owner, $id, $chapter)
{
    if (!messagesReaderBook($owner, $id)) {
        return array('error' => 'not_found');
    }
    $row = SQLSelectOne("SELECT BODY FROM messages_book_chapters WHERE BOOK_ID=" . (int)$id . " AND NUM=" . (int)$chapter);
    $body = isset($row['BODY']) ? json_decode($row['BODY'], true) : null;
    return is_array($body) ? array('body' => $body) : array('error' => 'not_found');
}

// $temp - a text to be read now: it is kept until the next one
function messagesReaderAdd($owner, $data, $name, $title = '', $temp = false)
{
    messagesReaderReady();
    messagesReaderCastReady();
    $count = SQLSelectOne("SELECT COUNT(*) AS N FROM messages_books WHERE TEMP=0 AND OWNER='" . DBSafe($owner) . "'");
    if ($owner == '' || (!$temp && $count['N'] >= MESSAGES_READER_BOOKS_MAX)) {
        return array('error' => 'many');
    }
    if ($temp) {
        $data = preg_replace('#\bhttps?://\S+#iu', ' ', mb_convert_encoding($data, 'UTF-8', 'UTF-8'));
    }
    @set_time_limit(300);
    $book = messagesReaderParse($data, $name);
    if (!empty($book['error'])) {
        return $book;
    }
    $title = mb_substr(messagesReaderLine($title), 0, 200, 'UTF-8');
    if ($title == '') {
        $title = $book['title'];
    }
    if ($title == '') { // a pasted text: its first words
        $title = mb_substr($book['chapters'][0]['body'][0][1][0], 0, 60, 'UTF-8');
    }
    if ($temp) {
        // the one that is being read on a terminal stays
        foreach (SQLSelect("SELECT ID FROM messages_books WHERE TEMP=1 AND OWNER='" . DBSafe($owner) . "' AND ID NOT IN (SELECT BOOK_ID FROM messages_reader_casts)") as $row) {
            messagesReaderDelete($owner, $row['ID']);
        }
    }
    $rec = array('OWNER' => $owner, 'TITLE' => $title, 'AUTHOR' => $book['author'], 'LANG' => $book['lang'], 'CHARS' => $book['chars'], 'SHARED' => 0, 'TEMP' => $temp ? 1 : 0, 'ADDED' => time());
    $rec['ID'] = SQLInsert('messages_books', $rec);
    if (!$rec['ID']) {
        return array('error' => 'disk');
    }
    foreach ($book['chapters'] as $num => $chapter) {
        $row = array('BOOK_ID' => $rec['ID'], 'NUM' => $num, 'TITLE' => $chapter['title'], 'CHARS' => $chapter['chars'], 'FRAGMENTS' => $chapter['count'],
            'BODY' => json_encode($chapter['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (!SQLInsert('messages_book_chapters', $row)) {
            messagesReaderDelete($owner, $rec['ID']);
            return array('error' => 'disk');
        }
    }
    return array('id' => (int)$rec['ID']);
}

function messagesReaderDelete($owner, $id)
{
    $id = (int)$id;
    $book = messagesReaderBook($owner, $id);
    if (!$book || $book['OWNER'] != $owner) {
        return false;
    }
    messagesReaderCastReady();
    foreach (SQLSelect("SELECT RUN FROM messages_reader_casts WHERE BOOK_ID=$id") as $row) {
        messagesReaderCastStop($row['RUN']);
    }
    foreach (array('messages_books' => 'ID', 'messages_book_chapters' => 'BOOK_ID', 'messages_book_places' => 'BOOK_ID') as $table => $field) {
        SQLExec("DELETE FROM $table WHERE $field=$id");
    }
    return true;
}

function messagesReaderShare($owner, $id, $on)
{
    $book = messagesReaderBook($owner, $id);
    if (!$book || $book['OWNER'] != $owner) {
        return false;
    }
    SQLExec("UPDATE messages_books SET SHARED=" . ($on ? 1 : 0) . " WHERE ID=" . (int)$id);
    return true;
}

// The place in the book and how it is read: one for all devices of the user
function messagesReaderPlace($owner, $id, $chapter, $fragment, $voice, $speed)
{
    $book = $owner != '' ? messagesReaderBook($owner, $id) : array();
    $now = $book ? SQLSelectOne("SELECT CHARS, FRAGMENTS FROM messages_book_chapters WHERE BOOK_ID=" . (int)$id . " AND NUM=" . (int)$chapter) : array();
    if (!isset($now['CHARS'])) {
        return false;
    }
    $fragment = max(0, min((int)$fragment, (int)$now['FRAGMENTS']));
    $before = SQLSelectOne("SELECT SUM(CHARS) AS N FROM messages_book_chapters WHERE BOOK_ID=" . (int)$id . " AND NUM<" . (int)$chapter);
    $rec = SQLSelectOne("SELECT * FROM messages_book_places WHERE OWNER='" . DBSafe($owner) . "' AND BOOK_ID=" . (int)$id);
    $rec = is_array($rec) ? $rec : array();
    $rec['OWNER'] = $owner;
    $rec['BOOK_ID'] = (int)$id;
    $rec['CHAPTER'] = (int)$chapter;
    $rec['FRAGMENT'] = $fragment;
    $rec['PERCENT'] = round(100 * ($before['N'] + $now['CHARS'] * $fragment / max(1, $now['FRAGMENTS'])) / max(1, $book['CHARS']), 2);
    $rec['VOICE'] = preg_match('/^\w+:[\w.\-]{1,120}$/', (string)$voice) ? (string)$voice : '';
    $rec['SPEED'] = max(0.5, min(3, (float)$speed));
    $rec['UPDATED'] = time();
    if (!empty($rec['ID'])) {
        SQLUpdate('messages_book_places', $rec);
    } else {
        SQLInsert('messages_book_places', $rec);
    }
    return true;
}

function messagesReaderModule($name)
{
    static $modules = array();
    $engines = messagesReaderEngines();
    if (!isset($engines[$name])) {
        return null;
    }
    if (!isset($modules[$name])) {
        include_once(DIR_MODULES . $name . '/' . $name . '.class.php');
        $modules[$name] = new $name();
        $modules[$name]->getConfig();
    }
    return $modules[$name];
}

// All voices: id is module:voice
function messagesReaderVoices()
{
    $voices = array();
    foreach (messagesReaderEngines() as $name => $engine) {
        $module = messagesReaderModule($name);
        foreach ($engine['voices']($module) as $voice) {
            if (preg_match('/^[\w.\-]{1,120}$/', $voice['id'])) {
                $voices[] = array('id' => $name . ':' . $voice['id'], 'title' => $voice['title'], 'lang' => $voice['lang'], 'default' => !empty($voice['default']) ? 1 : 0, 'engine' => $engine['title']);
            }
        }
    }
    return $voices;
}

// The sound of a fragment for the page: array('url'), array('skip') when there is nothing to say, or array('error')
function messagesReaderSound($owner, $id, $chapter, $fragment, $voice)
{
    $sound = messagesReaderSoundFile($owner, $id, $chapter, $fragment, $voice);
    return !empty($sound['file']) ? array('url' => ROOTHTML . MESSAGES_READER_DIR . '/' . basename($sound['file']), 'type' => $sound['type']) : $sound;
}

function messagesReaderFfmpeg()
{
    return defined('PATH_TO_FFMPEG') ? PATH_TO_FFMPEG : (IsWindowsOS() ? SERVER_ROOT . '/apps/ffmpeg/ffmpeg.exe' : 'ffmpeg');
}

function messagesReaderSoundFile($owner, $id, $chapter, $fragment, $voice)
{
    $text = messagesReaderText($owner, $id, $chapter);
    if (!empty($text['error'])) {
        return $text;
    }
    $phrase = null;
    $lead = 0.1;
    $n = 0;
    foreach ($text['body'] as $i => $paragraph) {
        if ($fragment < $n + count($paragraph[1])) {
            $phrase = $fragment >= $n ? $paragraph[1][$fragment - $n] : null;
            // a pause before a paragraph, a longer one after a heading
            if ($fragment == $n && $i) {
                $lead = $paragraph[0] == 'h' || $text['body'][$i - 1][0] == 'h' ? 0.8 : 0.4;
            }
            break;
        }
        $n += count($paragraph[1]);
    }
    if ($phrase === null) {
        return array('error' => 'not_found');
    }
    if (!preg_match('/[\p{L}\p{N}]/u', $phrase)) {
        return array('skip' => 1);
    }
    list($name, $voice_id) = array_pad(explode(':', (string)$voice, 2), 2, '');
    $engines = messagesReaderEngines();
    if (!in_array((string)$voice, array_column(messagesReaderVoices(), 'id'), true)) {
        return array('error' => 'voice');
    }
    $module = messagesReaderModule($name);
    $stamp = serialize($module->config);
    foreach (isset($engines[$name]['tables']) ? $engines[$name]['tables'] : array() as $table) {
        $sum = SQLSelectOne("SHOW TABLES LIKE '" . DBSafe($table) . "'") ? SQLSelectOne("CHECKSUM TABLE `$table`") : array();
        $stamp .= '|' . (isset($sum['Checksum']) ? $sum['Checksum'] : '');
    }
    $key = md5($voice . '|' . $lead . '|' . $phrase . '|' . $stamp);
    $dir = ROOT . MESSAGES_READER_DIR;
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        return array('error' => 'disk');
    }
    $ready = function () use ($dir, $key) {
        foreach (array('mp3', 'wav') as $ext) {
            if (is_file("$dir/$key.$ext")) {
                @touch("$dir/$key.$ext");
                return array('file' => "$dir/$key.$ext", 'type' => $ext == 'mp3' ? 'audio/mpeg' : 'audio/wav');
            }
        }
        return array();
    };
    if ($found = $ready()) {
        return $found;
    }
    // one at a time: on a small computer two are slower than one after another
    $lock = @fopen($dir . '/.lock', 'c');
    if (!$lock) {
        return array('error' => 'disk');
    }
    @set_time_limit(180);
    flock($lock, LOCK_EX);
    if (!($found = $ready())) {
        messagesReaderClean($dir);
        try {
            $file = $engines[$name]['render']($module, $phrase, $voice_id, $lead, $dir);
        } catch (Throwable $e) {
            $file = '';
            DebMes('Reader: ' . $name . ': ' . $e->getMessage(), 'app_messages');
        }
        if ($file != '' && is_file($file) && filesize($file) > 44) {
            // 5 times smaller for the phone; without ffmpeg - as it is
            $mp3 = "$dir/$key.part.mp3";
            $output = array();
            $code = 1;
            if (function_exists('exec') && strtolower(substr($file, -4)) == '.wav') {
                @exec(messagesReaderFfmpeg() . ' -y -v error -i ' . escapeshellarg($file) . ' -ac 1 -b:a 64k ' . escapeshellarg($mp3) . ' 2>&1', $output, $code);
            }
            if ($code === 0 && @filesize($mp3) > 100) {
                @rename($mp3, "$dir/$key.mp3");
                @unlink($file);
            } else {
                @unlink($mp3);
                @rename($file, "$dir/$key." . (strtolower(substr($file, -4)) == '.mp3' ? 'mp3' : 'wav'));
            }
        }
        $found = $ready();
        if (!$found) {
            DebMes('Reader: no sound from ' . $voice . ' - see the log of the module', 'app_messages');
        }
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $found ? $found : array('error' => 'sound');
}

// Old sound, then the oldest when there is too much of it
function messagesReaderClean($dir)
{
    if (mt_rand(1, 20) != 1) {
        return;
    }
    $files = array();
    $size = 0;
    foreach ((array)glob($dir . '/*.{mp3,wav}', GLOB_BRACE) as $file) {
        $time = (int)@filemtime($file);
        if ($time < time() - MESSAGES_READER_CACHE_DAYS * 86400) {
            @unlink($file);
            continue;
        }
        $files[$file] = $time;
        $size += (int)@filesize($file);
    }
    asort($files);
    foreach ($files as $file => $time) {
        if ($size < MESSAGES_READER_CACHE_MAX) {
            break;
        }
        $size -= (int)@filesize($file);
        @unlink($file);
    }
}

// The biggest file the server takes, bytes
function messagesReaderUploadMax()
{
    $max = MESSAGES_READER_FILE_MAX;
    foreach (array('upload_max_filesize', 'post_max_size') as $name) {
        $value = trim((string)ini_get($name));
        $bytes = (float)$value * pow(1024, (int)strpos(' kmg', strtolower(substr($value, -1))));
        if ($bytes > 0) {
            $max = min($max, $bytes);
        }
    }
    return (int)$max;
}
