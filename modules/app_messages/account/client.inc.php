<?php
/*
 * The Telegram account itself (MadelineProto): login, updates, sending. Used only by scripts/cycle_app_messages_account.php.
 * To the rest of the module it looks like the Bot API: messagesCall() and messagesDownload() take its calls, incoming updates
 * are passed on in its format (see messages_account.inc.php).
 */

class messagesAccountClient
{
    /** @var \danog\MadelineProto\API|object */
    private $api;

    /** Media of the latest messages: id => message */
    private $files = array();

    function __construct($api)
    {
        $this->api = $api;
    }

    static function open($config, $dir)
    {
        $settings = new \danog\MadelineProto\Settings;
        $settings->getAppInfo()->setApiId((int)$config['api_id'])->setApiHash($config['api_hash'])->setDeviceModel('MajorDoMo')->setShowPrompt(false);
        $settings->getLogger()->setType(\danog\MadelineProto\Logger::FILE_LOGGER)->setExtra($dir . '/telegram.log')
            ->setLevel(\danog\MadelineProto\Logger::LEVEL_WARNING)->setMaxSize(2 * 1024 * 1024);
        $settings->getRpc()->setFloodTimeout(5); // longer pauses are kept by the queue
        $settings->getFiles()->setResumeInterruptedCalls(false); // the queue repeats by itself
        $connection = $settings->getConnection();
        if ($config['ip'] == '4') {
            $connection->setIpv6(false);
        }
        $mtproxy = messagesAccountMtproxy($config['mtproxy']);
        if (count($mtproxy)) {
            $connection->addProxy(\danog\MadelineProto\Stream\MTProtoTransport\ObfuscatedStream::class, $mtproxy);
        } elseif ($config['proxy_type'] != '' && $config['proxy'] != '') {
            list($address, $port) = explode(':', $config['proxy']);
            $extra = array('address' => $address, 'port' => (int)$port);
            if ($config['proxy_auth'] != '') {
                $auth = explode(':', $config['proxy_auth'], 2);
                $extra += array('username' => $auth[0], 'password' => isset($auth[1]) ? $auth[1] : '');
            }
            $connection->addProxy(($config['proxy_type'] == 'http') ? \danog\MadelineProto\Stream\Proxy\HttpProxy::class
                : \danog\MadelineProto\Stream\Proxy\SocksProxy::class, $extra);
        }
        // one process: without it the library starts a server of its own and talks to it
        $_GET['MadelineSelfRestart'] = 1;
        return new self(new \danog\MadelineProto\API($dir . '/session.madeline', $settings));
    }

    // --- Login ---

    /** 'connected', 'phone', 'code', 'password', 'signup' */
    function state()
    {
        $states = array(1 => 'code', -1 => 'signup', 2 => 'password', 3 => 'connected'); // constants of API
        $state = $this->api->getAuthorization();
        return isset($states[$state]) ? $states[$state] : 'phone';
    }

    function login($action, $value)
    {
        if ($action == 'phone') {
            $this->api->phoneLogin($value);
        } elseif ($action == 'code') {
            $this->api->completePhoneLogin(preg_replace('/\D/', '', $value));
        } elseif ($action == 'password') {
            $this->api->complete2faLogin($value);
        }
    }

    function hint()
    {
        return (string)$this->api->getHint();
    }

    function me()
    {
        $me = $this->api->getSelf();
        return array('name' => trim((isset($me['first_name']) ? $me['first_name'] : '') . ' ' . (isset($me['last_name']) ? $me['last_name'] : '')),
            'username' => isset($me['username']) ? $me['username'] : (isset($me['usernames'][0]['username']) ? $me['usernames'][0]['username'] : ''),
            'phone' => isset($me['phone']) ? $me['phone'] : '', 'bot' => !empty($me['bot']));
    }

    /** Does Telegram answer */
    function ping()
    {
        try {
            $this->api->help->getNearestDc(array('cancellation' => $this->limit(20)));
        } catch (Throwable $e) {
            $res = $this->failed($e);
            return $res['error_code'] != 0; // a refusal is an answer too
        }
        return true;
    }

    private function limit($seconds)
    {
        return new \Amp\TimeoutCancellation($seconds);
    }

    function logout()
    {
        $this->api->logout();
    }

    // --- Updates ---

    /** Wait up to a second and handle what has come */
    function poll()
    {
        static $offset = 0;
        foreach ($this->api->getUpdates(array('offset' => $offset, 'limit' => 50, 'timeout' => 1.0)) as $row) {
            $offset = $row['update_id'] + 1;
            try {
                $this->update($row['update']);
            } catch (Throwable $e) {
                DebMes('Telegram account: update failed: ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine(), 'app_messages');
            }
        }
    }

    function update($update)
    {
        switch (isset($update['_']) ? $update['_'] : '') {
            case 'updateNewMessage':
                $this->message($update['message']);
                break;
            case 'updateReadHistoryOutbox':
                $chat_id = $this->api->getId($update['peer']);
                if ($chat_id > 0) {
                    messagesAccountReadBy($chat_id, (int)$update['max_id']);
                }
                break;
            case 'updateMessageReactions':
                $this->reactions($update);
                break;
        }
    }

    /** Only private messages of linked users; everything else in the account is left alone */
    private function message($m)
    {
        if (!isset($m['_']) || $m['_'] != 'message' || !empty($m['out'])) {
            return;
        }
        $chat_id = $this->api->getId($m['peer_id']);
        $text = isset($m['message']) ? (string)$m['message'] : '';
        if ($chat_id <= 0 || !messagesAccountOwns($chat_id, $text)) {
            return;
        }
        $chat = array('id' => $chat_id, 'type' => 'private');
        $message = array('message_id' => (int)$m['id'], 'chat' => $chat, 'from' => array('id' => $chat_id), 'text' => $text);
        if (!empty($m['reply_to']['reply_to_msg_id'])) {
            $message['reply_to_message'] = array('message_id' => (int)$m['reply_to']['reply_to_msg_id'], 'chat' => $chat);
        }
        if (strpos($text, '/start') === 0) {
            $info = $this->api->getInfo($chat_id);
            $user = isset($info['User']) ? $info['User'] : array();
            foreach (array('first_name', 'last_name', 'username') as $k) {
                if (!empty($user[$k])) {
                    $message['from'][$k] = $user[$k];
                }
            }
        }
        messagesAccountUpdate(array('message' => $message + $this->media($m)));
    }

    private function media($m)
    {
        $media = isset($m['media']) && is_array($m['media']) ? $m['media'] : array();
        $type = isset($media['_']) ? $media['_'] : '';
        if (in_array($type, array('messageMediaGeo', 'messageMediaGeoLive', 'messageMediaVenue'), true) && isset($media['geo']['lat'])) {
            return array('location' => array('latitude' => $media['geo']['lat'], 'longitude' => $media['geo']['long']));
        }
        if ($type == 'messageMediaPhoto' && isset($media['photo'])) {
            return array('photo' => array(array('file_id' => $this->remember($m))));
        }
        if ($type != 'messageMediaDocument' || !isset($media['document']['attributes'])) {
            return array();
        }
        $document = $media['document'];
        $item = array('file_id' => $this->remember($m), 'file_size' => isset($document['size']) ? (int)$document['size'] : 0);
        $kind = 'document';
        foreach ($document['attributes'] as $a) {
            switch ($a['_']) {
                case 'documentAttributeFilename':
                    $item['file_name'] = $a['file_name'];
                    break;
                case 'documentAttributeAudio':
                    $kind = !empty($a['voice']) ? 'voice' : 'audio';
                    $item['duration'] = isset($a['duration']) ? $a['duration'] : 0;
                    break;
                case 'documentAttributeVideo':
                    if ($kind != 'sticker') {
                        $kind = !empty($a['round_message']) ? 'video_note' : 'video';
                    }
                    $item['duration'] = isset($a['duration']) ? $a['duration'] : 0;
                    break;
                case 'documentAttributeSticker':
                    $kind = 'sticker';
                    $item['emoji'] = isset($a['alt']) ? $a['alt'] : '';
                    break;
            }
        }
        if ($kind == 'sticker') {
            // the same sticker in the bot has another identifier, so a set may get a second copy of the picture
            $item['file_unique_id'] = 'tg' . preg_replace('/\D/', '', (string)$document['id']);
            $mime = isset($document['mime_type']) ? $document['mime_type'] : '';
            if ($mime != 'image/webp') {
                $item['is_animated'] = true;
                $item['thumbnail'] = array('file_id' => $this->remember($m, 'thumb'));
            }
        }
        return array($kind => $item);
    }

    private function reactions($update)
    {
        $chat_id = $this->api->getId($update['peer']);
        if ($chat_id <= 0 || !empty($update['reactions']['min']) || !messagesAccountOwns($chat_id)) {
            return;
        }
        $new = array();
        foreach (isset($update['reactions']['recent_reactions']) ? $update['reactions']['recent_reactions'] : array() as $r) {
            // the list has our own reaction as well
            if ($this->api->getId($r['peer_id']) == $chat_id) {
                $new[] = ($r['reaction']['_'] == 'reactionEmoji') ? array('type' => 'emoji', 'emoji' => $r['reaction']['emoticon']) : array('type' => 'custom_emoji');
            }
        }
        messagesAccountUpdate(array('message_reaction' => array('chat' => array('id' => $chat_id, 'type' => 'private'),
            'message_id' => (int)$update['msg_id'], 'new_reaction' => $new)));
    }

    private function remember($m, $part = '')
    {
        $id = $part . (int)$m['id'];
        $this->files[$id] = $m;
        if (count($this->files) > 50) {
            $this->files = array_slice($this->files, -50, null, true);
        }
        return $id;
    }

    // --- Calls of "Messages" ---

    private function answer($ok, $result, $code = 0, $text = '', $wait = 0)
    {
        return array('ok' => $ok, 'result' => $result, 'error_code' => $code, 'description' => $text, 'retry_after' => $wait);
    }

    function messagesCall($method, array $p)
    {
        if ($method == 'getFile') {
            return $this->fileInfo($p['file_id']);
        }
        try {
            // without a limit the library waits for the connection and sends much later, when the bot has already done it
            $common = array('peer' => isset($p['chat_id']) ? (int)$p['chat_id'] : 0, 'cancellation' => $this->limit(60));
            switch ($method) {
                case 'sendMessage':
                    return $this->sent($this->api->messages->sendMessage($common + $this->text($p, 'text') + $this->options($p)));
                case 'sendPhoto':
                case 'sendAudio':
                case 'sendVoice':
                case 'sendVideo':
                case 'sendDocument':
                case 'sendSticker':
                    $kind = strtolower(substr($method, 4));
                    $media = $this->upload($kind, $p[$kind], $p);
                    $size = is_object($p[$kind]) ? (int)@filesize($p[$kind]->getFilename()) : 0;
                    $common['cancellation'] = $this->limit(messagesTelegramTimeout($size));
                    if (!count($media)) {
                        return $this->answer(false, null, 400, 'file_id of the bot'); // the caller repeats with the file
                    }
                    return $this->sent($this->api->messages->sendMedia($common + array('media' => $media) + $this->text($p, 'caption') + $this->options($p)));
                case 'setMessageReaction':
                    $this->api->messages->sendReaction($common + array('msg_id' => (int)$p['message_id'], 'reaction' => array_map(function ($r) {
                        return array('_' => 'reactionEmoji', 'emoticon' => $r['emoji']);
                    }, $p['reaction'])));
                    break;
                case 'deleteMessage':
                case 'deleteMessages':
                    $this->api->messages->deleteMessages(array('revoke' => true, 'id' => isset($p['message_ids']) ? $p['message_ids'] : array((int)$p['message_id'])));
                    break;
                case 'readMessages':
                    $this->api->messages->readHistory($common + array('max_id' => (int)$p['message_id']));
                    break;
                default:
                    return $this->answer(false, null, 400, $method . ' is for bots');
            }
        } catch (Throwable $e) {
            $res = $this->failed($e);
            messagesAccountHealth($res['error_code'] != 0);
            return $res;
        }
        messagesAccountHealth(true);
        return $this->answer(true, array());
    }

    private function sent($updates)
    {
        messagesAccountHealth(true);
        return $this->answer(true, array('message_id' => (int)$this->api->extractMessageId($updates)));
    }

    private function text($p, $key)
    {
        $text = isset($p[$key]) ? (string)$p[$key] : '';
        return array('message' => empty($p['parse_mode']) ? htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8') : $text, 'parse_mode' => 'HTML');
    }

    private function options($p)
    {
        $options = !empty($p['disable_notification']) ? array('silent' => true) : array();
        if (!empty($p['reply_to_message_id'])) {
            $options['reply_to'] = array('_' => 'inputReplyToMessage', 'reply_to_msg_id' => (int)$p['reply_to_message_id']);
        }
        return $options;
    }

    /** InputMedia for a file (CURLFile) or a link; array() - neither */
    private function upload($kind, $file, $p)
    {
        if (!is_object($file)) {
            if ($kind == 'sticker' || !preg_match('#^https?://#i', $file)) {
                return array();
            }
            return array('_' => ($kind == 'photo') ? 'inputMediaPhotoExternal' : 'inputMediaDocumentExternal', 'url' => $file);
        }
        $path = $file->getFilename();
        $name = ($file->getPostFilename() != '') ? $file->getPostFilename() : basename($path);
        // the library does not take paths as strings
        $input = class_exists('danog\\MadelineProto\\LocalFile') ? new \danog\MadelineProto\LocalFile($path) : $path;
        if ($kind == 'photo') {
            return array('_' => 'inputMediaUploadedPhoto', 'file' => $input);
        }
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($path) : '';
        $attributes = array(array('_' => 'documentAttributeFilename', 'file_name' => $name));
        $duration = isset($p['duration']) ? (int)$p['duration'] : 0;
        if ($kind == 'audio' || $kind == 'voice') {
            $attributes[] = array('_' => 'documentAttributeAudio', 'voice' => $kind == 'voice', 'duration' => $duration);
            $mime = ($kind == 'voice') ? 'audio/ogg' : $mime;
        } elseif ($kind == 'video') {
            $attributes[] = array('_' => 'documentAttributeVideo', 'supports_streaming' => true, 'duration' => $duration, 'w' => 0, 'h' => 0);
            $mime = 'video/mp4';
        } elseif ($kind == 'sticker') {
            $attributes[] = array('_' => 'documentAttributeSticker', 'alt' => '', 'stickerset' => array('_' => 'inputStickerSetEmpty'));
        }
        return array('_' => 'inputMediaUploadedDocument', 'file' => $input, 'mime_type' => ($mime != '') ? $mime : 'application/octet-stream',
            'attributes' => $attributes, 'force_file' => $kind == 'document');
    }

    /** An exception as an answer of the Bot API: 429 - wait, 403 - the user is unreachable, 0 - no connection, 400 - repeating is useless */
    private function failed($e)
    {
        $text = $e->getMessage();
        if (method_exists($e, 'getWaitTimeLeft')) {
            return $this->answer(false, null, 429, $text, max(1, (int)$e->getWaitTimeLeft()) + 1);
        }
        $rpc = isset($e->rpc) ? (string)$e->rpc : $text;
        if (strpos($rpc, 'PEER_FLOOD') !== false) {
            return $this->answer(false, null, 429, $rpc, 3600); // a limit of Telegram on the whole account
        }
        if (preg_match('/USER_IS_BLOCKED|YOU_BLOCKED_USER|USER_DEACTIVATED|PRIVACY_PREMIUM_REQUIRED/', $rpc)) {
            return $this->answer(false, null, 403, $rpc);
        }
        $network = isset($e->rpc) ? ((int)$e->getCode() >= 500 || (int)$e->getCode() == -503) : preg_match('/time[d ]*out|connect|socket|cancel/i', get_class($e) . ' ' . $text);
        return $this->answer(false, null, $network ? 0 : 400, $rpc);
    }

    private function fileInfo($id)
    {
        if (!isset($this->files[$id])) {
            return $this->answer(false, null, 400, 'file is not available');
        }
        $m = $this->files[$id];
        $ext = 'jpg';
        if (strpos($id, 'thumb') !== 0 && isset($m['media']['document'])) {
            $mime = isset($m['media']['document']['mime_type']) ? $m['media']['document']['mime_type'] : '';
            $ext = ($mime == 'image/webp') ? 'webp' : 'bin';
        } elseif (strpos($id, 'thumb') === 0 && !$this->thumb($m)) {
            return $this->answer(false, null, 400, 'no preview');
        }
        return $this->answer(true, array('file_path' => $id . '.' . $ext));
    }

    /** The largest preview of a document */
    private function thumb($m)
    {
        $best = null;
        foreach (isset($m['media']['document']['thumbs']) ? $m['media']['document']['thumbs'] : array() as $size) {
            if ($size['_'] == 'photoSize' && (!$best || $size['w'] > $best['w'])) {
                $best = $size;
            }
        }
        return $best;
    }

    function messagesDownload($id, $path)
    {
        if (!isset($this->files[$id])) {
            return false;
        }
        $m = $this->files[$id];
        try {
            if (strpos($id, 'thumb') === 0) {
                $size = $this->thumb($m);
                $d = $m['media']['document'];
                $info = array('ext' => '.jpg', 'name' => $id, 'mime' => 'image/jpeg', 'size' => $size['size'], 'InputFileLocation' => array(
                    '_' => 'inputDocumentFileLocation', 'id' => $d['id'], 'access_hash' => $d['access_hash'], 'file_reference' => $d['file_reference'],
                    'dc_id' => $d['dc_id'], 'thumb_size' => $size['type']));
                $this->api->downloadToFile($info, $path);
            } else {
                $this->api->downloadToFile($m, $path);
            }
        } catch (Throwable $e) {
            DebMes('Telegram account: download: ' . $e->getMessage(), 'app_messages');
            return false;
        }
        return is_file($path);
    }
}
