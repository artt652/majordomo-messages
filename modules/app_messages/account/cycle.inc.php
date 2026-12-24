<?php
/*
 * The work of scripts/cycle_app_messages_account.php: PHP and the library, login, exchange. The settings page and the cycle talk
 * through the table messages_account: the page leaves ACTION and VALUE, the cycle - STATE and MESSAGE. Must stay valid for PHP 7.1.
 */

function messagesAccountEcho($text)
{
    echo date('H:i:s') . ' ' . $text . PHP_EOL;
}

// Heartbeat; false - the cycle has to finish
function messagesAccountAlive()
{
    static $beat = 0;
    $cycle = 'cycle_app_messages_account';
    if (time() - $beat >= 10) {
        $beat = time();
        setGlobal($cycle . 'Run', time(), 1);
    }
    $control = getGlobal($cycle . 'Control');
    return !file_exists('./reboot') && $control != 'stop' && $control != 'restart' && !messagesRuntimeParentLost();
}

function messagesAccountCycle($script)
{
    messagesAccountEnsure();
    $row = messagesAccountRow();
    if ($row['STATE'] == 'off') {
        messagesAccountEcho('Telegram account is not connected');
        return;
    }
    $config = messagesAccountConfig(true);
    $dir = messagesAccountDir();
    if ($dir == '') {
        messagesAccountState('error', messagesLang('MESSAGES_ACC_NO_DIR'));
        messagesAccountPause(60);
        return;
    }
    $php = messagesAccountPrepare($config['php'], $dir);
    if ($php == '') {
        return;
    }
    if ($php !== PHP_BINARY && getenv('MESSAGES_PHP_STARTED') !== $php) {
        messagesAccountEcho('continuing with ' . $php);
        global $db;
        $db->Disconnect();
        if (messagesRuntimePhpExec($php, $script)) {
            exit;
        }
        $db->Connect();
        messagesAccountState('error', messagesLang('MESSAGES_ACC_INSTALL_ERROR') . ' ' . $php);
        messagesAccountPause(60);
        return;
    }
    require_once messagesRuntimeLibraryDir($dir) . '/vendor/autoload.php';
    include_once(DIR_MODULES . 'app_messages/account/client.inc.php');
    if (!(int)$row['LOGGED'] && !in_array($row['STATE'], array('need_code', 'need_password'))) {
        messagesAccountWipe(false); // a new login starts with a clean session
    }
    try {
        $client = messagesAccountClient::open($config, $dir);
        messagesTelegramTransport($client);
        messagesAccountWork($client);
    } catch (Throwable $e) {
        while ($e->getPrevious()) {
            $e = $e->getPrevious(); // the event loop wraps the reason
        }
        messagesAccountEcho(get_class($e) . ': ' . $e->getMessage());
        DebMes('Telegram account: ' . get_class($e) . ': ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine(), 'app_messages');
        messagesAccountState('error', messagesLang('MESSAGES_ACC_NO_CONNECTION') . ' ' . mb_substr($e->getMessage(), 0, 200, 'UTF-8'));
        messagesAccountPause(40);
    }
}

// Wait before the cycle ends and is started again; the account can be switched off meanwhile
function messagesAccountPause($seconds)
{
    for ($i = 0; $i < $seconds && messagesAccountAlive(); $i++) {
        $action = messagesAccountTake(array('logout', 'phone'));
        if ($action['ACTION'] == 'logout') {
            messagesAccountForget();
            return;
        }
        if ($action['ACTION'] == 'phone') {
            messagesAccountAsk('phone', $action['VALUE']); // for the next start
            return;
        }
        sleep(1);
    }
}

// Find PHP and the library, download them if asked. Returns the PHP; '' - finish
function messagesAccountPrepare($setting, $dir)
{
    $error = '';
    while (true) {
        $seen = array();
        $php = messagesRuntimePhpFind($setting, $dir, $seen);
        $library = messagesRuntimeLibraryState($dir);
        $update = ($php != '' && $library == 'old');
        if ($php != '' && $library == 'ok') {
            return $php;
        }
        if (!$update || $error != '') {
            $lines = array();
            if ($error != '') {
                $lines[] = messagesLang('MESSAGES_ACC_INSTALL_ERROR') . ' ' . $error;
            }
            if ($php == '') {
                $lines[] = messagesLang('MESSAGES_ACC_NEED_PHP') . (count($seen) ? ': ' . implode('; ', $seen) : '') . '.';
            }
            if ($library == 'none') {
                $lines[] = messagesLang('MESSAGES_ACC_NEED_LIBRARY');
            }
            $lines[] = messagesLang(($php == '' && messagesRuntimePhpBuild() == '') ? 'MESSAGES_ACC_NO_BUILD' : 'MESSAGES_ACC_INSTALL_HINT');
            messagesAccountState('need_files', implode("\n", $lines));
            messagesAccountEcho(implode(' ', $lines));
            while (true) {
                if (!messagesAccountAlive()) {
                    return '';
                }
                $action = messagesAccountTake(array('logout', 'install'));
                if ($action['ACTION'] == 'logout') {
                    messagesAccountForget();
                    return '';
                }
                if ($action['ACTION'] == 'install') {
                    break;
                }
                sleep(1);
            }
        }
        $error = '';
        if ($php == '') {
            $title = messagesLang('MESSAGES_ACC_INSTALL_PHP');
            messagesAccountState('installing', $title);
            $error = messagesRuntimePhpInstall($dir, function ($percent) use ($title) {
                messagesAccountAlive();
                messagesAccountState('installing', $title . ': ' . $percent . '%');
            });
            if ($error != '') {
                $error = ($error == 'no_build') ? messagesLang('MESSAGES_ACC_NO_BUILD') : $error;
                continue;
            }
            $php = messagesRuntimePhpDownloaded($dir);
        }
        $title = messagesLang('MESSAGES_ACC_INSTALL_LIBRARY');
        messagesAccountState('installing', $title);
        $shown = 0;
        $error = messagesRuntimeLibraryInstall($php, $dir, function ($output) use ($title, &$shown) {
            messagesAccountAlive();
            $done = substr_count($output, 'Extracting archive'); // one line for every package
            if ($done > $shown) {
                $shown = $done;
                messagesAccountState('installing', $title . ': ' . $done);
            }
        });
    }
}

// Login and exchange until the cycle is asked to stop
function messagesAccountWork($client)
{
    // works during long uploads too: the page and the bot see that the account is alive and whether Telegram answers
    $probe = time() + 60;
    $busy = false;
    $timer = \Revolt\EventLoop::repeat(10, function () use ($client, &$probe, &$busy) {
        messagesAccountAlive();
        if ($busy || $probe > time() || $client->state() != 'connected') {
            return;
        }
        $busy = true;
        $ok = $client->ping();
        messagesAccountHealth($ok);
        $probe = time() + ($ok ? 60 : 10);
        $busy = false;
    });
    try {
        messagesAccountExchange($client);
    } finally {
        \Revolt\EventLoop::cancel($timer);
    }
}

function messagesAccountExchange($client)
{
    $connected = false;
    $check = 0;
    $error = '';
    while (messagesAccountAlive()) {
        if (!$connected || $check <= time()) {
            $check = time() + 30;
            $state = $client->state();
            if ($state == 'connected' && !$connected) {
                $me = $client->me();
                if ($me['bot']) {
                    throw new Exception('This is a bot');
                }
                messagesAccountSave(array('STATE' => 'connected', 'MESSAGE' => '', 'HINT' => '', 'LOGGED' => 1, 'NAME' => $me['name'], 'USERNAME' => $me['username'], 'PHONE' => $me['phone'], 'FAILED_AT' => 0));
                messagesAccountHealth(true);
                messagesAccountEcho('connected');
                $connected = true;
                $error = '';
            } elseif ($state != 'connected' && $connected) {
                // the session was closed on another device
                messagesAccountSave(array('LOGGED' => 0));
                $connected = false;
                $error = messagesLang('MESSAGES_ACC_CLOSED');
            }
        }
        $action = messagesAccountTake($connected ? array('logout') : array('logout', 'phone', 'code', 'password'));
        if ($action['ACTION'] == 'logout') {
            try {
                $client->logout();
            } catch (Throwable $e) {
                DebMes('Telegram account: logout: ' . $e->getMessage(), 'app_messages');
            }
            messagesTelegramTransport(false);
            messagesAccountForget();
            return;
        }
        if ($connected) {
            $client->poll();
            messagesAccountTick();
            continue;
        }
        if ($action['ACTION'] != '') {
            $error = '';
            messagesAccountState('wait', '');
            try {
                $client->login($action['ACTION'], $action['VALUE']);
            } catch (Throwable $e) {
                $error = messagesAccountLoginError(isset($e->rpc) ? (string)$e->rpc : $e->getMessage());
                messagesAccountEcho($action['ACTION'] . ': ' . $e->getMessage());
            }
            $state = $client->state();
        }
        if ($state != 'connected') {
            if ($state == 'signup') {
                $state = 'phone';
                $error = messagesLang('MESSAGES_ACC_NO_ACCOUNT');
            }
            messagesAccountSave(array('STATE' => 'need_' . $state, 'MESSAGE' => $error, 'HINT' => ($state == 'password') ? $client->hint() : ''));
            \Amp\delay(1);
        }
    }
}

function messagesAccountLoginError($text)
{
    $known = array('PHONE_NUMBER_INVALID' => 'MESSAGES_ACC_BAD_PHONE', 'PHONE_CODE_' => 'MESSAGES_ACC_BAD_CODE', 'PASSWORD_HASH_INVALID' => 'MESSAGES_ACC_BAD_PASSWORD',
        'API_ID_' => 'MESSAGES_ACC_BAD_API', 'FLOOD' => 'MESSAGES_ACC_FLOOD');
    foreach ($known as $part => $key) {
        if (strpos($text, $part) !== false) {
            return messagesLang($key) . ' (' . $text . ')';
        }
    }
    return $text;
}
