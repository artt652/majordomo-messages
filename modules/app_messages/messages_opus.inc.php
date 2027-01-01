<?php
/*
 * Voice of a browser (Opus in WebM) as OGG: Telegram plays only it as a voice message. The sound is not recoded, only
 * the packets are moved to another container, so ffmpeg is not needed.
 */

// Number of EBML at $at: array(value, length in bytes); an id keeps its marker bits; an unknown size is -1
function messagesEbmlNumber($data, $at, $id)
{
    $first = isset($data[$at]) ? ord($data[$at]) : 0;
    $length = 1;
    while ($length <= 8 && !($first & (0x80 >> ($length - 1)))) {
        $length++;
    }
    if ($length > ($id ? 4 : 8) || $at + $length > strlen($data)) {
        return array(0, 0);
    }
    $value = $id ? $first : $first & (0xFF >> $length);
    $unknown = $value == (0xFF >> $length);
    for ($i = 1; $i < $length; $i++) {
        $byte = ord($data[$at + $i]);
        $value = $value * 256 + $byte;
        $unknown = $unknown && $byte == 0xFF;
    }
    return array(!$id && $unknown ? -1 : $value, $length);
}

// Head of Opus and its packets: array(head, packets), an empty array - it is something else
function messagesWebmOpus($data)
{
    $head = '';
    $codec = '';
    $packets = array();
    $at = 0;
    $end = strlen($data);
    if (substr($data, 0, 4) != "\x1A\x45\xDF\xA3") {
        return array();
    }
    while ($at < $end) {
        list($id, $length) = messagesEbmlNumber($data, $at, true);
        $at += $length;
        list($size, $more) = $length ? messagesEbmlNumber($data, $at, false) : array(0, 0);
        if (!$more) {
            break;
        }
        $at += $more;
        // Segment, Tracks, TrackEntry, Cluster, BlockGroup: what is inside goes next
        if (in_array($id, array(0x18538067, 0x1654AE6B, 0xAE, 0x1F43B675, 0xA0), true)) {
            continue;
        }
        if ($size < 0 || $at + $size > $end) {
            break; // the record was cut
        }
        if ($id == 0x86) {
            if ($codec != '') {
                return array(); // two tracks
            }
            $codec = rtrim(substr($data, $at, $size), "\0");
        } elseif ($id == 0x63A2) {
            $head = substr($data, $at, $size);
        } elseif ($id == 0xA3 || $id == 0xA1) {
            list(, $track) = messagesEbmlNumber($data, $at, false);
            if (!$track || $size < $track + 4 || (ord($data[$at + $track + 2]) & 0x06)) {
                return array(); // several packets in a block: browsers do not write so
            }
            $packets[] = substr($data, $at + $track + 3, $size - $track - 3);
        }
        $at += $size;
    }
    return $codec == 'A_OPUS' && substr($head, 0, 8) == 'OpusHead' && strlen($head) >= 19 && count($packets) ? array($head, $packets) : array();
}

// Length of an Opus packet in samples of 48 kHz (RFC 6716, 3.1)
function messagesOpusSamples($packet)
{
    $toc = ord($packet[0]);
    $config = $toc >> 3;
    if ($config < 12) {
        $frame = array(480, 960, 1920, 2880);
        $frame = $frame[$config & 3];
    } elseif ($config < 16) {
        $frame = $config & 1 ? 960 : 480;
    } else {
        $frame = 120 << ($config & 3);
    }
    $code = $toc & 3;
    return $frame * ($code == 0 ? 1 : ($code < 3 ? 2 : (strlen($packet) > 1 ? ord($packet[1]) & 63 : 0)));
}

// A page of OGG with whole packets
function messagesOggPage($packets, $flags, $samples, $serial, $number)
{
    static $table = null;
    if ($table === null) {
        $table = array();
        for ($i = 0; $i < 256; $i++) {
            $r = $i << 24;
            for ($j = 0; $j < 8; $j++) {
                $r = ($r & 0x80000000 ? ($r << 1) ^ 0x04C11DB7 : $r << 1) & 0xFFFFFFFF;
            }
            $table[$i] = $r;
        }
    }
    $laces = '';
    foreach ($packets as $packet) {
        $laces .= str_repeat("\xFF", (int)(strlen($packet) / 255)) . chr(strlen($packet) % 255);
    }
    $start = 'OggS' . "\0" . chr($flags) . pack('VV', $samples & 0xFFFFFFFF, 0) . pack('VV', $serial, $number);
    $rest = chr(strlen($laces)) . $laces . implode('', $packets);
    $crc = 0;
    foreach (array($start . "\0\0\0\0", $rest) as $part) {
        for ($i = 0, $n = strlen($part); $i < $n; $i++) {
            $crc = (($crc << 8) & 0xFFFFFFFF) ^ $table[(($crc >> 24) & 0xFF) ^ ord($part[$i])];
        }
    }
    return $start . pack('V', $crc) . $rest;
}

// Write $ogg from $webm; seconds of the sound, 0 - could not
function messagesOpusOgg($webm, $ogg)
{
    // positions of OGG need integers of 64 bits
    $opus = PHP_INT_SIZE >= 8 && (int)@filesize($webm) < 32 * 1024 * 1024 ? messagesWebmOpus((string)@file_get_contents($webm)) : array();
    if (!$opus) {
        return 0;
    }
    list($head, $packets) = $opus;
    $serial = mt_rand(1, 0x7FFFFFFF);
    $name = 'MajorDoMo';
    $result = messagesOggPage(array($head), 2, 0, $serial, 0)
        . messagesOggPage(array('OpusTags' . pack('V', strlen($name)) . $name . pack('V', 0)), 0, 0, $serial, 1);
    $page = array();
    $laces = $samples = $length = 0;
    $number = 2;
    foreach ($packets as $packet) {
        if ($packet === '') {
            continue;
        }
        $need = (int)(strlen($packet) / 255) + 1;
        if ($need > 255) {
            return 0;
        }
        // a page is about a second
        if (count($page) && ($laces + $need > 255 || $length >= 48000)) {
            $result .= messagesOggPage($page, 0, $samples, $serial, $number++);
            $page = array();
            $laces = $length = 0;
        }
        $page[] = $packet;
        $laces += $need;
        $length += messagesOpusSamples($packet);
        $samples += messagesOpusSamples($packet);
    }
    if (!count($page)) {
        return 0;
    }
    $result .= messagesOggPage($page, 4, $samples, $serial, $number);
    return @file_put_contents($ogg, $result) === strlen($result) ? max(1, (int)round($samples / 48000)) : 0;
}
