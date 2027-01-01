<?php
/*
 * One subscription for all open "MQTT" chats: scripts/cycle_app_messages_mqtt.php keeps the last value of every topic and the latest
 * messages in memory, a request of the page takes what is new through a local port. Nothing is written to the disk or the database.
 * The port and the secret are new at every start, see messagesMqttDoor().
 */

define('MESSAGES_MQTT_CYCLE', 'cycle_app_messages_mqtt');
define('MESSAGES_MQTT_IDLE', 60); // seconds without questions - the subscription is closed

function messagesMqttConfig()
{
    $module = new app_messages();
    $module->getConfig();
    return is_array($module->config) ? $module->config : array();
}

// How the server gets messages: 'cycle' (by default) - one background cycle for all, 'request' - a request of its own for every chat
function messagesMqttWay($config)
{
    return isset($config['MESSAGES_MQTT_WAY']) && $config['MESSAGES_MQTT_WAY'] == 'request' ? 'request' : 'cycle';
}

// The cycle is for the "MQTT" chat, if it is set so, and for "MQTT devices"
function messagesMqttCycleNeeded($config)
{
    return (messagesMqttWay($config) == 'cycle' && messagesMqttAccess($config) != 'off' && messagesMqttBroker($config)) || messagesMqttdOn($config);
}

// The cycle sees by this that the broker or the topics have changed
function messagesMqttSign($config)
{
    return md5(serialize(array(messagesMqttBroker($config), messagesMqttFilter($config), messagesMqttdOn($config), messagesMqttdPrefix($config))));
}

function messagesMqttCode()
{
    return @filemtime(__FILE__) . '-' . @filemtime(DIR_MODULES . 'app_messages/messages_mqtt.inc.php')
        . '-' . @filemtime(DIR_MODULES . 'app_messages/messages_mqttd.inc.php') . '-' . @filemtime(DIR_MODULES . 'app_messages/messages_mqttd_template.inc.php');
}

class messagesMqttHub
{
    public $run;
    public $error = '';
    public $client = null;
    private $seq = 0;
    private $latest = array(); // topic => row, in the order of numbers
    private $kept = array();   // topic => what the broker keeps
    private $ring = array();   // number => row
    private $first = 1;        // the first number in the ring
    private $ringSize = 0;
    private $size = 0;
    private $renewed = 0;

    public function __construct()
    {
        $this->run = substr(md5(uniqid('', true) . mt_rand()), 0, 12);
    }

    public function connect($config)
    {
        $broker = messagesMqttBroker($config);
        $this->client = new messagesMqttClient();
        if (!$broker || !$this->client->connect($broker) || !$this->subscribe($config)) {
            $this->error = $broker ? $this->client->error : 'none';
            $this->client->close();
            $this->client = null;
            return false;
        }
        $this->error = '';
        return true;
    }

    // Repeated from time to time: the broker sends again what it keeps, there is no other way to learn that it has begun to keep something
    private function subscribe($config)
    {
        $this->renewed = time();
        return $this->client->subscribe(array_merge(messagesMqttFilter($config), array('$SYS/#')));
    }

    public function work($config)
    {
        if (time() - $this->renewed > 120) {
            $this->subscribe($config);
        }
        $list = $this->client->read(0);
        foreach ($list ?: array() as $packet) {
            $message = $this->client->message($packet);
            if ($message && preg_match('//u', $message[0])) {
                $this->take($message);
            }
        }
        if ($list === false || $this->client->error != '') {
            $this->error = 'lost';
            $this->client->close();
            $this->client = null;
        }
    }

    // A row: [topic, payload, how it is known, 1, length, binary, time, cut]; how: 0 - now, 1 - kept by the broker
    private function take($message)
    {
        list($topic, $payload, $retain) = $message;
        $key = ' ' . $topic;
        $old = isset($this->latest[$key]) ? $this->latest[$key] : null;
        if ($retain) {
            $sign = strlen($payload) . crc32($payload);
            if (isset($this->kept[$key]) && $this->kept[$key] === $sign) {
                return;
            }
            $this->kept[$key] = $sign;
        } elseif ($payload === '') {
            unset($this->kept[$key]);
        }
        $row = messagesMqttRow($message, 1, $this->size > 24000000 ? 500 : MESSAGES_MQTT_PAYLOAD);
        $row[6] = microtime(true);
        // a value that has come later than the kept one stays
        if ($retain && $old && $old['row'][2] != 1 && $old['row'][1] !== $row[1]) {
            return;
        }
        $this->seq++;
        if ($old) {
            $this->size -= strlen($old['row'][1]);
            unset($this->latest[$key]);
        }
        if ($payload !== '' && ($old || count($this->latest) < 30000)) {
            $this->latest[$key] = array('seq' => $this->seq, 'row' => $row);
            $this->size += strlen($row[1]);
        }
        $this->ring[$this->seq] = $row;
        $this->ringSize += strlen($row[1]) + 200;
        while ($this->ringSize > 8000000 || count($this->ring) > 8000) {
            $this->ringSize -= strlen($this->ring[$this->first][1]) + 200;
            unset($this->ring[$this->first++]);
        }
    }

    // What is new after the number $since. A page that knows nothing or is far behind gets the last values: how = 2, 3 - and the broker keeps something
    public function news($run, $since)
    {
        $since = $run === $this->run ? min($since, $this->seq) : 0;
        $rows = array();
        $size = 0;
        $now = microtime(true);
        $last = $this->seq;
        $behind = $since < $this->first - 1 || ($since == 0 && $this->seq);
        $add = function ($seq, $row) use (&$rows, &$size, &$last, $now) {
            $row[6] = max(0, (int)(($now - $row[6]) * 1000));
            $rows[] = $row;
            $size += strlen($row[1]) + 100;
            if (count($rows) >= 4000 || $size > 1500000) {
                $last = $seq;
                return false;
            }
            return true;
        };
        if ($behind) {
            foreach ($this->latest as $key => $x) {
                if ($x['seq'] > $since) {
                    $row = $x['row'];
                    $row[2] = $row[2] == 1 ? 1 : (isset($this->kept[$key]) ? 3 : 2);
                    if (!$add($x['seq'], $row)) {
                        break;
                    }
                }
            }
        } else {
            for ($i = $since + 1; $i <= $this->seq && $add($i, $this->ring[$i]); $i++);
        }
        return array('ok' => 1, 'run' => $this->run, 'seq' => $last, 'more' => $last < $this->seq ? 1 : 0, 'on' => $this->client ? 1 : 0, 'error' => $this->error, 't' => $now, 'm' => $rows);
    }
}

function messagesMqttCycle($tick)
{
    $server = @stream_socket_server('tcp://127.0.0.1:0', $code, $text);
    if (!$server) {
        echo date('H:i:s') . ' No local port: ' . $text . PHP_EOL;
        return;
    }
    $secret = function_exists('random_bytes') ? bin2hex(random_bytes(16)) : md5(uniqid('', true) . mt_rand());
    setGlobal(MESSAGES_MQTT_CYCLE . 'Door', (int)substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . ':' . $secret);
    $code = messagesMqttCode();
    setGlobal(MESSAGES_MQTT_CYCLE . 'Code', $code);
    $config = messagesMqttConfig();
    $sign = messagesMqttSign($config);
    $hub = null;
    $home = messagesMqttdOn($config) ? new messagesMqttdHub($config) : null; // "MQTT devices": works all the time
    $asked = $again = $read_config = 0;
    while ($tick()) {
        $read = array($server);
        if ($hub && $hub->client) {
            $read[] = $hub->client->socket();
        }
        if ($home && $home->client) {
            $read[] = $home->client->socket();
        }
        $none = null;
        $ready = @stream_select($read, $none, $none, ($hub && $hub->client && $hub->client->pending()) || ($home && $home->client && $home->client->pending()) ? 0 : 1);
        if ($ready && in_array($server, $read, true) && ($guest = @stream_socket_accept($server, 0))) {
            stream_set_timeout($guest, 1);
            $ask = json_decode((string)fgets($guest, 4096), true);
            if (is_array($ask) && isset($ask['secret'], $ask['run'], $ask['since'], $ask['sign'], $ask['code']) && hash_equals($secret, (string)$ask['secret'])) {
                if (empty($ask['do'])) {
                    $asked = time();
                }
                if ($ask['sign'] !== $sign && time() - $read_config > 5) {
                    $read_config = time();
                    $config = messagesMqttConfig();
                    $sign = messagesMqttSign($config);
                    if ($hub && $hub->client) {
                        $hub->client->close();
                    }
                    $hub = null;
                    $again = 0;
                    if ($home) {
                        $home->close();
                    }
                    $home = messagesMqttdOn($config) ? new messagesMqttdHub($config) : null;
                }
                stream_set_timeout($guest, 3);
                if (!empty($ask['do'])) {
                    $answer = $home ? $home->answer($ask) : array('error' => 'off');
                } else {
                    $hub = $hub ?: new messagesMqttHub();
                    $answer = $hub->news((string)$ask['run'], (int)$ask['since']);
                }
                $answer = json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                for ($at = 0; $at < strlen($answer) && ($n = @fwrite($guest, substr($answer, $at, 65536))); $at += $n);
                // the files of the module are new
                if ($ask['code'] !== $code) {
                    setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'restart');
                    fclose($guest);
                    break;
                }
            }
            fclose($guest);
        }
        if ($hub && $hub->client) {
            $hub->work($config);
        }
        if ($home) {
            $home->work();
        }
        if ($hub && time() - $asked > MESSAGES_MQTT_IDLE) {
            if ($hub->client) {
                $hub->client->close();
            }
            $hub = null;
        }
        if ($hub && !$hub->client && time() >= $again) {
            $again = time() + 5;
            $hub->connect($config);
        }
    }
    if ($hub && $hub->client) {
        $hub->client->close();
    }
    if ($home) {
        $home->close();
    }
    fclose($server);
}

// The question of the page to the cycle; null - it does not work
function messagesMqttNews($config, $run, $since, $more = array())
{
    $door = explode(':', (string)getGlobal(MESSAGES_MQTT_CYCLE . 'Door'));
    $socket = count($door) == 2 && $door[0] > 0 ? @stream_socket_client('tcp://127.0.0.1:' . (int)$door[0], $code, $text, 1) : false;
    if (!$socket) {
        messagesMqttStart();
        return null;
    }
    stream_set_timeout($socket, 3);
    fwrite($socket, json_encode(array('secret' => $door[1], 'run' => (string)$run, 'since' => (int)$since, 'sign' => messagesMqttSign($config), 'code' => messagesMqttCode()) + $more) . "\n");
    $answer = stream_get_contents($socket);
    $meta = stream_get_meta_data($socket);
    fclose($socket);
    if ($answer == '' && !empty($meta['timed_out']) && !$more) {
        // it is connecting to the broker now
        return array('ok' => 1, 'run' => (string)$run, 'seq' => (int)$since, 'more' => 0, 'on' => 0, 'error' => '', 'm' => array());
    }
    $answer = json_decode((string)$answer, true);
    if (!is_array($answer)) {
        messagesMqttStart();
        return null;
    }
    return $answer;
}

// MajorDoMo starts a cycle in half a minute after it is asked
function messagesMqttStart()
{
    if (time() - (int)getGlobal(MESSAGES_MQTT_CYCLE . 'Asked') > 120) {
        setGlobal(MESSAGES_MQTT_CYCLE . 'Asked', time());
        setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'start');
    }
}
