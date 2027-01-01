<?php
/*
 * Speech to text on this server: TinyASR (github.com/dkaraush/tinyasr). The program is a part of the module (tinyasr/),
 * the model is downloaded by a button in the settings. Nothing is sent outside.
 */

define('MESSAGES_SPEECH_MODEL', 'en-ru-uk.tzf');
define('MESSAGES_SPEECH_MODEL_SIZE', 38257705);
define('MESSAGES_SPEECH_PACK_SIZE', 33400935);
define('MESSAGES_SPEECH_PACK_SHA', '5215d4e6c90b9c119f1267862d83833ba5b6ea9c28c5df4ebefe4265e26f2f53');
define('MESSAGES_SPEECH_SECONDS', 600);

function messagesSpeechDir()
{
    return ROOT . 'cms/tinyasr/';
}

// The program for this processor, '' - there is none
function messagesSpeechPack()
{
    $arches = array('x86_64' => 'x64', 'amd64' => 'x64', 'aarch64' => 'arm64', 'arm64' => 'arm64');
    $arch = strtolower(php_uname('m'));
    if (php_uname('s') != 'Linux' || !isset($arches[$arch]) || !function_exists('proc_open')) {
        return '';
    }
    return DIR_MODULES . 'app_messages/tinyasr/tinyasr-' . $arches[$arch] . '.gz';
}

// A name of its own for each version: an update of the module replaces the program
function messagesSpeechBin()
{
    $pack = messagesSpeechPack();
    return $pack != '' ? messagesSpeechDir() . 'tinyasr-' . (int)@filesize($pack) : '';
}

function messagesSpeechReady()
{
    return messagesSpeechPack() != '' && @filesize(messagesSpeechDir() . MESSAGES_SPEECH_MODEL) == MESSAGES_SPEECH_MODEL_SIZE;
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

// The program in cms/tinyasr; an error code or ''
function messagesSpeechProgram()
{
    $bin = messagesSpeechBin();
    if ($bin == '') {
        return 'arch';
    }
    if (is_file($bin) && is_executable($bin)) {
        return '';
    }
    if (!is_dir(messagesSpeechDir()) && !@mkdir(messagesSpeechDir(), 0777, true)) {
        return 'dir';
    }
    foreach ((array)glob(messagesSpeechDir() . 'tinyasr-*') as $old) {
        @unlink($old);
    }
    if (!messagesSpeechUnpack(messagesSpeechPack(), $bin)) {
        return 'dir';
    }
    @chmod($bin, 0755);
    list($code, $text, $error) = messagesSpeechRun(array($bin, '--version'), 10);
    if ($code !== 0) {
        DebMes('Speech: the program does not run: ' . $code . ' ' . $error, 'app_messages');
        @unlink($bin);
        return 'run';
    }
    return '';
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
    $error = messagesSpeechProgram();
    if ($error != '') {
        return array('', $error);
    }
    $lang = messagesSpeechLang($config);
    if ($lang == '') {
        $site = defined('SETTINGS_SITE_LANGUAGE') ? SETTINGS_SITE_LANGUAGE : '';
        $lang = $site == 'ru' ? 'ru' : ($site == 'ua' || $site == 'uk' ? 'uk' : 'en');
    }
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

function messagesSpeechState()
{
    $state = json_decode((string)@file_get_contents(messagesSpeechDir() . 'state.json'), true);
    $state = is_array($state) ? $state : array();
    clearstatcache();
    $part = messagesSpeechDir() . MESSAGES_SPEECH_MODEL . '.gz';
    $alive = max((int)@filemtime($part), isset($state['at']) ? (int)$state['at'] : 0);
    $ready = messagesSpeechReady();
    $loading = !$ready && !empty($state['run']) && time() - $alive < 60;
    $error = isset($state['error']) ? (string)$state['error'] : '';
    if (!$ready && !$loading && $error == '' && !empty($state['run'])) {
        $error = 'lost';
    }
    return array('ready' => $ready ? 1 : 0, 'loading' => $loading ? 1 : 0, 'error' => $ready || $loading ? '' : $error,
        'done' => min(100, (int)floor((int)@filesize($part) / MESSAGES_SPEECH_PACK_SIZE * 100)));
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
        return;
    }
    $error = messagesSpeechProgram();
    if ($error != '') {
        if ($error != 'dir' || is_dir(messagesSpeechDir())) {
            messagesSpeechStateSave(array('error' => $error));
        }
        return $error;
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
    $pack = messagesSpeechDir() . MESSAGES_SPEECH_MODEL . '.gz';
    $error = 'net';
    $good = function () use ($pack) {
        clearstatcache();
        return @filesize($pack) == MESSAGES_SPEECH_PACK_SIZE && hash_file('sha256', $pack) == MESSAGES_SPEECH_PACK_SHA;
    };
    $sources = array('https://huggingface.co/TelegramMessenger/TinyASR/resolve/main/models/en-ru-uk.tzf.gz',
        'https://raw.githubusercontent.com/dkaraush/tinyasr/388ffb2eb7d3ba39d9c6b39272f2d6a47b1dc454/models/en-ru-uk.tzf.gz');
    // the file may be put there by hand
    for ($try = 0; $try < 8 && !$good(); $try++) {
        clearstatcache();
        if ((int)@filesize($pack) >= MESSAGES_SPEECH_PACK_SIZE) {
            @unlink($pack);
        }
        messagesSpeechStateSave(array('run' => $run));
        messagesSpeechDownload($sources[$try % 2], $pack);
    }
    if ($good()) {
        messagesSpeechStateSave(array('run' => $run));
        $error = messagesSpeechUnpack($pack, messagesSpeechDir() . MESSAGES_SPEECH_MODEL) ? '' : 'dir';
        @unlink($pack);
    }
    messagesSpeechStateSave(array('error' => $error));
    SQLSelectOne("SELECT RELEASE_LOCK('messages_speech_make') AS OK");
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
