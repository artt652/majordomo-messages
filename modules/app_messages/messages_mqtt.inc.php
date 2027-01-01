<?php
/*
 * The MQTT broker on the "Messages" page: the tree of topics with live values, publishing, deleting of retained messages.
 * One background cycle is subscribed for all chats (messages_mqtt_hub.inc.php), or every page keeps a request of its own open while the
 * chat is on the screen, and the server is subscribed for that time.
 * The address and the password of the broker never leave the server.
 */

include_once(DIR_MODULES . 'app_messages/messages_mqtt_hub.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_mqttd.inc.php');

define('MESSAGES_MQTT_PART', 45); // seconds of one request
define('MESSAGES_MQTT_PAYLOAD', 20000); // a longer one is cut in the stream and is asked for separately

// The broker of the mqtt module (by default) or an own one; null - there is none
function messagesMqttBroker($config)
{
    $get = function ($key) use (&$config) {
        return isset($config[$key]) ? trim((string)$config[$key]) : '';
    };
    if (messagesMqttSource($config) == 'own') {
        if ($get('MESSAGES_MQTT_HOST') == '') {
            return null;
        }
        return array('host' => $get('MESSAGES_MQTT_HOST'), 'port' => (int)$get('MESSAGES_MQTT_PORT') ?: ($get('MESSAGES_MQTT_TLS') ? 8883 : 1883),
            'user' => $get('MESSAGES_MQTT_USER'), 'pass' => isset($config['MESSAGES_MQTT_PASS']) ? (string)$config['MESSAGES_MQTT_PASS'] : '',
            'tls' => (int)$get('MESSAGES_MQTT_TLS'), 'trust' => (int)$get('MESSAGES_MQTT_TRUST'), 'cert' => '');
    }
    if (!messagesMqttModule()) {
        return null;
    }
    include_once(DIR_MODULES . 'mqtt/mqtt.class.php');
    $module = new mqtt();
    $module->getConfig();
    $config = is_array($module->config) ? $module->config : array();
    $auth = (int)$get('MQTT_AUTH');
    return array('host' => $get('MQTT_HOST') != '' ? $get('MQTT_HOST') : 'localhost', 'port' => (int)$get('MQTT_PORT') ?: 1883,
        'user' => $auth ? $get('MQTT_USERNAME') : '', 'pass' => $auth && isset($config['MQTT_PASSWORD']) ? (string)$config['MQTT_PASSWORD'] : '',
        'tls' => (int)$get('MQTT_TLS_ENABLE'), 'trust' => (int)$get('MQTT_TLS_IGNORE_CERT'), 'cert' => $get('MQTT_TLS_CERTPATH'));
}

function messagesMqttModule()
{
    return is_file(DIR_MODULES . 'mqtt/mqtt.class.php');
}

function messagesMqttSource($config)
{
    return isset($config['MESSAGES_MQTT_SOURCE']) && $config['MESSAGES_MQTT_SOURCE'] == 'own' ? 'own' : 'module';
}

// Who has the chat: admins (by default), users, off
function messagesMqttAccess($config)
{
    $access = isset($config['MESSAGES_MQTT_ACCESS']) ? (string)$config['MESSAGES_MQTT_ACCESS'] : '';
    return in_array($access, array('users', 'off'), true) ? $access : 'admins';
}

// Who may publish and delete: admins (by default), users, off
function messagesMqttWrite($config)
{
    $write = isset($config['MESSAGES_MQTT_WRITE']) ? (string)$config['MESSAGES_MQTT_WRITE'] : '';
    return in_array($write, array('users', 'off'), true) ? $write : 'admins';
}

function messagesMqttAllowed($config, $user_id, $is_admin)
{
    $access = messagesMqttAccess($config);
    return $access != 'off' && ($is_admin || ($access == 'users' && $user_id))
        && (messagesMqttSource($config) == 'own' ? !empty($config['MESSAGES_MQTT_HOST']) : messagesMqttModule());
}

function messagesMqttCanWrite($config, $user_id, $is_admin)
{
    $write = messagesMqttWrite($config);
    return $write != 'off' && ($is_admin || ($write == 'users' && $user_id));
}

// Filters of the subscription, one on a line or through a comma; a wrong one is left out
function messagesMqttTopics($text)
{
    $list = array();
    foreach (preg_split('/[\r\n,]+/', (string)$text) as $topic) {
        $topic = trim($topic);
        if ($topic != '' && strlen($topic) <= 500 && preg_match('~^(?:[^+#]*|\+)(?:/(?:[^+#/]*|\+))*(?:/#)?$|^#$~', $topic) && !preg_match('~[^/]\+|\+[^/]|[^/]#~', $topic)) {
            $list[$topic] = 1;
        }
    }
    return $list ? array_slice(array_map('strval', array_keys($list)), 0, 50) : array('#');
}

function messagesMqttFilter($config)
{
    return messagesMqttTopics(isset($config['MESSAGES_MQTT_TOPICS']) ? $config['MESSAGES_MQTT_TOPICS'] : '');
}

// A topic to publish to
function messagesMqttTopic($topic)
{
    $topic = (string)$topic;
    return $topic != '' && strlen($topic) <= 1000 && $topic[0] != '$' && !preg_match('/[+#\x00]/', $topic) && preg_match('//u', $topic) ? $topic : '';
}

// MQTT 3.1.1, only what is needed here
class messagesMqttClient
{
    public $error = '';
    private $socket = null;
    private $buffer = '';
    private $id = 0;
    private $sent = 0;

    public function connect($broker)
    {
        $host = strpos($broker['host'], ':') !== false && $broker['host'][0] != '[' ? '[' . $broker['host'] . ']' : $broker['host'];
        $ssl = array('verify_peer' => !$broker['trust'], 'verify_peer_name' => !$broker['trust'], 'allow_self_signed' => (bool)$broker['trust'], 'SNI_enabled' => true,
            'peer_name' => trim($broker['host'], '[]'));
        if ($broker['cert'] != '' && is_file($broker['cert'])) {
            $ssl[strpos((string)@file_get_contents($broker['cert']), 'PRIVATE KEY') !== false ? 'local_cert' : 'cafile'] = $broker['cert'];
        }
        $this->socket = @stream_socket_client('tcp://' . $host . ':' . (int)$broker['port'], $code, $text, 5, STREAM_CLIENT_CONNECT, stream_context_create(array('ssl' => $ssl)));
        if (!$this->socket) {
            $this->error = 'connect';
            return false;
        }
        stream_set_timeout($this->socket, 5);
        if ($broker['tls'] && !@stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            $this->error = 'tls';
            return false;
        }
        $user = $broker['user'] != '';
        $flags = 2 | ($user ? 128 : 0) | ($user && $broker['pass'] != '' ? 64 : 0);
        $this->write(0x10, $this->text('MQTT') . chr(4) . chr($flags) . pack('n', 60) . $this->text('mjdmsg' . substr(md5(uniqid('', true) . mt_rand()), 0, 16))
            . ($user ? $this->text($broker['user']) : '') . ($flags & 64 ? $this->text($broker['pass']) : ''));
        $answer = $this->wait(0x20, 5);
        if ($answer === null || strlen($answer) < 2 || ord($answer[1]) != 0) {
            $this->error = $answer === null ? 'answer' : (in_array(ord($answer[1]), array(4, 5), true) ? 'auth' : 'refused');
            return false;
        }
        return true;
    }

    public function socket()
    {
        return $this->socket;
    }

    // TLS may have decrypted data that select() does not see
    public function pending()
    {
        $meta = stream_get_meta_data($this->socket);
        return !empty($meta['unread_bytes']);
    }

    private function text($text)
    {
        return pack('n', strlen($text)) . $text;
    }

    private function write($type, $body = '')
    {
        $size = strlen($body);
        $head = chr($type);
        do {
            $byte = $size % 128;
            $size = intdiv($size, 128);
            $head .= chr($size > 0 ? $byte | 128 : $byte);
        } while ($size > 0);
        $data = $head . $body;
        while ($data != '') {
            $n = @fwrite($this->socket, $data);
            if (!$n) {
                $this->error = 'lost';
                return false;
            }
            $data = (string)substr($data, $n);
        }
        $this->sent = time();
        return true;
    }

    // One packet out of the buffer: [type with flags, body]; null - not all of it has come
    private function packet()
    {
        $size = 0;
        for ($i = 1; $i <= 4; $i++) {
            if (strlen($this->buffer) <= $i) {
                return null;
            }
            $byte = ord($this->buffer[$i]);
            $size += ($byte & 127) << (7 * ($i - 1));
            if ($byte < 128) {
                break;
            }
        }
        if (strlen($this->buffer) < $i + 1 + $size) {
            return null;
        }
        $packet = array(ord($this->buffer[0]), (string)substr($this->buffer, $i + 1, $size));
        $this->buffer = (string)substr($this->buffer, $i + 1 + $size);
        return $packet;
    }

    // What has come within the time; false - the connection is lost
    public function read($seconds)
    {
        $list = array();
        if (!$this->pending()) {
            $read = array($this->socket);
            $none = null;
            if (!@stream_select($read, $none, $none, (int)$seconds, (int)(($seconds - (int)$seconds) * 1000000))) {
                if (time() - $this->sent > 25 && !$this->write(0xC0)) {
                    return false;
                }
                return $list;
            }
        }
        $data = @fread($this->socket, 65536);
        if ($data === '' || $data === false) {
            if (feof($this->socket)) {
                $this->error = 'lost';
                return false;
            }
            return $list;
        }
        $this->buffer .= $data;
        if (time() - $this->sent > 25 && !$this->write(0xC0)) {
            return false;
        }
        while ($packet = $this->packet()) {
            $list[] = $packet;
        }
        return $list;
    }

    private function wait($type, $seconds)
    {
        $until = microtime(true) + $seconds;
        while (($left = $until - microtime(true)) > 0) {
            $list = $this->read($left);
            if ($list === false) {
                return null;
            }
            foreach ($list as $packet) {
                if (($packet[0] & 0xF0) == $type) {
                    return $packet[1];
                }
            }
        }
        return null;
    }

    public function subscribe($filters)
    {
        foreach ($filters as $filter) {
            $this->write(0x82, pack('n', ++$this->id) . $this->text($filter) . chr(0));
        }
        return $this->error == '';
    }

    // [topic, payload, retained]
    public function message($packet)
    {
        if (($packet[0] & 0xF0) != 0x30 || strlen($packet[1]) < 2) {
            return null;
        }
        $size = unpack('n', $packet[1])[1];
        $qos = ($packet[0] >> 1) & 3;
        return array(substr($packet[1], 2, $size), (string)substr($packet[1], 2 + $size + ($qos ? 2 : 0)), $packet[0] & 1);
    }

    public function publish($topic, $payload, $qos, $retain)
    {
        $id = pack('n', ++$this->id);
        if (!$this->write(0x30 | ($qos << 1) | ($retain ? 1 : 0), $this->text($topic) . ($qos ? $id : '') . $payload)) {
            return false;
        }
        if ($qos == 1) {
            return $this->wait(0x40, 5) !== null;
        }
        if ($qos == 2) {
            return $this->wait(0x50, 5) !== null && $this->write(0x62, $id) && $this->wait(0x70, 5) !== null;
        }
        return true;
    }

    // The answer to a ping comes after everything sent before it has been taken; a broker that forbids a topic may just drop the connection
    public function done()
    {
        return $this->write(0xC0) && $this->wait(0xD0, 5) !== null;
    }

    public function close()
    {
        if ($this->socket) {
            if ($this->error == '') {
                $this->write(0xE0);
            }
            @fclose($this->socket);
            $this->socket = null;
        }
    }
}

// For the page: [topic, payload, retained, how many of them, length, binary, ms before the piece was sent, cut]
function messagesMqttRow($message, $count, $limit = MESSAGES_MQTT_PAYLOAD)
{
    list($topic, $payload, $retain) = $message;
    $length = strlen($payload);
    // a binary payload goes as hex
    $binary = $length && !preg_match('//u', $payload);
    if ($binary) {
        $payload = bin2hex(substr($payload, 0, 256));
    } elseif ($length > $limit) {
        $payload = substr($payload, 0, $limit);
        while ($payload != '' && !preg_match('//u', $payload)) {
            $payload = substr($payload, 0, -1);
        }
    }
    return array($topic, $payload, $retain, $count, $length, $binary ? 1 : 0, 0, !$binary && $length > $limit ? 1 : 0);
}

// Lines of JSON that go to the page at once. $pad - the web server keeps small pieces to itself: every piece is made big
function messagesMqttSay($pad)
{
    ignore_user_abort(false);
    @ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Encoding: none');
        header('Cache-Control: no-store');
        header('X-Accel-Buffering: no');
    }
    return function ($data) use ($pad) {
        $line = $data === null ? '' : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        echo $pad ? str_pad($line, 66000) : $line, "\n";
        flush();
    };
}

// The page looks whether the second line comes later than the first: some web servers give only the whole answer
function messagesMqttProbe($pad)
{
    $say = messagesMqttSay($pad);
    $say(array('on' => 1));
    usleep(1500000);
    $say(array('end' => 1));
}

/**
 * Everything from the broker until the time is over or the page has gone:
 * {on: time}, {m: [rows], s: time of sending}, {error}, {end: time}; empty lines show that the connection is alive.
 * $live - without what the broker keeps: the page has it
 */
function messagesMqttStream($config, $pad, $seconds, $live)
{
    @set_time_limit($seconds + 30);
    $said = 0;
    $line = messagesMqttSay($pad);
    $say = function ($data) use (&$said, $line) {
        $line($data);
        $said = time();
    };
    $broker = messagesMqttBroker($config);
    $client = new messagesMqttClient();
    if (!$broker || !$client->connect($broker)) {
        $say(array('error' => $broker ? $client->error : 'none'));
        $client->close();
        return;
    }
    // some brokers do not let everybody read $SYS
    $client->subscribe(array_merge(messagesMqttFilter($config), array('$SYS/#')));
    $say(array('on' => microtime(true)));
    $until = microtime(true) + $seconds;
    $piece = function ($rows) {
        $now = microtime(true);
        foreach ($rows as &$row) {
            $row[6] = (int)(($now - $row[6]) * 1000);
        }
        return array_values($rows);
    };
    $rows = $counts = array();
    $size = 0;
    $first = 0;
    $part = $seconds < 10 ? 0.1 : ($pad ? 1 : 0.3);
    while (microtime(true) < $until && !connection_aborted()) {
        $list = $client->read(min($part, 0.25));
        if ($list === false) {
            break;
        }
        foreach ($list as $packet) {
            if ($packet[0] == 0x90 && ord(substr($packet[1], 2, 1)) >= 128 && unpack('n', $packet[1])[1] <= count(messagesMqttFilter($config))) {
                $say(array('error' => 'filter'));
            }
            $message = $client->message($packet);
            // the name of a topic is always a text
            if (!$message || ($live && $message[2]) || !preg_match('//u', $message[0])) {
                continue;
            }
            // a topic that changes too often: the last one of the piece and how many there were
            $count = $counts[$message[0]] = isset($counts[$message[0]]) ? $counts[$message[0]] + 1 : 1;
            $key = $message[0] . "\n" . min($count, 20);
            $rows[$key] = messagesMqttRow($message, isset($rows[$key]) ? $rows[$key][3] + 1 : 1);
            $rows[$key][6] = microtime(true);
            $size += min($rows[$key][4], MESSAGES_MQTT_PAYLOAD) + 60;
            $first = $first ?: microtime(true);
        }
        if ($rows && ($size > 200000 || microtime(true) - $first >= $part)) {
            $say(array('m' => $piece($rows), 's' => microtime(true)));
            $rows = $counts = array();
            $size = $first = 0;
        } elseif (time() - $said >= 5) {
            $say(null);
        }
    }
    if ($rows) {
        $say(array('m' => $piece($rows), 's' => microtime(true)));
    }
    $say($client->error != '' ? array('error' => $client->error) : array('end' => microtime(true)));
    $client->close();
}

// The whole retained payload of one topic; null - there is none
function messagesMqttGet($config, $topic)
{
    $broker = messagesMqttBroker($config);
    $client = new messagesMqttClient();
    $found = null;
    if ($broker && $client->connect($broker) && $client->subscribe(array($topic))) {
        $until = microtime(true) + 4;
        while (!$found && ($left = $until - microtime(true)) > 0 && ($list = $client->read($left)) !== false) {
            foreach ($list as $packet) {
                $found = $found ?: $client->message($packet);
            }
        }
    }
    $client->close();
    return $found ? messagesMqttRow($found, 1, 1000000) : null;
}

// '' or the error. An empty retained message deletes the one that the broker keeps
function messagesMqttPublish($config, $topics, $payload, $qos, $retain)
{
    $broker = messagesMqttBroker($config);
    if (!$broker) {
        return 'none';
    }
    $client = new messagesMqttClient();
    if ($client->connect($broker)) {
        foreach ($topics as $topic) {
            if (!$client->publish($topic, $payload, $qos, $retain)) {
                $client->error = $client->error ?: 'answer';
                break;
            }
        }
        if ($client->error == '' && !$client->done()) {
            $client->error = $client->error ?: 'answer';
        }
    }
    $error = $client->error;
    $client->close();
    return $error;
}

// Topics that the mqtt module links to properties of objects: {topic: [object.property, …]}
function messagesMqttLinks()
{
    $links = array();
    if (!messagesMqttModule() || !SQLSelectOne("SHOW TABLES LIKE 'mqtt'")) {
        return $links;
    }
    foreach (SQLSelect("SELECT PATH, PATH_WRITE, LINKED_OBJECT, LINKED_PROPERTY, LINKED_METHOD FROM mqtt WHERE LINKED_OBJECT!='' ORDER BY ID LIMIT 5000") as $row) {
        $to = $row['LINKED_OBJECT'] . '.' . ($row['LINKED_PROPERTY'] != '' ? $row['LINKED_PROPERTY'] : $row['LINKED_METHOD']);
        foreach (array_unique(array_filter(array($row['PATH'], $row['PATH_WRITE']))) as $topic) {
            if (!isset($links[$topic]) || !in_array($to, $links[$topic], true)) {
                $links[$topic][] = $to;
            }
        }
    }
    return $links;
}
