<?php
/*
 * Speech to text on this server: TinyASR (github.com/dkaraush/tinyasr). The program (github.com/artt652/tinyasr-engine)
 * and the model are downloaded by a button in the settings. Nothing is sent outside.
 */

define('MESSAGES_SPEECH_PROGRAM', 'v1.0.0'); // a release of tinyasr-engine, sizes and sums are in messagesSpeechPack()
define('MESSAGES_SPEECH_MODEL', 'en-ru-uk.tzf');
define('MESSAGES_SPEECH_MODEL_SIZE', 38257705);
define('MESSAGES_SPEECH_PACK_SIZE', 33400935);
define('MESSAGES_SPEECH_PACK_SHA', '5215d4e6c90b9c119f1267862d83833ba5b6ea9c28c5df4ebefe4265e26f2f53');
define('MESSAGES_SPEECH_SECONDS', 600);

function messagesSpeechDir()
{
    return ROOT . 'cms/tinyasr/';
}

// The program for this processor: name, size and sha256 of the packed file, array() - there is none
function messagesSpeechPack()
{
    $x64 = array('tinyasr-x64.gz', 2579173, '1f8edb83955cd08b47c90322b9559a4f4e5fd71dde6981736254195c1dc1c333');
    $arm64 = array('tinyasr-arm64.gz', 2452428, 'c80e9b339c56439b4c57a964bc7b5fb1923b3706bfc4255221e3cb77b1e9025a');
    $arches = array('x86_64' => $x64, 'amd64' => $x64, 'aarch64' => $arm64, 'arm64' => $arm64);
    $arch = strtolower(php_uname('m'));
    return php_uname('s') == 'Linux' && isset($arches[$arch]) && function_exists('proc_open') ? $arches[$arch] : array();
}

// A name of its own for each version
function messagesSpeechBin()
{
    $pack = messagesSpeechPack();
    if (!count($pack)) {
        return '';
    }
    $bin = messagesSpeechDir() . 'tinyasr-' . $pack[1];
    if (!is_file($bin)) {
        // an earlier version goes on working
        foreach ((array)glob(messagesSpeechDir() . 'tinyasr-*[0-9]') as $old) {
            return $old;
        }
    }
    return $bin;
}

function messagesSpeechReady()
{
    return messagesSpeechBin() != '' && is_file(messagesSpeechBin()) && @filesize(messagesSpeechDir() . MESSAGES_SPEECH_MODEL) == MESSAGES_SPEECH_MODEL_SIZE;
}

function messagesSpeechOn($config)
{
    return messagesSpeechAccess($config) != 'off' && messagesSpeechReady();
}

function messagesSpeechAccess($config)
{
    return isset($config['MESSAGES_SPEECH_ACCESS']) && $config['MESSAGES_SPEECH_ACCESS'] == 'off' ? 'off' : '';
}

// 1 - a recognized command goes to the chat at once, 0 - into the field
function messagesSpeechSend($config)
{
    return isset($config['MESSAGES_SPEECH_SEND']) && $config['MESSAGES_SPEECH_SEND'] === '0' ? 0 : 1;
}

function messagesSpeechLang($config)
{
    $lang = isset($config['MESSAGES_SPEECH_LANG']) ? (string)$config['MESSAGES_SPEECH_LANG'] : '';
    return in_array($lang, array('ru', 'uk', 'en'), true) ? $lang : '';
}

// the same, or the language of the site
function messagesSpeechLangUse($config)
{
    $lang = messagesSpeechLang($config);
    if ($lang == '') {
        $site = defined('SETTINGS_SITE_LANGUAGE') ? SETTINGS_SITE_LANGUAGE : '';
        $lang = $site == 'ru' ? 'ru' : ($site == 'ua' || $site == 'uk' ? 'uk' : 'en');
    }
    return $lang;
}

// Unpack a .gz by portions, the whole file appears at once
function messagesSpeechUnpack($from, $to)
{
    $in = @gzopen($from, 'rb');
    $temp = $to . '.' . getmypid() . '.tmp';
    $out = $in ? @fopen($temp, 'wb') : false;
    $ok = (bool)$out;
    while ($ok && !gzeof($in)) {
        $part = gzread($in, 262144);
        $ok = $part !== false && fwrite($out, $part) === strlen($part);
    }
    if ($in) {
        gzclose($in);
    }
    if ($out) {
        fclose($out);
    }
    $ok = $ok && rename($temp, $to);
    if (!$ok) {
        @unlink($temp);
    }
    return $ok;
}

// The downloaded program is unpacked and tried; an error code or ''
function messagesSpeechProgram($pack)
{
    $current = messagesSpeechPack();
    $bin = messagesSpeechDir() . 'tinyasr-' . $current[1];
    foreach ((array)glob(messagesSpeechDir() . 'tinyasr-*') as $old) {
        if (substr($old, -3) != '.gz') {
            @unlink($old);
        }
    }
    // the name appears only after the check
    $new = messagesSpeechDir() . 'new-program';
    if (!messagesSpeechUnpack($pack, $new)) {
        return 'dir';
    }
    @chmod($new, 0755);
    list($code, $text, $error) = messagesSpeechRun(array($new, '--version'), 10);
    if ($code !== 0) {
        DebMes('Speech: the program does not run: ' . $code . ' ' . $error, 'app_messages');
        @unlink($new);
        return 'run';
    }
    return rename($new, $bin) ? '' : 'dir';
}

// Run a program not longer than $seconds: array(code, stdout, stderr), the code is -1 when it was stopped
function messagesSpeechRun($command, $seconds)
{
    $err = tempnam(sys_get_temp_dir(), 'asr');
    $process = @proc_open('exec ' . implode(' ', array_map('escapeshellarg', $command)),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', $err, 'w')), $pipes);
    if (!is_resource($process)) {
        @unlink($err);
        return array(-2, '', 'proc_open');
    }
    stream_set_blocking($pipes[1], false);
    $text = '';
    $till = microtime(true) + $seconds;
    $code = -1;
    while (true) {
        $state = proc_get_status($process);
        $text .= (string)stream_get_contents($pipes[1]);
        if (!$state['running']) {
            $code = $state['signaled'] ? 128 + $state['termsig'] : $state['exitcode'];
            break;
        }
        if (microtime(true) > $till) {
            proc_terminate($process, 9);
            break;
        }
        usleep(20000);
    }
    fclose($pipes[1]);
    proc_close($process);
    $error = trim((string)@file_get_contents($err, false, null, 0, 500));
    @unlink($err);
    return array($code, trim($text), $error);
}

// Text of a WAV (16 kHz, mono, 16 bit): array(text, error)
function messagesSpeechText($wav, $config)
{
    if (!messagesSpeechReady()) {
        return array('', 'run');
    }
    $lang = messagesSpeechLangUse($config);
    // one at a time: each takes about 100 MB of memory
    $lock = SQLSelectOne("SELECT GET_LOCK('messages_speech', 30) AS OK");
    if (empty($lock['OK'])) {
        return array('', 'busy');
    }
    @set_time_limit(200);
    list($code, $text, $error) = messagesSpeechRun(array(messagesSpeechBin(), messagesSpeechDir() . MESSAGES_SPEECH_MODEL, $lang, $wav), 120);
    SQLSelectOne("SELECT RELEASE_LOCK('messages_speech') AS OK");
    if ($code !== 0) {
        DebMes('Speech: ' . $code . ' ' . $error, 'app_messages');
        return array('', $code == -1 ? 'long' : ($code == 3 ? 'sound' : 'run'));
    }
    return array($text, '');
}

// Text of a stored voice message. 'decode' - there is no ffmpeg here, the page sends a WAV itself
function messagesSpeechFile($file, $config)
{
    $temp = tempnam(sys_get_temp_dir(), 'asr');
    $wav = $temp . '.wav';
    list($code) = messagesSpeechRun(array(messagesReaderFfmpeg(), '-nostdin', '-y', '-v', 'error', '-t', MESSAGES_SPEECH_SECONDS, '-i', $file,
        '-vn', '-ar', '16000', '-ac', '1', '-c:a', 'pcm_s16le', $wav), 60);
    $result = $code === 0 && @filesize($wav) > 44 ? messagesSpeechText($wav, $config) : array('', 'decode');
    @unlink($wav);
    @unlink($temp);
    return $result;
}

// MajorDoMo compares a command with its patterns: the full stop of a sentence is not a part of it
function messagesSpeechCommand($text)
{
    return trim(preg_replace('/[\s.?!…]+$/u', '', preg_replace('/\s+/u', ' ', $text)));
}

// What is still to be downloaded: the program first, it is small and may not run here
function messagesSpeechFiles()
{
    $list = array();
    $program = messagesSpeechPack();
    if (count($program) && !is_file(messagesSpeechBin())) {
        $list[] = array('pack' => messagesSpeechDir() . $program[0], 'size' => $program[1], 'sha' => $program[2], 'program' => 1,
            'urls' => array('https://github.com/artt652/tinyasr-engine/releases/download/' . MESSAGES_SPEECH_PROGRAM . '/' . $program[0],
                'https://raw.githubusercontent.com/artt652/tinyasr-engine/programs/' . MESSAGES_SPEECH_PROGRAM . '/' . $program[0]));
    }
    if (@filesize(messagesSpeechDir() . MESSAGES_SPEECH_MODEL) != MESSAGES_SPEECH_MODEL_SIZE) {
        $list[] = array('pack' => messagesSpeechDir() . MESSAGES_SPEECH_MODEL . '.gz', 'size' => MESSAGES_SPEECH_PACK_SIZE, 'sha' => MESSAGES_SPEECH_PACK_SHA, 'program' => 0,
            'urls' => array('https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models/en-ru-uk.tzf.gz',
                'https://raw.githubusercontent.com/dkaraush/tinyasr/388ffb2eb7d3ba39d9c6b39272f2d6a47b1dc454/models/en-ru-uk.tzf.gz'));
    }
    return $list;
}

function messagesSpeechState()
{
    $state = json_decode((string)@file_get_contents(messagesSpeechDir() . 'state.json'), true);
    $state = is_array($state) ? $state : array();
    clearstatcache();
    $program = messagesSpeechPack();
    $total = MESSAGES_SPEECH_PACK_SIZE + (count($program) ? $program[1] : 0);
    $left = $alive = 0;
    foreach (messagesSpeechFiles() as $file) {
        $left += $file['size'] - (int)@filesize($file['pack']);
        $alive = max($alive, (int)@filemtime($file['pack']));
    }
    $alive = max($alive, isset($state['at']) ? (int)$state['at'] : 0);
    $ready = messagesSpeechReady();
    $loading = !$ready && !empty($state['run']) && time() - $alive < 60;
    $error = isset($state['error']) ? (string)$state['error'] : '';
    if (!$ready && !$loading && $error == '' && !empty($state['run'])) {
        $error = 'lost';
    }
    return array('ready' => $ready ? 1 : 0, 'loading' => $loading ? 1 : 0, 'error' => $ready || $loading ? '' : $error,
        'done' => max(0, min(100, (int)floor(($total - $left) / $total * 100))));
}

function messagesSpeechStateSave($state)
{
    @file_put_contents(messagesSpeechDir() . 'state.json', json_encode($state + array('at' => time())), LOCK_EX);
}

// Button "Install": the download goes on in a background request
function messagesSpeechInstall()
{
    $state = messagesSpeechState();
    if ($state['loading'] || $state['ready']) {
        return '';
    }
    if (!count(messagesSpeechPack())) {
        return 'arch';
    }
    if ((!is_dir(messagesSpeechDir()) && !@mkdir(messagesSpeechDir(), 0777, true)) || !is_writable(messagesSpeechDir())) {
        return 'dir';
    }
    $run = bin2hex(random_bytes(16));
    messagesSpeechStateSave(array('run' => hash('sha256', $run))); // the folder is open to the web
    getURLBackground(rtrim(BASE_URL, '/') . ROOTHTML . 'popup/app_messages.html?speech_make=' . $run);
    return '';
}

function messagesSpeechRemove()
{
    foreach ((array)glob(messagesSpeechDir() . '*') as $file) {
        @unlink($file);
    }
    @rmdir(messagesSpeechDir());
}

// The background request; $run is known only to this server
function messagesSpeechMake($run)
{
    $state = json_decode((string)@file_get_contents(messagesSpeechDir() . 'state.json'), true);
    if (empty($state['run']) || !is_string($run) || !hash_equals($state['run'], hash('sha256', $run))) {
        return;
    }
    $run = $state['run'];
    ignore_user_abort(true);
    @set_time_limit(0);
    $lock = SQLSelectOne("SELECT GET_LOCK('messages_speech_make', 0) AS OK");
    if (empty($lock['OK'])) {
        return;
    }
    $error = '';
    foreach (messagesSpeechFiles() as $file) {
        $error = messagesSpeechGet($file, $run);
        if ($error != '') {
            break;
        }
    }
    messagesSpeechStateSave(array('error' => $error));
    SQLSelectOne("SELECT RELEASE_LOCK('messages_speech_make') AS OK");
}

// One file: download, check, unpack. An error code or ''
function messagesSpeechGet($file, $run)
{
    $pack = $file['pack'];
    $good = function () use ($file, $pack) {
        clearstatcache();
        return @filesize($pack) == $file['size'] && hash_file('sha256', $pack) == $file['sha'];
    };
    // the file may be put there by hand
    for ($try = 0; $try < 8 && !($ok = $good()); $try++) {
        if ((int)@filesize($pack) >= $file['size']) {
            @unlink($pack);
        }
        messagesSpeechStateSave(array('run' => $run));
        messagesSpeechDownload($file['urls'][$try % 2], $pack);
    }
    if (empty($ok) && !$good()) {
        return 'net';
    }
    messagesSpeechStateSave(array('run' => $run));
    $error = $file['program'] ? messagesSpeechProgram($pack) : (messagesSpeechUnpack($pack, messagesSpeechDir() . MESSAGES_SPEECH_MODEL) ? '' : 'dir');
    @unlink($pack);
    return $error;
}

// Go on with a partly downloaded file
function messagesSpeechDownload($url, $path)
{
    clearstatcache();
    $have = (int)@filesize($path);
    $out = @fopen($path, 'ab');
    if (!$out) {
        return;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, array(CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_LOW_SPEED_LIMIT => 1000, CURLOPT_LOW_SPEED_TIME => 20, CURLOPT_USERAGENT => 'MajorDoMo app_messages'));
    if ($have) {
        curl_setopt($ch, CURLOPT_RANGE, $have . '-');
    }
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $part) use ($out, $have) {
        // the whole file instead of the rest: not to be glued
        if ($have && curl_getinfo($ch, CURLINFO_HTTP_CODE) != 206) {
            return 0;
        }
        return fwrite($out, $part);
    });
    curl_exec($ch);
    if (curl_errno($ch)) {
        DebMes('Speech: ' . $url . ': ' . curl_error($ch), 'app_messages');
    }
    curl_close($ch);
    fclose($out);
}
