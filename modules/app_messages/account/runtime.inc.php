<?php
/*
 * PHP and the MadelineProto library for the cycle of the Telegram account. MajorDoMo may run on any PHP 7.1+; the cycle needs
 * 64-bit PHP 8.3+, so it looks for a suitable one and restarts itself with it. What is missing is downloaded when asked in the
 * settings; the system is not changed, everything is in the directory of the account. This file must stay valid for PHP 7.1.
 *
 * Downloads (versions and SHA-256 are fixed here):
 *  - static PHP from https://static-php.dev (Linux and macOS, x86_64 and arm64);
 *  - Composer from https://getcomposer.org, it installs the packages of composer.lock and checks them itself.
 */

define('MESSAGES_RUNTIME_PHP_MIN', '8.3.0');
define('MESSAGES_RUNTIME_PHP_BUILD', '8.4.23');
define('MESSAGES_RUNTIME_PHP_URL', 'https://dl.static-php.dev/static-php-cli/bulk/');
define('MESSAGES_RUNTIME_COMPOSER_VERSION', '2.11.4');
define('MESSAGES_RUNTIME_COMPOSER_SHA256', '564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de');

function messagesRuntimePhpBuilds()
{
    return array(
        'linux-x86_64' => '5fa2b5f1cc9d7f79b19718926b4f4f0bb6949db52073b2fabf8ae52de3993af5',
        'linux-aarch64' => '1faabbea9c500daab9ba202cb75ea9876191a2a8f902244e9d0464addb9b55b1',
        'macos-x86_64' => 'be88a71134d43e8800946f8372da931ee1796c400a1fb4cf2afd718644251ffc',
        'macos-aarch64' => '4a5dca6df0211f7fb21425cf1c867968b2dfb7c079f98cf37770c5728e0bf709',
    );
}

function messagesRuntimePhpExtensions()
{
    return array('ctype', 'curl', 'dom', 'fileinfo', 'filter', 'gd', 'gmp', 'hash', 'iconv', 'json', 'mbstring', 'mysqli', 'openssl', 'xml', 'zlib');
}

function messagesRuntimeIsTermux()
{
    return DIRECTORY_SEPARATOR == '/' && (is_dir('/data/data/com.termux') || getenv('TERMUX_VERSION') || strpos(PHP_BINARY, 'com.termux') !== false);
}

// Name of the build for this system, '' - there is none (Windows, Android, 32-bit)
function messagesRuntimePhpBuild()
{
    $os = (PHP_OS == 'Linux') ? 'linux' : ((PHP_OS == 'Darwin') ? 'macos' : '');
    $arch = strtolower(php_uname('m'));
    $arch = in_array($arch, array('x86_64', 'amd64')) ? 'x86_64' : (in_array($arch, array('aarch64', 'arm64')) ? 'aarch64' : '');
    // a 64-bit kernel with a 32-bit system cannot be told from here; the downloaded file is checked before use
    return ($os == '' || $arch == '' || messagesRuntimeIsTermux()) ? '' : $os . '-' . $arch;
}

// Run a command: array(code, output)
function messagesRuntimeRun($command, $timeout = 20, $env = null, $cwd = null, $progress = null)
{
    if (!function_exists('proc_open')) {
        return array(-1, 'proc_open is disabled');
    }
    $process = @proc_open($command . ' 2>&1', array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $pipes, $cwd, $env);
    if (!is_resource($process)) {
        return array(-1, 'cannot start');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $output = '';
    $until = time() + $timeout;
    $code = -1;
    while (true) {
        $part = stream_get_contents($pipes[1]);
        $output .= $part;
        $status = proc_get_status($process);
        if (!$status['running']) {
            $code = $status['exitcode'];
            $output .= stream_get_contents($pipes[1]);
            break;
        }
        if (time() >= $until) {
            proc_terminate($process);
            $output .= "\ntimeout";
            break;
        }
        if ($progress) {
            call_user_func($progress, $output);
        }
        usleep(100000);
    }
    fclose($pipes[1]);
    proc_close($process);
    return array($code, trim($output));
}

// What a PHP binary can do: array('path', 'version', 'ok', 'error'); array() - it is not PHP
function messagesRuntimePhpInfo($path)
{
    static $cache = array();
    if (isset($cache[$path])) {
        return $cache[$path];
    }
    $code = 'echo "MSG:".PHP_VERSION."|".PHP_INT_SIZE."|".PHP_SAPI."|".implode(",",array_map("strtolower",get_loaded_extensions()));';
    list(, $output) = messagesRuntimeRun(escapeshellarg($path) . ' -r ' . escapeshellarg($code));
    $info = array();
    if (preg_match('/MSG:([^|\s]+)\|(\d)\|(\w[\w-]*)\|(\S*)/', $output, $m)) {
        $missing = array_diff(messagesRuntimePhpExtensions(), explode(',', $m[4]));
        $error = '';
        if (version_compare($m[1], MESSAGES_RUNTIME_PHP_MIN, '<')) {
            $error = '< ' . MESSAGES_RUNTIME_PHP_MIN;
        } elseif ($m[2] != '8') {
            $error = '32-bit';
        } elseif ($m[3] != 'cli') {
            $error = $m[3];
        } elseif (count($missing)) {
            $error = '- ' . implode(', ', $missing);
        }
        $info = array('path' => $path, 'version' => $m[1], 'ok' => $error == '', 'error' => $error);
    }
    return $cache[$path] = $info;
}

function messagesRuntimePhpDownloaded($dir)
{
    return $dir . DIRECTORY_SEPARATOR . 'php-' . MESSAGES_RUNTIME_PHP_BUILD . DIRECTORY_SEPARATOR . 'php';
}

// All candidates in order of preference: the setting, the current one, the system, the downloaded one
function messagesRuntimePhpCandidates($setting, $dir)
{
    if ($setting != '') {
        return array($setting);
    }
    $list = array();
    if (PHP_SAPI == 'cli' && PHP_BINARY != '') {
        $list[] = PHP_BINARY;
    }
    if (defined('PATH_TO_PHP') && PATH_TO_PHP != '') {
        $list[] = PATH_TO_PHP;
    }
    if (DIRECTORY_SEPARATOR == '/') {
        $names = array('php8.5', 'php8.4', 'php8.3', 'php85', 'php84', 'php83', 'php');
        $dirs = array_merge(explode(':', (string)getenv('PATH')), array('/usr/local/bin', '/usr/bin', '/bin', '/opt/bin', '/opt/homebrew/bin', '/data/data/com.termux/files/usr/bin'));
        foreach ($names as $name) {
            foreach (array_unique($dirs) as $d) {
                if ($d != '' && @is_executable($d . '/' . $name)) {
                    $list[] = $d . '/' . $name;
                }
            }
        }
        // Synology packages, Remi (RHEL), cPanel, Plesk
        foreach (array('/var/packages/PHP8*/target/usr/local/bin/php8*', '/opt/remi/php8*/root/usr/bin/php', '/opt/cpanel/ea-php8*/root/usr/bin/php', '/opt/plesk/php/8*/bin/php') as $mask) {
            foreach (array_reverse(@glob($mask) ?: array()) as $path) {
                if (preg_match('/php\d*$/', $path)) {
                    $list[] = $path;
                }
            }
        }
    }
    $list[] = messagesRuntimePhpDownloaded($dir);
    return array_values(array_unique($list));
}

// The PHP for the cycle: path or ''; $seen - what has been checked, for the message
function messagesRuntimePhpFind($setting, $dir, &$seen)
{
    $seen = array();
    foreach (messagesRuntimePhpCandidates($setting, $dir) as $path) {
        if (strpos($path, DIRECTORY_SEPARATOR) !== false && !@is_file($path)) {
            continue;
        }
        $info = messagesRuntimePhpInfo($path);
        if (!count($info)) {
            continue;
        }
        if ($info['ok']) {
            return $path;
        }
        // links to the same binary are of no interest
        $key = $info['version'] . ', ' . $info['error'];
        if (!isset($seen[$key])) {
            $seen[$key] = $path . ' (' . $key . ')';
        }
    }
    return '';
}

// Options for the found PHP: a static build does not know where the system keeps certificates
function messagesRuntimePhpOptions()
{
    $options = array('-d', 'memory_limit=-1');
    foreach (array('/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/ca-bundle.pem', '/etc/ssl/cert.pem') as $file) {
        if (@is_readable($file)) {
            array_push($options, '-d', 'openssl.cafile=' . $file, '-d', 'curl.cainfo=' . $file);
            break;
        }
    }
    return $options;
}

// Continue the script in another PHP. The process stays the same where possible; otherwise the child watches the parent
function messagesRuntimePhpExec($path, $script)
{
    $args = array_merge(messagesRuntimePhpOptions(), array($script));
    $env = getenv() ?: array();
    $env['MESSAGES_PHP_STARTED'] = $path;
    // variables of the old PHP make the new one read foreign settings
    unset($env['PHPRC'], $env['PHP_INI_SCAN_DIR']);
    if (function_exists('pcntl_exec') && DIRECTORY_SEPARATOR == '/' && strpos($path, '/') === 0) {
        @pcntl_exec($path, $args, $env);
    }
    $env['MESSAGES_PARENT'] = getmypid();
    $command = escapeshellarg($path) . ' ' . implode(' ', array_map('escapeshellarg', $args));
    if (DIRECTORY_SEPARATOR == '/') {
        $command = 'exec ' . $command; // no shell in between
    }
    $process = @proc_open($command, array(0 => array('file', (DIRECTORY_SEPARATOR == '/') ? '/dev/null' : 'NUL', 'r'), 1 => STDOUT, 2 => STDERR), $pipes, getcwd(), $env);
    if (!is_resource($process)) {
        return false;
    }
    while (true) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            return true;
        }
        sleep(1);
    }
}

// The process that started this one with proc_open is gone
function messagesRuntimeParentLost()
{
    $parent = (int)getenv('MESSAGES_PARENT');
    return $parent && function_exists('posix_getppid') && posix_getppid() != $parent;
}

// Download with a checksum; '' or an error. $progress(percent)
function messagesRuntimeDownload($url, $path, $sha256, $progress = null)
{
    if (!function_exists('curl_init')) {
        return 'curl';
    }
    $f = @fopen($path . '.part', 'wb');
    if (!$f) {
        return 'cannot write ' . $path;
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_FILE, $f);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_FAILONERROR, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
    curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1000);
    curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, 60);
    if ($progress) {
        $last = -1;
        curl_setopt($ch, CURLOPT_NOPROGRESS, false);
        curl_setopt($ch, CURLOPT_PROGRESSFUNCTION, function ($ch, $total, $now) use ($progress, &$last) {
            $percent = ($total > 0) ? (int)($now * 100 / $total) : 0;
            if ($percent >= $last + 10) {
                $last = $percent;
                call_user_func($progress, $percent);
            }
            return 0;
        });
    }
    $ok = curl_exec($ch);
    $error = curl_error($ch);
    fclose($f);
    if (!$ok) {
        @unlink($path . '.part');
        return $error;
    }
    if (!hash_equals($sha256, hash_file('sha256', $path . '.part'))) {
        @unlink($path . '.part');
        return 'SHA-256';
    }
    @unlink($path);
    return @rename($path . '.part', $path) ? '' : 'cannot write ' . $path;
}

// Static PHP into the directory of the account; '' or an error
function messagesRuntimePhpInstall($dir, $progress = null)
{
    $build = messagesRuntimePhpBuild();
    $builds = messagesRuntimePhpBuilds();
    if ($build == '' || !isset($builds[$build])) {
        return 'no_build';
    }
    $target = messagesRuntimePhpDownloaded($dir);
    $folder = dirname($target);
    if (!is_dir($folder) && !@mkdir($folder, 0770, true)) {
        return 'cannot write ' . $folder;
    }
    $archive = $folder . DIRECTORY_SEPARATOR . 'php.tar.gz';
    $error = messagesRuntimeDownload(MESSAGES_RUNTIME_PHP_URL . 'php-' . MESSAGES_RUNTIME_PHP_BUILD . '-cli-' . $build . '.tar.gz', $archive, $builds[$build], $progress);
    if ($error != '') {
        return $error;
    }
    list($code, $output) = messagesRuntimeRun('tar -xzf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($folder), 120);
    if ($code != 0 || !is_file($target)) {
        try {
            $phar = new PharData($archive);
            $phar->extractTo($folder, 'php', true);
        } catch (Exception $e) {
            $output .= ' ' . $e->getMessage();
        }
    }
    @unlink($archive);
    if (!is_file($target)) {
        return trim($output);
    }
    @chmod($target, 0750);
    $info = messagesRuntimePhpInfo($target);
    if (empty($info['ok'])) {
        @unlink($target);
        return 'PHP ' . MESSAGES_RUNTIME_PHP_BUILD . ' does not start here' . (isset($info['error']) ? ': ' . $info['error'] : ' (noexec, 32-bit system?)');
    }
    return '';
}

function messagesRuntimeLibraryDir($dir)
{
    return $dir . DIRECTORY_SEPARATOR . 'library';
}

// 'none', 'ok' or 'old' - the module has been updated and needs other versions
function messagesRuntimeLibraryState($dir)
{
    $library = messagesRuntimeLibraryDir($dir);
    if (!is_file($library . '/vendor/autoload.php') || !is_file($library . '/installed')) {
        return 'none';
    }
    return (trim((string)@file_get_contents($library . '/installed')) == md5_file(__DIR__ . '/composer.lock')) ? 'ok' : 'old';
}

function messagesRuntimeLibraryInstall($php, $dir, $progress = null)
{
    $library = messagesRuntimeLibraryDir($dir);
    if (!is_dir($library) && !@mkdir($library, 0770, true)) {
        return 'cannot write ' . $library;
    }
    foreach (array('composer.json', 'composer.lock') as $file) {
        if (!@copy(__DIR__ . '/' . $file, $library . '/' . $file)) {
            return 'cannot write ' . $library;
        }
    }
    $composer = $dir . DIRECTORY_SEPARATOR . 'composer.phar';
    if (!is_file($composer) || hash_file('sha256', $composer) !== MESSAGES_RUNTIME_COMPOSER_SHA256) {
        $error = messagesRuntimeDownload('https://getcomposer.org/download/' . MESSAGES_RUNTIME_COMPOSER_VERSION . '/composer.phar', $composer, MESSAGES_RUNTIME_COMPOSER_SHA256);
        if ($error != '') {
            return 'Composer: ' . $error;
        }
    }
    @unlink($library . '/installed'); // an interrupted installation is not used
    $env = getenv() ?: array();
    unset($env['PHPRC'], $env['PHP_INI_SCAN_DIR']);
    $env['COMPOSER_HOME'] = $dir . DIRECTORY_SEPARATOR . 'composer';
    $env['COMPOSER_ALLOW_SUPERUSER'] = '1';
    $env['COMPOSER_PROCESS_TIMEOUT'] = '900';
    $command = implode(' ', array_map('escapeshellarg', array_merge(array($php), messagesRuntimePhpOptions(),
        array($composer, 'install', '--no-dev', '--no-interaction', '--no-ansi', '--no-scripts', '--prefer-dist', '--optimize-autoloader'))));
    list($code, $output) = messagesRuntimeRun($command, 1800, $env, $library, $progress);
    if ($code != 0 || !is_file($library . '/vendor/autoload.php')) {
        return 'Composer: ' . mb_substr($output, -600);
    }
    return @file_put_contents($library . '/installed', md5_file(__DIR__ . '/composer.lock')) ? '' : 'cannot write ' . $library;
}
