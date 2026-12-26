<?php
// The "Network devices" chat of the Android app: what the phone cannot do itself. Android hides MAC addresses of other
// devices, the server sees them in its ARP table; a magic packet from the server works when the phone is not at home.

function messagesNetPrivate($ip)
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
        && preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.)/', $ip);
}

function messagesNetMac($mac)
{
    $parts = preg_split('/[:-]/', strtoupper(trim($mac)));
    if (count($parts) != 6 || count(preg_grep('/^[0-9A-F]{1,2}$/', $parts)) != 6) {
        return '';
    }
    $mac = implode(':', array_map(function ($part) {
        return str_pad($part, 2, '0', STR_PAD_LEFT);
    }, $parts));
    return ($mac == '00:00:00:00:00:00' || $mac == 'FF:FF:FF:FF:FF:FF') ? '' : $mac;
}

// $text - /proc/net/arp, "ip neigh" or "arp -a": ip => mac
function messagesNetParse($text)
{
    $res = array();
    foreach (preg_split('/\r?\n/', $text) as $line) {
        if (preg_match('/(\d{1,3}(?:\.\d{1,3}){3})\b.*?\b([0-9a-f]{1,2}(?:[:-][0-9a-f]{1,2}){5})\b/i', $line, $m) && !preg_match('/\b(FAILED|INCOMPLETE)\b/i', $line)) {
            $mac = messagesNetMac($m[2]);
            if ($mac != '') {
                $res[$m[1]] = $mac;
            }
        }
    }
    return $res;
}

function messagesNetTable()
{
    $res = messagesNetParse((string)@file_get_contents('/proc/net/arp'));
    if (!count($res) && function_exists('exec')) {
        // the commands are fixed, nothing comes from the request
        foreach (DIRECTORY_SEPARATOR == '\\' ? array('arp -a') : array('ip neigh 2>/dev/null', 'arp -an 2>/dev/null') as $command) {
            $out = array();
            @exec($command, $out);
            $res = messagesNetParse(implode("\n", $out));
            if (count($res)) {
                break;
            }
        }
    }
    return $res;
}

// Own interfaces: ip => array(mac, broadcast)
function messagesNetOwn()
{
    $res = array();
    foreach (function_exists('net_get_interfaces') ? (array)@net_get_interfaces() : array() as $name => $face) {
        foreach (isset($face['unicast']) ? $face['unicast'] : array() as $row) {
            if (empty($row['address']) || empty($row['netmask']) || !messagesNetPrivate($row['address'])) {
                continue;
            }
            $mac = isset($face['mac']) ? $face['mac'] : (string)@file_get_contents('/sys/class/net/' . basename($name) . '/address');
            $res[$row['address']] = array('mac' => messagesNetMac($mac), 'broadcast' => long2ip(ip2long($row['address']) | (~ip2long($row['netmask']) & 0xFFFFFFFF)));
        }
    }
    return $res;
}

// $ips - addresses found by the phone. "you" - how the server sees the phone: the page trusts the table only if both are in one network
function messagesNetArp($ips)
{
    $you = isset($_SERVER['REMOTE_ADDR']) ? preg_replace('/^::ffff:/i', '', $_SERVER['REMOTE_ADDR']) : '';
    $ips = array_slice(array_unique(array_filter(array_merge(explode(',', $ips), array($you)), 'messagesNetPrivate')), 0, 1024);
    // an empty packet makes the system find out the MAC address
    foreach ($ips as $ip) {
        $socket = @stream_socket_client('udp://' . $ip . ':9', $code, $error, 1);
        if ($socket) {
            @fwrite($socket, "\0");
            fclose($socket);
        }
    }
    usleep(1200000);
    $list = array_intersect_key(messagesNetTable(), array_flip($ips));
    foreach (messagesNetOwn() as $ip => $own) {
        if (in_array($ip, $ips, true) && $own['mac'] != '') {
            $list[$ip] = $own['mac'];
        }
    }
    return array('you' => $you, 'list' => (object)$list);
}

function messagesNetWake($mac)
{
    $mac = messagesNetMac($mac);
    if ($mac == '') {
        return false;
    }
    $packet = str_repeat(chr(255), 6) . str_repeat(pack('H*', str_replace(':', '', $mac)), 16);
    $to = array_unique(array_merge(array('255.255.255.255'), array_column(messagesNetOwn(), 'broadcast')));
    $sent = false;
    foreach ($to as $address) {
        if (function_exists('socket_create')) {
            $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
            if ($socket && @socket_set_option($socket, SOL_SOCKET, SO_BROADCAST, 1)) {
                $sent = (bool)@socket_sendto($socket, $packet, strlen($packet), 0, $address, 9) || $sent;
            }
        } else {
            $context = stream_context_create(array('socket' => array('so_broadcast' => true)));
            $socket = @stream_socket_client('udp://' . $address . ':9', $code, $error, 1, STREAM_CLIENT_CONNECT, $context);
            $sent = ($socket && @fwrite($socket, $packet)) || $sent;
        }
    }
    return $sent;
}
