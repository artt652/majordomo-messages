<?php
/**
 * «Сообщения» — приложение MajorDoMo: мессенджер терминалов и пользователей.
 *
 * Страница: /popup/app_messages.html (и /module/app_messages.html, /apps/app_messages.html), в списке приложений —
 * по файлу-признаку modules/app_messages/app. Настройки — в панели управления (вкладки «Настройки», «Терминалы»).
 *
 * Доставка на устройства — через модуль «Терминалы» (messages_terminals.inc.php): с новыми «Терминалами» (TERMINALS_API) —
 * очередь, окно с картинкой и отправителем, «доставлено» по событию TERMINAL_DELIVERED; с прежними — урезанно.
 * Камеры — модуль go2rtc (artt652/majordomo-go2rtc, messages_cameras.inc.php); нет модуля — нет чата «Камеры».
 */

include_once(DIR_MODULES . 'app_messages/messages_terminals.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_send.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_auth.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_cameras.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_music.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_charts.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_rss.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_yandex.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_tuya.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_keenetic.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_keenetic_log.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_mqtt.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_net.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_geo.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_values.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_values_devices.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_reader.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_speech.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_search.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_access.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_player.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_unread.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_app.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_push.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_pins.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_outbox.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_opus.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_telegram.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_reactions.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_stickers.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_miniapp.inc.php');
include_once(DIR_MODULES . 'app_messages/messages_account.inc.php');

// Прежнее имя функции отправки для сценариев (была в модуле «Терминалы»)
if (!function_exists('terminalsSend')) {
    function terminalsSend($to, $message, $options = array())
    {
        return messagesSend($to, $message, $options);
    }
}

class app_messages extends module
{
    // parameters of the tag [#module name="app_messages" chat width height#]
    public $chat;
    public $width;
    public $height;

    function __construct()
    {
        $this->name = 'app_messages';
        $this->title = messagesLang('MESSAGES_TITLE');
        $this->module_category = '<#LANG_SECTION_APPLICATIONS#>';
        $this->checkInstalled();
    }

    // Параметры модуля для ссылок и форм панели управления (как у остальных модулей): без этого
    // parseLinks() не передаёт в pd состояние панели (action=app_messages), и форма настроек,
    // отправленная из панели, попадает на стартовую страницу — модуль не вызывается
    function saveParams($data = 1)
    {
        return parent::saveParams(array());
    }

    function run()
    {
        messagesLoadLanguage();
        $out = array();
        if ($this->action == 'admin') {
            $this->admin($out);
        } else {
            $this->usual($out);
        }
        $out['ACTION'] = $this->action;
        $out['MODE'] = $this->mode;
        $this->data = $out;
        $p = new parser(DIR_TEMPLATES . $this->name . '/' . $this->name . '.html', $this->data, $this);
        $this->result = $p->result;
    }

    // Страница «Сообщения» (messages_page.inc.php)
    function usual(&$out)
    {
        // The page works only at its own address: on a home page, in a menu or a scene the tag shows it in a frame
        $path = (string)parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
        if (!preg_match('~/app_messages(\.html|/|$)~', $path)) {
            $this->embed($out);
            return;
        }
        if (gr('ajax') && gr('mode') == 'tg_login') {
            $result = messagesMiniAppLogin(isset($_POST['init']) ? (string)$_POST['init'] : '', gr('framed', 'int'));
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode($result);
            exit;
        }
        // the next portion of a book for a terminal: a background request of this server, RUN is known only to it
        if (gr('reader_make')) {
            messagesReaderCastMade((string)gr('reader_make'));
            exit;
        }
        // download of the speech model: started by the settings, they also ask how it goes
        if (gr('speech_make')) {
            messagesSpeechMake((string)gr('speech_make'));
            exit;
        }
        if (gr('speech_state')) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(messagesSpeechState());
            exit;
        }
        if (gr('tgapp') == '1') {
            $p = new parser(DIR_TEMPLATES . $this->name . '/miniapp.html', $out, $this);
            header('Cache-Control: no-store');
            echo $p->result;
            exit;
        }
        include DIR_MODULES . 'app_messages/messages_page.inc.php';
        $this->lookFirst();
    }

    // The script of the theme goes to the beginning of <head>, before the styles of the core with their white background.
    // <head> belongs to the core, so it is done with the finished page
    private function lookFirst()
    {
        // the core compresses the page only into an empty buffer: here it is done instead of it
        if (!@ob_start('ob_gzhandler')) {
            ob_start();
        }
        ob_start(function ($html) {
            $html = substr($html, 1);
            $from = strpos($html, '<script type="text/javascript" id="tm_look_first">');
            $to = $from === false ? false : strpos($html, '</script>', $from);
            $head = strpos($html, '<head>');
            if ($to === false || $head === false || $head > $from) {
                return $html;
            }
            $to += strlen('</script>');
            return substr($html, 0, $head + 6) . substr($html, $from, $to - $from) . substr($html, $head + 6, $from - $head - 6) . substr($html, $to);
        });
        echo ' '; // makes the buffer not empty, removed above
    }

    // Frame with the page for [#module name="app_messages"#]
    function embed(&$out)
    {
        $size = function ($value, $default) {
            $value = trim((string)$value);
            if (!preg_match('/^\d+(\.\d+)?(px|%|em|rem|vw|vh|dvh)?$/', $value)) {
                return $default;
            }
            return is_numeric($value) ? $value . 'px' : $value;
        };
        $query = array();
        if ((string)$this->chat != '') {
            $query['chat'] = (string)$this->chat;
        }
        // a home page may have a theme of its own (layouts.THEME)
        if (defined('THEME') && defined('MJ_THEME') && THEME != MJ_THEME && in_array(THEME, array('dark', 'light'), true)) {
            $query['md'] = THEME;
        }
        $out['EMBED'] = 1;
        $out['EMBED_URL'] = htmlspecialchars(ROOTHTML . 'popup/app_messages.html'
            . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''), ENT_QUOTES, 'UTF-8');
        $out['EMBED_WIDTH'] = $size($this->width, '100%');
        $out['EMBED_HEIGHT'] = $size($this->height, '600px');
    }

    // Панель управления: настройки, терминалы (ключи, отправка), камеры go2rtc
    function admin(&$out)
    {
        $this->getConfig();
        if (!messagesForwardedReady() || !messagesMusicReady() || !messagesPlayerReady() || !messagesLoginReady() || !messagesPushReady() || !messagesPinsReady() || !messagesMutesReady() || !messagesSentReady() || !messagesReactionsReady() || !messagesStickersReady() || !messagesMiniAppReady() || !messagesAccountReady()) {
            $this->dbInstall(''); // files were updated without reinstalling the module
            if (messagesTelegramEnabled() || messagesPushEnabled()) {
                setGlobal('cycle_app_messagesControl', 'restart');
            }
        }
        $h = function ($text) {
            return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
        };
        // вкладка, которую открыть после сохранения (у каждой вкладки своя форма)
        $out['TAB'] = in_array(gr('tab'), array('access', 'terminals', 'cameras', 'music', 'charts', 'rss', 'yandex', 'tuya', 'keenetic', 'mqtt', 'mqttd', 'geo', 'values', 'reader', 'speech', 'telegram', 'push'), true) ? 'tab_' . gr('tab') : '';
        $this->adminTelegram($out, $h);
        $this->adminPush($out, $h);
        $this->adminValues($out, $h);
        $this->adminAccessSave($out);
        if (gr('ws_save')) {
            $this->config['MESSAGES_WS_EXTERNAL'] = messagesWsUrl(gr('ws_external'));
            $this->config['MESSAGES_HISTORY_DAYS'] = (string)max(0, min(3650, (int)gr('history_days')));
            $this->saveConfig();
            $out['SAVED'] = 'general';
        } elseif (gr('cam_save') && gr('cam_link_minutes') !== '') {
            $this->config['MESSAGES_CAM_LINK_MINUTES'] = (string)max(1, min(1440, (int)gr('cam_link_minutes')));
            $this->saveConfig();
            $out['SAVED'] = 'cameras';
        } elseif (gr('music_save')) {
            $this->config['MESSAGES_MUSIC_ACCESS'] = messagesMusicAccess(array('MESSAGES_MUSIC_ACCESS' => gr('music_access')));
            $this->config['MESSAGES_MUSIC_FADE'] = (string)messagesMusicFade(array('MESSAGES_MUSIC_FADE' => gr('music_fade')));
            $this->saveConfig();
            $out['SAVED'] = 'music';
        } elseif (gr('charts_save')) {
            $this->config['MESSAGES_CHARTS_ACCESS'] = messagesChartsAccess(array('MESSAGES_CHARTS_ACCESS' => gr('charts_access')));
            $this->saveConfig();
            $out['SAVED'] = 'charts';
        } elseif (gr('rss_save')) {
            $this->config['MESSAGES_RSS_ACCESS'] = messagesRssAccess(array('MESSAGES_RSS_ACCESS' => gr('rss_access')));
            $this->saveConfig();
            $out['SAVED'] = 'rss';
        } elseif (gr('yandex_save')) {
            $this->config['MESSAGES_YANDEX_ACCESS'] = messagesYandexAccess(array('MESSAGES_YANDEX_ACCESS' => gr('yandex_access')));
            $this->saveConfig();
            $out['SAVED'] = 'yandex';
        } elseif (gr('tuya_save')) {
            $this->config['MESSAGES_TUYA_ACCESS'] = messagesTuyaAccess(array('MESSAGES_TUYA_ACCESS' => gr('tuya_access')));
            $this->saveConfig();
            $out['SAVED'] = 'tuya';
        } elseif (gr('keenetic_save')) {
            $this->config['MESSAGES_KEENETIC_ACCESS'] = messagesKeeneticAccess(array('MESSAGES_KEENETIC_ACCESS' => gr('keenetic_access')));
            $this->config['MESSAGES_KEENETIC_LOG'] = messagesKeeneticLogDays(array('MESSAGES_KEENETIC_LOG' => gr('keenetic_log')));
            $this->config['MESSAGES_KEENETIC_LOG_PERIOD'] = messagesKeeneticLogPeriod(array('MESSAGES_KEENETIC_LOG_PERIOD' => gr('keenetic_log_period')));
            $this->saveConfig();
            if (messagesKeeneticLogOn($this->config)) {
                messagesKeeneticLogReady();
                messagesKeeneticLogStart(true); // turned off, it exits by itself
            }
            $out['SAVED'] = 'keenetic';
        } elseif (gr('mqttd_save')) {
            $this->config['MESSAGES_MQTTD_ACCESS'] = messagesMqttdAccess(array('MESSAGES_MQTTD_ACCESS' => gr('mqttd_access')));
            $this->config['MESSAGES_MQTTD_PREFIX'] = messagesMqttdPrefix(array('MESSAGES_MQTTD_PREFIX' => gr('mqttd_prefix')));
            $this->saveConfig();
            $out['SAVED'] = 'mqttd';
            // the cycle reads the settings at the start
            if (messagesMqttCycleNeeded($this->config)) {
                setGlobal(MESSAGES_MQTT_CYCLE . 'Control', time() - (int)getGlobal(MESSAGES_MQTT_CYCLE . 'Run') > 60 ? 'start' : 'restart');
            } else {
                setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'stop');
            }
        } elseif (gr('mqtt_save')) {
            $this->config['MESSAGES_MQTT_ACCESS'] = messagesMqttAccess(array('MESSAGES_MQTT_ACCESS' => gr('mqtt_access')));
            $this->config['MESSAGES_MQTT_WRITE'] = messagesMqttWrite(array('MESSAGES_MQTT_WRITE' => gr('mqtt_write')));
            $this->config['MESSAGES_MQTT_WAY'] = messagesMqttWay(array('MESSAGES_MQTT_WAY' => gr('mqtt_way')));
            $this->config['MESSAGES_MQTT_SOURCE'] = messagesMqttSource(array('MESSAGES_MQTT_SOURCE' => gr('mqtt_source')));
            // the password belongs to the address: with a new one it is typed again
            $moved = trim((string)gr('mqtt_host')) != (isset($this->config['MESSAGES_MQTT_HOST']) ? $this->config['MESSAGES_MQTT_HOST'] : '');
            if ((isset($_POST['mqtt_pass']) && $_POST['mqtt_pass'] != '') || $moved || trim((string)gr('mqtt_user')) == '') {
                $this->config['MESSAGES_MQTT_PASS'] = isset($_POST['mqtt_pass']) ? (string)$_POST['mqtt_pass'] : '';
            }
            $this->config['MESSAGES_MQTT_HOST'] = trim((string)gr('mqtt_host'));
            $this->config['MESSAGES_MQTT_PORT'] = max(0, min(65535, gr('mqtt_port', 'int'))) ?: '';
            $this->config['MESSAGES_MQTT_USER'] = trim((string)gr('mqtt_user'));
            $this->config['MESSAGES_MQTT_TLS'] = gr('mqtt_tls', 'int') ? 1 : 0;
            $this->config['MESSAGES_MQTT_TRUST'] = gr('mqtt_trust', 'int') ? 1 : 0;
            $this->config['MESSAGES_MQTT_TOPICS'] = implode("\n", messagesMqttTopics(gr('mqtt_topics')));
            $this->saveConfig();
            $out['SAVED'] = 'mqtt';
            // it is started by the first page that needs it and learns itself about another broker
            if (!messagesMqttCycleNeeded($this->config)) {
                setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'stop');
                setGlobal(MESSAGES_MQTT_CYCLE . 'Asked', 0);
            }
            $broker = messagesMqttBroker($this->config);
            if ($broker) {
                $client = new messagesMqttClient();
                $error = $client->connect($broker) ? '' : $client->error;
                $client->close();
                $out['MQTT_CHECK'] = $error == '' ? 'ok' : 'error';
                $out['MQTT_ERROR'] = $error == '' ? '' : $h(messagesLang('MESSAGES_MQ_ERR_' . strtoupper($error)));
            }
        } elseif (gr('geo_save')) {
            $this->config['MESSAGES_GEO_ACCESS'] = messagesGeoAccess(array('MESSAGES_GEO_ACCESS' => gr('geo_access')));
            $this->config['MESSAGES_GEO_TILES'] = messagesGeoTilesClean(gr('geo_tiles'));
            $this->config['MESSAGES_GEO_ZOOM'] = messagesGeoZoom(array('MESSAGES_GEO_ZOOM' => gr('geo_zoom')));
            $this->config['MESSAGES_GEO_YANDEX_KEY'] = messagesGeoYandexKey(array('MESSAGES_GEO_YANDEX_KEY' => gr('geo_yandex_key')));
            $this->config['MESSAGES_GEO_YANDEX_LIMIT'] = messagesGeoYandexLimit(array('MESSAGES_GEO_YANDEX_LIMIT' => gr('geo_yandex_limit')));
            $this->saveConfig();
            $out['SAVED'] = 'geo';
        } elseif (gr('speech_save')) {
            if (gr('speech_install')) {
                $out['SPEECH_FAIL'] = (string)messagesSpeechInstall();
            } elseif (gr('speech_remove')) {
                messagesSpeechRemove();
            } else {
                $this->config['MESSAGES_SPEECH_ACCESS'] = messagesSpeechAccess(array('MESSAGES_SPEECH_ACCESS' => gr('speech_access')));
                $this->config['MESSAGES_SPEECH_SEND'] = gr('speech_send') ? '1' : '0';
                $this->config['MESSAGES_SPEECH_LANG'] = messagesSpeechLang(array('MESSAGES_SPEECH_LANG' => gr('speech_lang')));
                $this->saveConfig();
                $out['SAVED'] = 'speech';
            }
        } elseif (gr('reader_save')) {
            $this->config['MESSAGES_READER_ACCESS'] = messagesReaderAccess(array('MESSAGES_READER_ACCESS' => gr('reader_access')));
            $this->saveConfig();
            $out['SAVED'] = 'reader';
        }
        $user_id = gr('user_key_create', 'int');
        if ($user_id && SQLSelectOne("SELECT ID FROM users WHERE ID=" . (int)$user_id)) {
            messagesUserTokenCreate($user_id);
            $out['KEY_RECREATED'] = 1;
        }

        // терминал: ключ доступа к странице, «Только по ключу», отправка сообщения, экран устройства
        $terminal_id = gr('terminal_id', 'int');
        $terminal = $terminal_id ? SQLSelectOne("SELECT * FROM terminals WHERE ID=" . (int)$terminal_id) : array();
        if (!empty($terminal['ID'])) {
            $this->adminTerminal($terminal, $out, $h);
            return;
        }

        $out['PAGE_URL'] = ROOTHTML . 'popup/app_messages.html';
        $this->adminAccess($out, $h);
        $out['WS_EXTERNAL'] = $h(isset($this->config['MESSAGES_WS_EXTERNAL']) ? $this->config['MESSAGES_WS_EXTERNAL'] : '');
        $out['HISTORY_DAYS'] = messagesHistoryDays($this->config);
        $out['CAM_LINK_MINUTES'] = messagesCamLinkMinutes($this->config);
        $out['MUSIC_ENABLED'] = messagesMusicEnabled() ? 1 : 0;
        $out['MUSIC_ACCESS'] = messagesMusicAccess($this->config);
        $out['CHARTS_ENABLED'] = messagesChartsEnabled() ? 1 : 0;
        $out['CHARTS_DRAW'] = messagesChartsCanDraw() ? 1 : 0;
        $out['CHARTS_ACCESS'] = messagesChartsAccess($this->config);
        $out['RSS_ENABLED'] = messagesRssEnabled() ? 1 : 0;
        $out['YANDEX_ENABLED'] = messagesYandexEnabled() ? 1 : 0;
        $out['YANDEX_ACCESS'] = messagesYandexAccess($this->config);
        $out['TUYA_ENABLED'] = messagesTuyaEnabled() ? 1 : 0;
        $out['TUYA_ACCESS'] = messagesTuyaAccess($this->config);
        $out['KEENETIC_ENABLED'] = messagesKeeneticEnabled() ? 1 : 0;
        $out['KEENETIC_ACCESS'] = messagesKeeneticAccess($this->config);
        $out['KEENETIC_LOG'] = messagesKeeneticLogDays($this->config);
        $out['KEENETIC_LOG_PERIOD'] = messagesKeeneticLogPeriod($this->config);
        $out['KEENETIC_LOG_WAITS'] = $out['KEENETIC_ENABLED'] && messagesKeeneticLogOn($this->config) && (int)getGlobal(MESSAGES_KEENETIC_CYCLE . 'Run') < time() - 120 ? 1 : 0;
        $out['MQTT_MODULE'] = messagesMqttModule() ? 1 : 0;
        $out['MQTTD_ACCESS'] = messagesMqttdAccess($this->config);
        $out['MQTTD_PREFIX'] = $h(messagesMqttdPrefix($this->config));
        $out['MQTTD_BROKER'] = messagesMqttBroker($this->config) ? 1 : 0;
        $out['MQTTD_COUNT'] = messagesMqttdCount();
        $out['MQTT_WAY'] = messagesMqttWay($this->config);
        $out['MQTT_SOURCE'] = messagesMqttSource($this->config);
        $out['MQTT_ACCESS'] = messagesMqttAccess($this->config);
        $out['MQTT_WRITE'] = messagesMqttWrite($this->config);
        foreach (array('HOST', 'PORT', 'USER', 'TLS', 'TRUST') as $key) {
            $out['MQTT_' . $key] = $h(isset($this->config['MESSAGES_MQTT_' . $key]) ? $this->config['MESSAGES_MQTT_' . $key] : '');
        }
        $out['MQTT_HAS_PASS'] = !empty($this->config['MESSAGES_MQTT_PASS']) ? 1 : 0;
        $out['MQTT_TOPICS'] = $h(implode("\n", messagesMqttFilter($this->config)));
        $out['GEO_ACCESS'] = messagesGeoAccess($this->config);
        $out['GEO_MODULE'] = messagesGeoModule() ? 1 : 0;
        $out['GEO_ZOOM_' . messagesGeoZoom($this->config)] = 1;
        $out['GEO_YANDEX_KEY'] = $h(messagesGeoYandexKey($this->config));
        $out['GEO_YANDEX_LIMIT'] = messagesGeoYandexLimit($this->config);
        $out['GEO_TILES'] = $h(messagesGeoTiles($this->config) == MESSAGES_GEO_TILES ? '' : messagesGeoTiles($this->config));
        $out['RSS_ACCESS'] = messagesRssAccess($this->config);
        $speech = messagesSpeechState();
        $out['SPEECH_CAN'] = count(messagesSpeechPack()) ? 1 : 0;
        $out['SPEECH_ARCH'] = $h(php_uname('s') . ' ' . php_uname('m'));
        $out['SPEECH_READY'] = $speech['ready'];
        $out['SPEECH_LOADING'] = $speech['loading'];
        $out['SPEECH_DONE'] = $speech['done'];
        $out['SPEECH_ERROR'] = !empty($out['SPEECH_FAIL']) ? $out['SPEECH_FAIL'] : $speech['error'];
        $out['SPEECH_ACCESS'] = messagesSpeechAccess($this->config);
        $out['SPEECH_SEND'] = messagesSpeechSend($this->config);
        $out['SPEECH_LANG'] = messagesSpeechLang($this->config);
        $out['READER_ENABLED'] = messagesReaderEngines() ? 1 : 0;
        $out['READER_ENGINES'] = $h(implode(', ', array_column(messagesReaderEngines(), 'title')));
        $out['READER_ACCESS'] = messagesReaderAccess($this->config);
        $out['MUSIC_FADES'] = array();
        foreach (messagesMusicFades() as $fade) {
            $out['MUSIC_FADES'][] = array('VALUE' => $fade, 'TITLE' => $fade ? str_replace('%s', $fade, messagesLang('MESSAGES_MUSIC_FADE_SEC')) : messagesLang('MESSAGES_MUSIC_FADE_OFF'),
                'SELECTED' => $fade == messagesMusicFade($this->config) ? 1 : 0);
        }
        // unread counters: object names for scenes and scripts
        messagesUnreadUpdate();
        $out['UNREAD'] = array();
        foreach (messagesUnreadObjects() as $object) {
            $rec = SQLSelectOne("SELECT DESCRIPTION FROM objects WHERE ID=" . (int)$object['ID']);
            $out['UNREAD'][] = array('NAME' => $h($object['TITLE'] . '.' . MESSAGES_UNREAD_PROPERTY),
                'TITLE' => $h($rec['DESCRIPTION']), 'VALUE' => (int)$object['VALUE']);
        }
        $out['OLD_TERMINALS'] = messagesHasApi() ? 0 : 1;

        // терминалы: ключ каждому (создаётся при первом показе), «Только по ключу»
        $out['TERMINAL_LIST'] = array();
        foreach (SQLSelect("SELECT ID, NAME, TITLE FROM terminals ORDER BY TITLE") as $t) {
            $row = messagesTokenRow($t['ID']);
            if (empty($row['TOKEN'])) {
                messagesTokenGet($t['ID']);
                $row = messagesTokenRow($t['ID']);
            }
            $out['TERMINAL_LIST'][] = array(
                'ID' => (int)$t['ID'],
                'NAME' => $h($t['NAME']),
                'TITLE' => $h($t['TITLE']),
                'REQUIRED' => !empty($row['REQUIRED']) ? 1 : 0,
                'LAST_USED' => !empty($row['LAST_USED']) ? date('d.m.Y H:i', (int)$row['LAST_USED']) : '',
            );
        }

        // камеры — модуль go2rtc: есть ли он (ссылка на его настройки)
        $out['GO2RTC_MODULE'] = is_file(DIR_MODULES . 'go2rtc/go2rtc.class.php') ? 1 : 0;
        $out['GO2RTC_ENABLED'] = messagesGo2rtcEnabled() ? 1 : 0;

        // ключ каждому пользователю (создаётся при первом показе)
        $out['USERS'] = array();
        foreach (SQLSelect("SELECT * FROM users ORDER BY NAME") as $user) {
            $token = messagesUserTokenGet($user['ID']);
            $row = messagesUserTokenRow($user['ID']);
            $out['USERS'][] = array(
                'ID' => (int)$user['ID'],
                'TITLE' => $h($user['NAME'] != '' ? $user['NAME'] : $user['USERNAME']),
                'USERNAME' => $h($user['USERNAME']),
                'HAS_PASSWORD' => messagesUserHasPassword($user) ? 1 : 0,
                'TOKEN' => $token,
                'CREATED' => !empty($row['CREATED']) ? date('d.m.Y H:i', (int)$row['CREATED']) : '',
                'LAST_USED' => !empty($row['LAST_USED']) ? date('d.m.Y H:i', (int)$row['LAST_USED']) : '',
            );
        }
    }

    // Tab "Links": readings of the tools and the properties they go to
    function adminValues(&$out, $h)
    {
        messagesValuesReady();
        messagesValuesPeople();
        $row = gr('value_id', 'int') ? SQLSelectOne("SELECT * FROM messages_values WHERE ID=" . (int)gr('value_id', 'int')) : array();
        $action = (string)gr('values_action');
        if ($action == 'access') {
            $this->config['MESSAGES_VALUES'] = gr('values_on') == 'off' ? 'off' : 'on';
            $this->saveConfig();
            $out['SAVED'] = 'values';
        } elseif ($action == 'link' && !empty($row['ID'])) {
            $object = trim((string)gr('linked_object'));
            $property = trim((string)gr('linked_property'));
            if ($object != '' && ($property == '' || !getObject($object))) {
                $out['VALUES_ERROR'] = 1;
            } else {
                $rec = array('ID' => $row['ID'], 'LINKED_OBJECT' => $object, 'LINKED_PROPERTY' => $object == '' ? '' : $property);
                SQLUpdate('messages_values', $rec);
                if ($object != '' && $row['VALUE'] !== '' && $row['UPDATED'] > time() - 900) {
                    messagesValuesWrite(array($object . '.' . $property => $row['VALUE']));
                }
                $out['SAVED'] = 'values';
                $row = array();
            }
        } elseif ($action == 'delete' && !empty($row['ID'])) {
            SQLExec("DELETE FROM messages_values WHERE ID=" . (int)$row['ID']);
            $row = array();
        }
        if ($action == 'clean') {
            SQLExec("DELETE FROM messages_values WHERE LINKED_OBJECT='' AND UPDATED<" . (time() - 3600));
            $out['SAVED'] = 'values';
        }
        $groups = messagesValuesGroups();
        $make = gr('make_id', 'int') ? SQLSelectOne("SELECT * FROM messages_values WHERE ID=" . (int)gr('make_id', 'int')) : array();
        $group = !empty($make['ID']) ? $groups[messagesValuesGroup($make)] : array();
        if ($action == 'make' && $group && $_SERVER['REQUEST_METHOD'] == 'POST') {
            $chosen = isset($_POST['make']) && is_array($_POST['make']) ? array_map('intval', $_POST['make']) : array();
            $made = messagesValuesObjects($group);
            $count = messagesValuesCreate($group, $chosen, isset($_POST['make_name']) && is_array($_POST['make_name']) ? $_POST['make_name'] : array(), (int)gr('make_room', 'int'));
            $out['VALUES_MADE'] = $made ? $h(str_replace('%s', reset($made), messagesLang('MESSAGES_TL_ADDED'))) : str_replace('%s', $count, $h(messagesLang('MESSAGES_TL_MADE')));
            $groups = messagesValuesGroups();
            $group = array();
        } elseif ($action == 'join' && $group && $_SERVER['REQUEST_METHOD'] == 'POST') {
            $joined = messagesValuesJoin($group);
            if ($joined) {
                $out['VALUES_MADE'] = $h(str_replace(array('%1', '%2'), array($joined[0], implode(', ', $joined[1])), messagesLang('MESSAGES_TL_JOINED')));
            }
            $groups = messagesValuesGroups();
            $group = array();
        }
        $tools = messagesValuesTools();
        $view = function ($row) use ($h, $tools) {
            $names = messagesValuesNames($row);
            return array('ID' => (int)$row['ID'], 'TOOL' => isset($tools[$row['TOOL']]) ? $h(messagesLang($tools[$row['TOOL']])) : '', 'TITLE' => $h($row['TITLE'] != '' ? $row['TITLE'] : $row['VKEY']), 'NAME' => $h($names[1]),
                'SOURCE' => $h($row['SOURCE']), 'VALUE' => $h($row['VALUE'] . ($row['UNIT'] != '' ? ' ' . $row['UNIT'] : '')), 'UPDATED' => date('d.m.Y H:i', (int)$row['UPDATED']),
                'LINK' => $row['LINKED_OBJECT'] != '' ? $h($row['LINKED_OBJECT'] . '.' . $row['LINKED_PROPERTY']) : '');
        };
        $out['VALUES_ON'] = messagesValuesOn($this->config) ? 1 : 0;
        $out['VALUES'] = array();
        $sources = array();
        $used = array();
        foreach ($groups as $item) {
            $plan = messagesValuesPlan($item);
            $tool = isset($tools[$item['TOOL']]) ? $h(messagesLang($tools[$item['TOOL']])) : '';
            $shared = $item['DEVICE'] == '';
            $source = $h($shared ? messagesLang('MESSAGES_TL_SHARED') : ($item['SOURCE'] != '' ? $item['SOURCE'] : $item['DEVICE']));
            $sources[$item['DEVICE']] = array('KEY' => $h($shared ? '-' : $item['DEVICE']), 'TITLE' => $source);
            $used[$item['TOOL']] = array('KEY' => $h($item['TOOL']), 'TITLE' => $tool);
            $linked = count(array_filter($item['ROWS'], function ($row) { return $row['LINKED_OBJECT'] != ''; }));
            $out['VALUES'][] = array('DEVICE' => $h($shared ? '-' : $item['DEVICE']), 'TOOL_KEY' => $h($item['TOOL']), 'TOOL' => $tool, 'SOURCE' => $source, 'PART' => $h($item['NAME']),
                'FROM' => $shared && $item['SOURCE'] != '' ? $h($item['SOURCE']) : '', 'UPDATED' => date('d.m.Y H:i', $item['UPDATED']), 'TIME' => $item['UPDATED'], 'LINKED' => $linked, 'TOTAL' => count($item['ROWS']),
                'JOIN_ID' => count(messagesValuesObjects($item)) > 1 ? (int)$item['ROWS'][0]['ID'] : '',
                'MAKE_ID' => $plan ? (int)$item['ROWS'][0]['ID'] : '', 'ROWS' => array_map($view, $item['ROWS']));
        }
        $out['VALUES_COUNT'] = count($out['VALUES']);
        $out['VALUES_SOURCES'] = array_values($sources);
        $out['VALUES_TOOLS'] = array_values($used);
        if ($group) {
            $devices = messagesValuesDevices();
            $out['MAKE'] = array();
            foreach (messagesValuesPlan($group) as $id => $item) {
                $shown = $view($item['ROW']);
                $out['MAKE'][] = array('ID' => $id, 'NAME' => $shown['NAME'], 'VALUE' => $shown['VALUE'], 'TITLE' => $h($item['NAME']), 'CHOSEN' => $item['CHOSEN'] ? 1 : 0, 'WITH' => $item['WITH'] ? 1 : 0,
                    'TYPE' => $h($item['WITH'] ? messagesLang('MESSAGES_TL_MAKE_PROPERTY') : $devices->device_types[$item['TYPE']]['TITLE']));
            }
            $made = messagesValuesObjects($group);
            $out['MAKE_INTO'] = $made ? $h(str_replace('%s', reset($made), messagesLang('MESSAGES_TL_MAKE_INTO'))) : '';
            $mixed = array_filter($group['ROWS'], 'messagesValuesMixed');
            $mixed = $mixed ? reset($mixed) : array();
            $out['MAKE_APART'] = $mixed ? $h(str_replace('%s', $mixed['LINKED_OBJECT'], messagesLang('MESSAGES_TL_MAKE_APART'))) : '';
            $out['MAKE_COUNT'] = count($out['MAKE']);
            $out['MAKE_ID'] = (int)$make['ID'];
            $out['MAKE_GROUP'] = $h($group['NAME'] != '' ? $group['NAME'] : $group['SOURCE']);
            $out['MAKE_TOOL'] = $h(messagesLang($tools[$group['TOOL']]));
            $out['MAKE_ROOMS'] = array_map(function ($room) use ($h) { return array('ID' => (int)$room['ID'], 'TITLE' => $h($room['TITLE'])); }, SQLSelect("SELECT ID, TITLE FROM locations ORDER BY TITLE"));
            $out['TAB'] = 'tab_values';
        }
        if (!empty($row['ID'])) {
            foreach ($view($row) as $key => $value) {
                $out['VALUE_' . $key] = $value;
            }
            $out['VALUE_OBJECT'] = $h($row['LINKED_OBJECT']);
            $out['VALUE_PROPERTY'] = $h($row['LINKED_PROPERTY']);
            $out['TAB'] = 'tab_values';
        }
    }

    // "Access": the rules for everybody and the exceptions of users and terminals
    function adminAccessSave(&$out)
    {
        if ($_SERVER['REQUEST_METHOD'] != 'POST' || !gr('access_save')) {
            return;
        }
        $values = isset($_POST['access']) && is_array($_POST['access']) ? $_POST['access'] : array();
        $who = (string)gr('access_who');
        if ($who != 'rules') {
            $people = messagesAccessPeople();
            if (!isset($people[$who])) {
                return;
            }
            // of those who are gone
            $this->config['MESSAGES_ACCESS_OWN'] = json_encode(array_intersect_key(messagesAccessAll($this->config), $people));
            $this->config = messagesAccessSaveOwn($this->config, $who, gr('access_clear') ? null : $values);
            $this->saveConfig();
        } else {
            $sign = messagesMqttSign($this->config);
            $router = messagesKeeneticAccess($this->config);
            $this->config = messagesAccessSaveRules($this->config, $values);
            $this->saveConfig();
            // the background cycles of these chats
            if (!messagesMqttCycleNeeded($this->config)) {
                setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'stop');
                setGlobal(MESSAGES_MQTT_CYCLE . 'Asked', 0);
            } elseif (messagesMqttSign($this->config) !== $sign) {
                setGlobal(MESSAGES_MQTT_CYCLE . 'Control', time() - (int)getGlobal(MESSAGES_MQTT_CYCLE . 'Run') > 60 ? 'start' : 'restart');
            }
            if ($router != messagesKeeneticAccess($this->config) && messagesKeeneticEnabled() && messagesKeeneticLogOn($this->config)) {
                messagesKeeneticLogReady();
                messagesKeeneticLogStart(true);
            }
        }
        $out['SAVED'] = 'access';
    }

    function adminAccess(&$out, $h)
    {
        $kinds = array();
        foreach (messagesAccessKinds() as $kind => $about) {
            if ($about[5] == '' || call_user_func($about[5])) {
                $kinds[$kind] = $about;
            }
        }
        $names = array('all' => 'ALL', 'users' => 'USERS', 'admins' => 'ADMINS', 'off' => 'OFF');
        $groups = array('tools' => messagesLang('MESSAGES_GROUP_TOOLS'), 'addons' => messagesLang('MESSAGES_GROUP_ADDONS'));
        $all = messagesAccessAll($this->config);
        $open = gr('access_who') ? (string)gr('access_who') : 'rules';
        $out['ACCESS_PEOPLE'] = $out['ACCESS_RULES'] = $out['ACCESS_ROWS'] = array();
        $group = '';
        foreach ($kinds as $kind => $about) {
            $rule = messagesAccessRule($this->config, $kind);
            $options = '';
            foreach ($names as $value => $name) {
                if ($value != 'all' || $about[4]) {
                    $options .= '<option value="' . $value . '"' . ($value == $rule ? ' selected' : '') . '>' . $h(messagesLang($kind == 'mqtt_write' && $value == 'off' ? 'MESSAGES_MQ_WRITE_OFF' : 'MESSAGES_MUSIC_ACCESS_' . $name)) . '</option>';
                }
            }
            $out['ACCESS_RULES'][] = array('KIND' => $kind, 'TITLE' => $h(messagesLang($about[2])), 'GROUP' => $group != $about[3] ? $h($groups[$about[3]]) : '', 'OPTIONS' => $options);
            $group = $about[3];
        }
        foreach (messagesAccessPeople() as $who => $person) {
            $own = isset($all[$who]) ? array_intersect_key($all[$who], messagesAccessKinds()) : array();
            $out['ACCESS_PEOPLE'][] = array('WHO' => $who, 'TITLE' => $h($person[0] . ($person[2] ? ' (' . messagesLang('MESSAGES_ACCESS_ADMIN') . ')' : '')), 'USER' => $person[1] ? 1 : 0,
                'OWN' => count($own) ? $h(str_replace('%s', count($own), messagesLang('MESSAGES_ACCESS_COUNT'))) : '', 'SELECTED' => $who == $open ? 1 : 0);
            $group = '';
            foreach ($kinds as $kind => $about) {
                $rule = messagesAccessRule($this->config, $kind);
                $fits = messagesAccessFits($rule, $person[1], $person[2]);
                $out['ACCESS_ROWS'][] = array('WHO' => $who, 'FIRST' => $kind == key($kinds) ? 1 : 0, 'LAST' => 0, 'KIND' => $kind, 'TITLE' => $h(messagesLang($about[2])),
                    'GROUP' => $group != $about[3] ? $h($groups[$about[3]]) : '', 'OFF' => $rule == 'off' ? 1 : 0, 'SAME' => $h(messagesLang($fits ? 'MESSAGES_ACCESS_SAME_YES' : 'MESSAGES_ACCESS_SAME_NO')),
                    'OWN' => isset($own[$kind]) ? (string)$own[$kind] : '');
                $group = $about[3];
            }
            $out['ACCESS_ROWS'][count($out['ACCESS_ROWS']) - 1]['LAST'] = 1;
        }
    }

    // Tab "Android": notifications of the app through Google
    function adminPush(&$out, $h)
    {
        $action = (string)gr('push_action');
        $error = '';
        if ($action == 'save') {
            $read = function ($field) {
                $file = isset($_FILES[$field]) ? $_FILES[$field] : array();
                return (!empty($file['tmp_name']) && is_uploaded_file($file['tmp_name']) && $file['size'] < 100000) ? file_get_contents($file['tmp_name']) : '';
            };
            $config = messagesPushConfig();
            foreach (array('app' => array('push_app', 'MESSAGES_PUSH_BAD_APP'), 'account' => array('push_account', 'MESSAGES_PUSH_BAD_ACCOUNT')) as $k => $field) {
                $json = $read($field[0]);
                if ($json == '') {
                    continue;
                }
                $config[$k] = ($k == 'app') ? messagesPushParseApp($json) : messagesPushParseAccount($json);
                if (!count($config[$k])) {
                    $error = messagesLang($field[1]);
                }
            }
            if ($error == '' && (!count($config['app']) || !count($config['account']))) {
                $error = messagesLang('MESSAGES_PUSH_NEED_BOTH');
            }
            if ($error == '' && $config['app']['project_id'] !== $config['account']['project_id']) {
                $error = messagesLang('MESSAGES_PUSH_OTHER_PROJECT');
            }
            if ($error == '' && (!function_exists('openssl_sign') || !function_exists('curl_init'))) {
                $error = messagesLang('MESSAGES_PUSH_NO_OPENSSL');
            }
            if ($error == '') {
                $old = messagesPushConfig();
                $this->config['PUSH_APP'] = json_encode($config['app']);
                $this->config['PUSH_ACCOUNT'] = json_encode($config['account']);
                $this->saveConfig();
                messagesPushConfig(true);
                // devices of another project are of no use; the old access token either
                SQLExec("DELETE FROM messages_push WHERE USER_ID=0 AND TERMINAL_ID=0" . ($old['app'] != $config['app'] ? ' OR 1' : ''));
                setGlobal('cycle_app_messagesControl', 'restart');
                messagesPushAccess($error);
                $out['PUSH_SAVED'] = ($error == '') ? 1 : 0;
            }
        } elseif ($action == 'remove') {
            $this->config['PUSH_APP'] = '';
            $this->config['PUSH_ACCOUNT'] = '';
            $this->saveConfig();
            messagesPushConfig(true);
            SQLExec("DELETE FROM messages_push");
            setGlobal('cycle_app_messagesControl', messagesTelegramEnabled() ? 'restart' : 'stop');
        } elseif ($action == 'test' && messagesPushEnabled()) {
            $device = SQLSelectOne("SELECT * FROM messages_push WHERE ID=" . (int)gr('push_device', 'int') . " AND (USER_ID>0 OR TERMINAL_ID>0)");
            if (!empty($device['ID'])) {
                $error = messagesPushSend($device['TOKEN'], array('type' => 'test'), true);
                if ($error == 'gone') {
                    messagesPushRemove($device['TOKEN']);
                    $error = messagesLang('MESSAGES_PUSH_GONE');
                }
                $out['PUSH_TESTED'] = ($error == '') ? 1 : 0;
            }
        } elseif ($action == 'forget') {
            SQLExec("DELETE FROM messages_push WHERE ID=" . (int)gr('push_device', 'int') . " AND (USER_ID>0 OR TERMINAL_ID>0)");
        }
        $config = messagesPushConfig();
        $out['PUSH_ERROR'] = $h($error);
        $out['PUSH_ENABLED'] = messagesPushEnabled() ? 1 : 0;
        $out['PUSH_PROJECT'] = !empty($config['app']['project_id']) ? $h($config['app']['project_id']) : '';
        $out['PUSH_PACKAGE'] = MESSAGES_PUSH_PACKAGE;
        $out['PUSH_CYCLE'] = messagesTelegramCycleRunning() ? 1 : 0;
        $out['PUSH_DEVICES'] = array();
        foreach (messagesPushReady() ? SQLSelect("SELECT p.*, u.NAME AS U_NAME, u.USERNAME, t.TITLE AS T_TITLE FROM messages_push p LEFT JOIN users u ON u.ID=p.USER_ID"
            . " LEFT JOIN terminals t ON t.ID=p.TERMINAL_ID WHERE p.USER_ID>0 OR p.TERMINAL_ID>0 ORDER BY p.ID") : array() as $row) {
            $out['PUSH_DEVICES'][] = array('ID' => (int)$row['ID'], 'TITLE' => $h($row['TITLE']),
                'WHO' => $h((int)$row['TERMINAL_ID'] ? $row['T_TITLE'] : ($row['U_NAME'] != '' ? $row['U_NAME'] : $row['USERNAME'])),
                'SENT' => (int)$row['SENT_AT'] ? date('d.m.Y H:i', (int)$row['SENT_AT']) : '', 'ERROR' => $h($row['ERROR']));
        }
    }

    // Tab "Telegram": the bot and the users bound to it
    function adminTelegram(&$out, $h)
    {
        if (!SQLSelectOne("SHOW TABLES LIKE 'messages_telegram'")) {
            // files were updated without reinstalling the module
            $this->dbInstall('');
            subscribeToEvent($this->name, 'SAYREPLY');
        } elseif (!messagesTelegramRoomsReady()) {
            $this->dbInstall('');
            if (messagesTelegramEnabled()) {
                setGlobal('cycle_app_messagesControl', 'restart'); // the running cycle has the old code
            }
        }
        $mode = (string)gr('tg_action');
        $user_id = gr('tg_user', 'int');
        if (in_array($mode, array('save', 'account_connect', 'account_phone', 'account_code', 'account_password'), true)) {
            // the panel puts the whole form into the log of actions: no secrets there
            $GLOBALS['logActionPreparedDetails'] = 'tg_action: ' . $mode;
        }
        if ($mode == 'save') {
            $old = messagesTelegramConfig();
            $new = $old;
            if (gr('tg_token') != '') {
                $new['token'] = preg_replace('/\s+/', '', gr('tg_token'));
            }
            if (gr('tg_remove', 'int')) {
                $new['token'] = '';
            }
            $new['api'] = preg_match('#^https?://[^\s]+$#i', gr('tg_api')) ? rtrim(gr('tg_api'), '/') : MESSAGES_TELEGRAM_API;
            $new['proxy_type'] = in_array(gr('tg_proxy_type'), array('socks5', 'http'), true) ? gr('tg_proxy_type') : '';
            $new['proxy'] = preg_match('/^[^\s\/@]+:\d+$/', gr('tg_proxy')) ? gr('tg_proxy') : '';
            if (gr('tg_proxy_auth') != '' || $new['proxy'] == '') {
                $new['proxy_auth'] = gr('tg_proxy_auth');
            }
            $new['ip'] = in_array(gr('tg_ip'), array('4', '6'), true) ? gr('tg_ip') : '';
            $new['app'] = messagesMiniAppUrl(gr('tg_app'));
            $app_error = (trim(gr('tg_app')) != '' && $new['app'] == '') ? messagesLang('MESSAGES_APP_URL_BAD') : '';
            if ($app_error != '') {
                $new['app'] = $old['app'];
            }
            $error = '';
            if ($new['token'] != '') {
                $me = preg_match('/^\d+:[\w-]+$/', $new['token']) ? messagesTelegramCheck($new)
                    : array('ok' => false, 'description' => messagesLang('MESSAGES_TG_BAD_TOKEN'), 'error_code' => 401);
                if ($me['ok'] && !empty($me['result']['username'])) {
                    $new['bot'] = $me['result']['username'];
                } else {
                    $error = $me['description'];
                }
            } else {
                $new['bot'] = '';
            }
            $out['TG_ERROR'] = $h(trim($error . ' ' . $app_error));
            // a wrong token is not saved; without a connection it is - the proxy may start later
            if ($error == '' || empty($me['error_code'])) {
                $keys = array('token' => 'TELEGRAM_TOKEN', 'bot' => 'TELEGRAM_BOT', 'api' => 'TELEGRAM_API', 'proxy_type' => 'TELEGRAM_PROXY_TYPE',
                    'proxy' => 'TELEGRAM_PROXY', 'proxy_auth' => 'TELEGRAM_PROXY_AUTH', 'ip' => 'TELEGRAM_IP', 'app' => 'TELEGRAM_APP');
                foreach ($keys as $k => $name) {
                    $this->config[$name] = $new[$k];
                }
                $this->saveConfig();
                messagesTelegramConfig(true);
                messagesTelegramState('');
                setGlobal('cycle_app_messagesControl', ($new['token'] != '' || messagesPushEnabled()) ? 'restart' : 'stop');
                $out['TG_SAVED'] = 1;
            }
        } elseif ($mode == 'code' && $user_id && messagesTelegramEnabled() && SQLSelectOne("SELECT ID FROM users WHERE ID=" . (int)$user_id)) {
            $error = '';
            $config = messagesTelegramConfig();
            $ip = $config['ip'];
            if (messagesTelegramBot(false) == '') {
                messagesTelegramCheck($config);
                if ($config['ip'] !== $ip) {
                    $this->config['TELEGRAM_IP'] = $config['ip'];
                    $this->saveConfig();
                    messagesTelegramConfig(true);
                    setGlobal('cycle_app_messagesControl', 'restart');
                }
            }
            $bot = messagesTelegramBot(true, $error);
            if ($bot != '') {
                $code = messagesTelegramCode($user_id);
                $out['TG_CODE_USER'] = (int)$user_id;
                $out['TG_CODE_LINK'] = $h('https://t.me/' . $bot . '?start=' . $code);
                $out['TG_CODE_APP'] = $h('tg://resolve?domain=' . $bot . '&start=' . $code);
                $out['TG_CODE_TEXT'] = $h('/start ' . $code);
            } else {
                $out['TG_ERROR'] = $h(messagesLang('MESSAGES_TG_NO_CONNECTION') . ' ' . $error);
            }
        } elseif ($mode == 'code_account' && $user_id && messagesAccountEnabled() && SQLSelectOne("SELECT ID FROM users WHERE ID=" . (int)$user_id)) {
            $code = messagesTelegramCode($user_id);
            $out['TG_CODE_USER'] = (int)$user_id;
            $out['TG_CODE_ACCOUNT'] = 1;
            $out['TG_CODE_LINK'] = $h(messagesAccountLink($code));
            $out['TG_CODE_TEXT'] = $h('/start ' . $code);
        } elseif (strpos($mode, 'account_') === 0) {
            $this->adminAccount(substr($mode, 8), $out, $h);
        } elseif ($mode == 'check' && messagesTelegramEnabled()) {
            @set_time_limit(90);
            $out['TG_CHECK'] = array();
            foreach (messagesTelegramDiagnose() as $row) {
                $out['TG_CHECK'][] = array_map($h, $row);
            }
            $out['TG_CHECKED'] = 1;
        } elseif ($mode == 'sticker_add' && messagesTelegramEnabled()) {
            @set_time_limit(90);
            $out['TG_STICKER_ERROR'] = $h(messagesStickerSetAdd(messagesStickerSetName(gr('tg_sticker_set'))));
        } elseif ($mode == 'sticker_remove') {
            messagesStickerSetRemove(gr('tg_set', 'int'));
        } elseif ($mode == 'unlink' && $user_id) {
            messagesTelegramUnlink($user_id);
        } elseif (($mode == 'unlink_bot' || $mode == 'unlink_account') && $user_id) {
            messagesTelegramUnlink($user_id, ($mode == 'unlink_account') ? 'account' : '');
        } elseif ($mode == 'user' && ($row = messagesTelegramUser($user_id))) {
            if ($row['BOT_CHAT'] != '' && $row['ACCOUNT_CHAT'] != '' && gr('tg_channel') != '') {
                messagesTelegramPrefer($row, (gr('tg_channel') == 'account') ? 'account' : '');
                $row = messagesTelegramUser($user_id);
            }
            $row['MODE'] = max(0, min(($row['CHANNEL'] == 'account') ? 2 : 3, gr('tg_mode', 'int')));
            $row['DELAY'] = max(1, min(1440, gr('tg_delay', 'int')));
            $row['VOICE'] = gr('tg_voice', 'int') ? 1 : 0;
            $row['ERROR'] = '';
            $rooms = gr('tg_rooms', 'int') ? 1 : 0;
            if ($rooms && empty($row['ROOMS'])) {
                $row['SHOUT_ID'] = messagesTelegramLastShout(); // new messages only
            } else {
                unset($row['SHOUT_ID']); // moved by the cycle
            }
            $row['ROOMS'] = $rooms;
            $clean = gr('tg_clean', 'int') ? 1 : 0;
            if ($clean && empty($row['CLEAN'])) {
                // what has been read before stays
                SQLExec("UPDATE messages_telegram_map p JOIN messages_history m ON m.ID=p.HISTORY_ID SET p.DONE=1 WHERE p.USER_ID=" . (int)$user_id . " AND m.READ_AT>0");
            }
            $row['CLEAN'] = $clean;
            unset($row['MENU'], $row['SUMMARY_ID'], $row['SUMMARY'], $row['SUMMARY_LAST'], $row['SUMMARY_AT']); // belong to the cycle
            if ($row['MODE'] == 3) {
                $before = messagesTelegramUser($user_id);
                if ((int)$before['MODE'] != 3) {
                    $last = SQLSelectOne("SELECT MAX(ID) AS ID FROM messages_history");
                    $row['SUMMARY_LAST'] = (int)$last['ID'];
                }
            }
            SQLUpdate('messages_telegram', $row);
            $out['TG_SAVED'] = 1;
        }

        $config = messagesTelegramConfig();
        $out['TG_ENABLED'] = messagesTelegramEnabled() ? 1 : 0;
        $account = messagesAccountInfo();
        $out['TG_ANY'] = messagesTelegramServes() ? 1 : 0;
        $config = messagesAccountConfig();
        $states = array('starting' => 'STARTING', 'wait' => 'WAIT', 'need_files' => 'FILES', 'installing' => 'INSTALLING', 'need_phone' => 'PHONE', 'need_code' => 'CODE',
            'need_password' => 'PASSWORD', 'error' => 'ERROR');
        $out['ACC_STATE'] = $account['state'];
        $out['ACC_STATE_TITLE'] = isset($states[$account['state']]) ? messagesLang('MESSAGES_ACC_STATE_' . $states[$account['state']]) : '';
        $out['ACC_MESSAGE'] = nl2br($h($account['message']));
        $out['ACC_HINT'] = $h($account['hint']);
        $out['ACC_READY'] = $account['ready'];
        $out['ACC_RUNNING'] = $account['running'];
        $out['ACC_NAME'] = $h(trim($account['name'] . ' ' . ($account['username'] != '' ? '@' . $account['username'] : ($account['phone'] != '' ? '+' . $account['phone'] : ''))));
        $out['ACC_API_ID'] = $h($config['api_id']);
        $out['ACC_API_HASH_SET'] = ($config['api_hash'] != '') ? 1 : 0;
        $out['ACC_MTPROXY'] = $h($config['mtproxy']);
        $out['ACC_PHP'] = $h($config['php']);
        $out['TG_TOKEN_HINT'] = ($config['token'] != '') ? $h(preg_replace('/:.*/', ':', $config['token']) . '••••' . substr($config['token'], -4)) : '';
        $out['TG_BOT'] = $h(messagesTelegramBot(false));
        $out['TG_API'] = ($config['api'] != MESSAGES_TELEGRAM_API) ? $h($config['api']) : '';
        $out['TG_PROXY_TYPE'] = $config['proxy_type'];
        $out['TG_IP'] = $config['ip'];
        $out['TG_APP'] = $h($config['app']);
        $out['TG_PROXY'] = $h($config['proxy']);
        $out['TG_PROXY_AUTH_SET'] = ($config['proxy_auth'] != '') ? 1 : 0;
        $out['TG_CYCLE'] = messagesTelegramCycleRunning() ? 1 : 0;
        $out['TG_STATE'] = $h(messagesTelegramState());
        $out['TG_STICKER_SETS'] = array();
        $names = array();
        foreach (SQLSelect("SELECT * FROM messages_sticker_sets ORDER BY ID DESC") as $set) {
            $count = SQLSelectOne("SELECT COUNT(*) AS TOTAL, SUM(FILE!='') AS DONE, SUM(FILE='' AND TRIES>=5) AS FAILED FROM messages_stickers WHERE SET_ID=" . (int)$set['ID']);
            $first = SQLSelectOne("SELECT FILE FROM messages_stickers WHERE FILE!='' AND SET_ID=" . (int)$set['ID'] . " ORDER BY POS LIMIT 1");
            $names[$set['NAME']] = true;
            $out['TG_STICKER_SETS'][] = array(
                'ID' => (int)$set['ID'],
                'NAME' => $h($set['NAME']),
                'TITLE' => $h(json_decode($set['TITLE'], true)),
                'PICTURE' => !empty($first['FILE']) ? $h(ROOTHTML . $first['FILE']) : '',
                'COUNT' => (int)$count['DONE'] . (((int)$count['DONE'] < (int)$count['TOTAL']) ? ' / ' . (int)$count['TOTAL'] : ''),
                'LOADING' => ((int)$count['DONE'] + (int)$count['FAILED'] < (int)$count['TOTAL']) ? 1 : 0,
            );
        }
        // sets of the stickers that came from Telegram
        $out['TG_STICKER_SEEN'] = array();
        foreach (SQLSelect("SELECT SET_NAME, MAX(ID) AS LAST, MAX(FILE) AS FILE FROM messages_stickers WHERE SET_ID=0 AND SET_NAME!='' AND FILE!='' GROUP BY SET_NAME ORDER BY LAST DESC LIMIT 12") as $row) {
            if (!isset($names[$row['SET_NAME']])) {
                $out['TG_STICKER_SEEN'][] = array('NAME' => $h($row['SET_NAME']), 'PICTURE' => $h(ROOTHTML . $row['FILE']));
                $out['TG_HAS_SEEN'] = 1;
            }
        }
        $out['TG_USERS'] = array();
        $healthy = messagesAccountHealthy();
        $has_rooms = count(messagesShoutRooms()) ? 1 : 0;
        foreach (SQLSelect("SELECT ID, NAME, USERNAME FROM users ORDER BY NAME") as $user) {
            $row = messagesTelegramUser($user['ID']);
            $name = !empty($row['NAME']) ? json_decode($row['NAME'], true) : '';
            $out['TG_USERS'][] = array(
                'ID' => (int)$user['ID'],
                'TITLE' => $h($user['NAME'] != '' ? $user['NAME'] : $user['USERNAME']),
                'LINKED' => !empty($row['CHAT_ID']) ? 1 : 0,
                'ACCOUNT' => (isset($row['CHANNEL']) && $row['CHANNEL'] == 'account') ? 1 : 0,
                'BY_BOT' => !empty($row['BOT_CHAT']) ? 1 : 0,
                'BY_ACCOUNT' => !empty($row['ACCOUNT_CHAT']) ? 1 : 0,
                'BOTH' => (!empty($row['BOT_CHAT']) && !empty($row['ACCOUNT_CHAT'])) ? 1 : 0,
                'INSTEAD' => (!empty($row['CHAT_ID']) && $row['CHANNEL'] == 'account' && messagesTelegramRoute($row, $healthy) == '') ? 1 : 0,
                'CAN_BOT' => ($out['TG_ENABLED'] && empty($row['BOT_CHAT'])) ? 1 : 0,
                'CAN_ACCOUNT' => ($out['ACC_READY'] && empty($row['ACCOUNT_CHAT'])) ? 1 : 0,
                'TG_NAME' => $h($name != '' ? $name : (!empty($row['CHAT_ID']) ? $row['CHAT_ID'] : '')),
                'MODE' => !empty($row['ID']) ? (int)$row['MODE'] : 1,
                'DELAY' => !empty($row['ID']) ? (int)$row['DELAY'] : 5,
                'VOICE' => !empty($row['VOICE']) ? 1 : 0,
                'ROOMS' => !empty($row['ROOMS']) ? 1 : 0,
                'HAS_ROOMS' => $has_rooms,
                'CLEAN' => !empty($row['CLEAN']) ? 1 : 0,
                'ERROR' => $h(!empty($row['ERROR']) ? $row['ERROR'] : ''),
                'ACCOUNT_CODE' => !empty($out['TG_CODE_ACCOUNT']) ? 1 : 0,
                'SHOW_CODE' => (isset($out['TG_CODE_USER']) && $out['TG_CODE_USER'] == (int)$user['ID']) ? 1 : 0,
            );
        }
    }

    // Telegram account: requests go to the cycle through the table messages_account
    function adminAccount($mode, &$out, $h)
    {
        $row = messagesAccountRow();
        if ($mode == 'state') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('state' => $row['STATE'], 'message' => (string)$row['MESSAGE']));
            exit;
        }
        if ($mode == 'connect') {
            $config = messagesAccountConfig();
            $id = trim(gr('acc_api_id'));
            $hash = (trim(gr('acc_api_hash')) != '') ? strtolower(trim(gr('acc_api_hash'))) : $config['api_hash'];
            $phone = preg_replace('/[^\d]/', '', (string)gr('acc_phone'));
            $mtproxy = trim(gr('acc_mtproxy'));
            $error = '';
            if (!preg_match('/^\d{1,10}$/', $id) || !preg_match('/^[0-9a-f]{32}$/', $hash)) {
                $error = 'MESSAGES_ACC_BAD_API';
            } elseif (!(int)$row['LOGGED'] && (strlen($phone) < 7 || strlen($phone) > 15)) {
                $error = 'MESSAGES_ACC_BAD_PHONE';
            } elseif ($mtproxy != '' && !count(messagesAccountMtproxy($mtproxy))) {
                $error = 'MESSAGES_ACC_BAD_MTPROXY';
            }
            if ($error != '') {
                $out['ACC_ERROR'] = $h(messagesLang($error));
                return;
            }
            $this->config['ACCOUNT_API_ID'] = $id;
            $this->config['ACCOUNT_API_HASH'] = $hash;
            $this->config['ACCOUNT_MTPROXY'] = $mtproxy;
            $this->config['ACCOUNT_PHP'] = trim(gr('acc_php'));
            if ($config['key'] == '') {
                $this->config['ACCOUNT_KEY'] = md5(function_exists('random_bytes') ? random_bytes(16) : uniqid(mt_rand(), true));
            }
            $this->saveConfig();
            if (!(int)$row['LOGGED']) {
                messagesAccountSave(array('STATE' => 'starting', 'MESSAGE' => '', 'ACTION' => 'phone', 'VALUE' => '+' . $phone));
            }
            setGlobal('cycle_app_messages_accountControl', 'restart');
        } elseif ($mode == 'install' && $row['STATE'] == 'need_files') {
            messagesAccountAsk('install');
        } elseif ($mode == 'code' && $row['STATE'] == 'need_code') {
            messagesAccountAsk('code', preg_replace('/\D/', '', gr('acc_code')));
        } elseif ($mode == 'password' && $row['STATE'] == 'need_password') {
            messagesAccountAsk('password', (string)gr('acc_password', 'raw'));
        } elseif ($mode == 'phone' && $row['STATE'] == 'need_phone') {
            messagesAccountAsk('phone', '+' . preg_replace('/\D/', '', gr('acc_phone')));
        } elseif ($mode == 'logout' && $row['STATE'] != 'off') {
            $info = messagesAccountInfo();
            if ($info['running']) {
                messagesAccountAsk('logout');
            } else {
                messagesAccountForget(); // nobody to do it
            }
        }
        $this->redirect('?tab=telegram');
    }

    // Терминал в настройках: ключ и ссылка (QR), «Только по ключу», сообщение на терминал, экран устройства
    // (было вкладками в карточке терминала)
    function adminTerminal($terminal, &$out, $h)
    {
        $id = (int)$terminal['ID'];
        $mode = (string)gr('terminal_mode');
        if ($mode == 'send') {
            $options = array(
                'from' => gr('send_from'),
                'image' => gr('send_image'),
                'sound' => gr('send_sound'),
                'voice' => gr('send_voice', 'int'),
            );
            if (gr('send_level') !== '') {
                $options['level'] = gr('send_level', 'int');
            }
            $out['SENT'] = messagesSend($terminal['NAME'], gr('send_message'), $options) ? 1 : 0;
            $out['SEND_FAILED'] = $out['SENT'] ? 0 : 1;
        } elseif ($mode == 'token_create') {
            messagesTokenCreate($id);
            $out['TOKEN_RECREATED'] = 1;
        } elseif ($mode == 'token_required') {
            messagesTokenSetRequired($id, gr('token_required', 'int'));
            $out['TOKEN_SAVED'] = 1;
        }
        $out['TERMINAL_ID'] = $id;
        $out['TERMINAL_TITLE'] = $h($terminal['TITLE']);
        $out['TOKEN'] = messagesTokenGet($id);
        $row = messagesTokenRow($id);
        $out['TOKEN_CREATED'] = !empty($row['CREATED']) ? date('d.m.Y H:i', (int)$row['CREATED']) : '';
        $out['TOKEN_LAST_USED'] = !empty($row['LAST_USED']) ? date('d.m.Y H:i', (int)$row['LAST_USED']) : '';
        $out['TOKEN_PAGE'] = ROOTHTML . 'popup/app_messages.html';
        $out['TOKEN_REQUIRED'] = !empty($row['REQUIRED']) ? 1 : 0;

        // экран устройства — если дополнение TTS умеет (screenState() / screen(): pipup)
        $tts = ($terminal['CANTTS'] && $terminal['TTS_TYPE'] != '') ? messagesAddon($terminal) : null;
        if (is_object($tts) && method_exists($tts, 'screenState') && method_exists($tts, 'screen')) {
            if ($mode == 'screen') {
                $ok = $tts->screen(gr('screen_state'));
                $out[$ok ? 'SCREEN_DONE' : 'SCREEN_FAILED'] = 1;
            }
            $screen = $tts->screenState(true);
            $out['SCREEN_SHOW'] = 1;
            $out['SCREEN_TEXT'] = $h(messagesScreenText($screen));
            $out['SCREEN_KNOWN'] = is_array($screen) ? 1 : 0;
            $out['SCREEN_CAN_SLEEP'] = (is_array($screen) && !empty($screen['can_sleep'])) ? 1 : 0;
        }

        $out['SEND_TERMINALS'] = array();
        foreach (SQLSelect("SELECT NAME, TITLE FROM terminals WHERE ID!=$id ORDER BY TITLE") as $t) {
            $out['SEND_TERMINALS'][] = array('NAME' => $h($t['NAME']), 'TITLE' => $h($t['TITLE']));
        }
        $out['SEND_SOUNDS'] = array();
        foreach ((array)@scandir(ROOT . 'cms/sounds') as $file) {
            if (preg_match('/\.(mp3|wav|ogg)$/i', $file)) {
                $out['SEND_SOUNDS'][] = array('FILE' => $h('cms/sounds/' . $file), 'TITLE' => $h($file));
            }
        }
    }

    function processSubscription($event, $details = '')
    {
        $details = is_array($details) ? $details : array();
        if ($event == 'TERMINAL_DELIVERED') {
            // «Терминалы» отдали сообщение устройству: свои метки (app_messages:ID) — «доставлено»
            $ids = messagesRefIds(isset($details['refs']) ? $details['refs'] : '');
            if (count($ids)) {
                messagesDelivered($ids);
            }
        } elseif ($event == 'TERMINAL_RENAMED') {
            if (!empty($details['old']) && !empty($details['new'])) {
                messagesTerminalRenamed((string)$details['old'], (string)$details['new'], isset($details['terminal_id']) ? (int)$details['terminal_id'] : 0);
            }
        } elseif ($event == 'TERMINAL_DELETED') {
            if (!empty($details['terminal_id'])) {
                SQLExec("DELETE FROM messages_tokens WHERE TERMINAL_ID=" . (int)$details['terminal_id']);
                messagesUnreadDelete('terminal:' . (int)$details['terminal_id']);
            }
        } elseif ($event == 'MINUTELY') {
            messagesReaderCastWatch();
            // переписка: чистка раз в сутки (ссылки камер чистит модуль go2rtc)
            $this->getConfig();
            if (!isset($this->config['CLEANUP_DAY']) || $this->config['CLEANUP_DAY'] != date('Y-m-d')) {
                $this->config['CLEANUP_DAY'] = date('Y-m-d');
                $this->saveConfig();
                messagesCleanup(messagesHistoryDays($this->config));
                messagesReactionsCleanup();
                messagesStickersCleanup();
                messagesYandexCleanup();
                messagesGeoCleanup();
                messagesValuesCleanup();
                if (messagesTelegramServes()) {
                    messagesTelegramCleanup(messagesHistoryDays($this->config));
                }
            }
            messagesUnreadUpdate();
            messagesYandexRecord($this->config);
            messagesTuyaRecord($this->config);
            messagesMqttdWatch($this->config);
            if (messagesPushEnabled() && !messagesTelegramCycleRunning()) {
                messagesPushProcess();
            }
            if (messagesTelegramEnabled() && !messagesTelegramCycleRunning()) {
                // no cycle: messages go out once a minute, answers are not received
                messagesTelegramProcess();
                messagesMiniAppProcess();
                messagesStickersProcess(30, 15);
            }
        } elseif ($event == 'SAYREPLY') {
            if (messagesTelegramServes()) {
                messagesTelegramHouseReply($details);
            }
        }
    }

    function install($parent_name = '')
    {
        // TinyASR was a part of the module before, now it is github.com/artt652/tinyasr-engine
        $old = DIR_MODULES . 'app_messages/tinyasr/';
        foreach (array('tinyasr-x64.gz', 'tinyasr-arm64.gz', 'Cargo.lock', 'Cargo.toml', 'LICENSE', 'README.md', 'SILERO_VAD_LICENSE.txt', 'src/main.rs') as $file) {
            @unlink($old . $file);
        }
        @rmdir($old . 'src');
        @rmdir($old);
        foreach (array('MINUTELY', 'TERMINAL_DELIVERED', 'TERMINAL_RENAMED', 'TERMINAL_DELETED', 'SAYREPLY') as $event) {
            subscribeToEvent($this->name, $event);
        }
        parent::install($parent_name);
        // настройки из прежних «Терминалов» — когда запись модуля уже есть (конфигурация хранится в ней)
        $this->migrateSettings();
    }

    function uninstall()
    {
        foreach (array('MINUTELY', 'TERMINAL_DELIVERED', 'TERMINAL_RENAMED', 'TERMINAL_DELETED', 'SAYREPLY') as $event) {
            unsubscribeFromEvent($this->name, $event);
        }
        messagesUnreadDelete();
        messagesSpeechRemove();
        SQLDropTable('messages_history');
        SQLDropTable('messages_groups');
        SQLDropTable('messages_players');
        SQLDropTable('messages_logins');
        SQLDropTable('messages_push');
        SQLDropTable('messages_pins');
        SQLDropTable('messages_mutes');
        SQLDropTable('messages_sent');
        SQLDropTable('messages_yandex_history');
        SQLDropTable('messages_geo');
        SQLDropTable('messages_values');
        SQLDropTable('messages_keenetic_log');
        SQLDropTable('messages_tuya_history');
        SQLDropTable('messages_mqttd_history');
        @unlink(ROOT . MESSAGES_MQTTD_FILE);
        SQLDropTable('messages_yandex_view');
        SQLDropTable('messages_books');
        SQLDropTable('messages_book_chapters');
        SQLDropTable('messages_book_places');
        SQLDropTable('messages_reader_casts');
        SQLDropTable('messages_colors');
        SQLDropTable('messages_tokens');
        SQLDropTable('messages_reactions');
        SQLDropTable('messages_stickers');
        SQLDropTable('messages_sticker_sets');
        SQLDropTable('messages_telegram');
        SQLDropTable('messages_telegram_queue');
        SQLDropTable('messages_telegram_map');
        setGlobal('cycle_app_messages_accountControl', 'stop');
        setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'stop');
        messagesAccountWipe(true);
        SQLDropTable('messages_account');
        parent::uninstall();
    }

    function dbInstall($data = '')
    {
        $data = <<<EOD
 messages_history: ID int(10) unsigned NOT NULL auto_increment
 messages_history: FROM_NAME varchar(255) NOT NULL DEFAULT ''
 messages_history: TO_NAME varchar(255) NOT NULL DEFAULT ''
 messages_history: MESSAGE text
 messages_history: IMAGE varchar(255) NOT NULL DEFAULT ''
 messages_history: SOUND varchar(255) NOT NULL DEFAULT ''
 messages_history: ADDED int(10) NOT NULL DEFAULT '0'
 messages_history: VIDEO varchar(255) NOT NULL DEFAULT ''
 messages_history: FILE varchar(255) NOT NULL DEFAULT ''
 messages_history: FILE_NAME varchar(255) NOT NULL DEFAULT ''
 messages_history: FORWARDED varchar(255) NOT NULL DEFAULT ''
 messages_history: FORWARDED_FROM varchar(50) NOT NULL DEFAULT ''
 messages_history: CHAT varchar(50) NOT NULL DEFAULT ''
 messages_history: SEND_ID varchar(32) NOT NULL DEFAULT ''
 messages_history: STREAM varchar(100) NOT NULL DEFAULT ''
 messages_history: LINK varchar(32) NOT NULL DEFAULT ''
 messages_history: MUSIC text
 messages_history: SOUND_TEXT text
 messages_history: DELIVERED int(10) NOT NULL DEFAULT '0'
 messages_history: READ_AT int(10) NOT NULL DEFAULT '0'
 messages_history: FROM_ID int(10) NOT NULL DEFAULT '0'
 messages_history: TO_ID int(10) NOT NULL DEFAULT '0'
 messages_history: FROM_USER int(10) NOT NULL DEFAULT '0'
 messages_history: TO_USER int(10) NOT NULL DEFAULT '0'
 messages_history: HIDE_FROM int(3) NOT NULL DEFAULT '0'
 messages_history: HIDE_TO int(3) NOT NULL DEFAULT '0'
 messages_history: FROM_NOTE varchar(64) NOT NULL DEFAULT ''
 messages_history: INDEX (TO_NAME)
 messages_history: INDEX (TO_ID)
 messages_history: INDEX (FROM_ID)
 messages_history: INDEX (TO_USER)

 messages_tokens: ID int(10) unsigned NOT NULL auto_increment
 messages_tokens: TERMINAL_ID int(10) NOT NULL DEFAULT '0'
 messages_tokens: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_tokens: TOKEN varchar(64) NOT NULL DEFAULT ''
 messages_tokens: REQUIRED int(3) NOT NULL DEFAULT '0'
 messages_tokens: CREATED int(10) NOT NULL DEFAULT '0'
 messages_tokens: LAST_USED int(10) NOT NULL DEFAULT '0'
 messages_tokens: INDEX (TERMINAL_ID)
 messages_tokens: INDEX (USER_ID)
 messages_tokens: INDEX (TOKEN)

 messages_logins: ID int(10) unsigned NOT NULL auto_increment
 messages_logins: CODE varchar(64) NOT NULL DEFAULT ''
 messages_logins: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_logins: EXPIRES int(10) NOT NULL DEFAULT '0'
 messages_logins: INDEX (CODE)

 messages_pins: ID int(10) unsigned NOT NULL auto_increment
 messages_pins: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_pins: CHAT_KEY varchar(255) NOT NULL DEFAULT ''
 messages_pins: INDEX (OWNER)

 messages_mutes: ID int(10) unsigned NOT NULL auto_increment
 messages_mutes: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_mutes: CHAT_KEY varchar(255) NOT NULL DEFAULT ''
 messages_mutes: INDEX (OWNER)

 messages_sent: ID int(10) unsigned NOT NULL auto_increment
 messages_sent: CLIENT_ID varchar(32) NOT NULL DEFAULT ''
 messages_sent: DONE int(3) NOT NULL DEFAULT '0'
 messages_sent: ADDED int(10) NOT NULL DEFAULT '0'
 messages_sent: INDEX (CLIENT_ID)

 messages_yandex_history: ID int(10) unsigned NOT NULL auto_increment
 messages_yandex_history: CAP_ID int(10) NOT NULL DEFAULT '0'
 messages_yandex_history: VALUE float NOT NULL DEFAULT '0'
 messages_yandex_history: ADDED int(10) NOT NULL DEFAULT '0'
 messages_yandex_history: INDEX (CAP_ID, ADDED)
 messages_tuya_history: ID int(10) unsigned NOT NULL auto_increment
 messages_tuya_history: CAP_ID int(10) NOT NULL DEFAULT '0'
 messages_tuya_history: VALUE float NOT NULL DEFAULT '0'
 messages_tuya_history: ADDED int(10) NOT NULL DEFAULT '0'
 messages_tuya_history: INDEX (CAP_ID, ADDED)
 messages_mqttd_history: ID int(10) unsigned NOT NULL auto_increment
 messages_mqttd_history: CAP_ID int(10) NOT NULL DEFAULT '0'
 messages_mqttd_history: VALUE float NOT NULL DEFAULT '0'
 messages_mqttd_history: ADDED int(10) NOT NULL DEFAULT '0'
 messages_mqttd_history: INDEX (CAP_ID, ADDED)
 messages_yandex_view: ID int(10) unsigned NOT NULL auto_increment
 messages_yandex_view: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_yandex_view: DATA text
 messages_yandex_view: INDEX (OWNER)

 messages_books: ID int(10) unsigned NOT NULL auto_increment
 messages_books: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_books: TITLE varchar(255) NOT NULL DEFAULT ''
 messages_books: AUTHOR varchar(255) NOT NULL DEFAULT ''
 messages_books: LANG varchar(5) NOT NULL DEFAULT ''
 messages_books: CHARS int(10) NOT NULL DEFAULT '0'
 messages_books: SHARED int(3) NOT NULL DEFAULT '0'
 messages_books: TEMP int(3) NOT NULL DEFAULT '0'
 messages_books: ADDED int(10) NOT NULL DEFAULT '0'
 messages_books: INDEX (OWNER)
 messages_book_chapters: ID int(10) unsigned NOT NULL auto_increment
 messages_book_chapters: BOOK_ID int(10) NOT NULL DEFAULT '0'
 messages_book_chapters: NUM int(10) NOT NULL DEFAULT '0'
 messages_book_chapters: TITLE varchar(255) NOT NULL DEFAULT ''
 messages_book_chapters: CHARS int(10) NOT NULL DEFAULT '0'
 messages_book_chapters: FRAGMENTS int(10) NOT NULL DEFAULT '0'
 messages_book_chapters: BODY mediumtext
 messages_book_chapters: INDEX (BOOK_ID, NUM)
 messages_book_places: ID int(10) unsigned NOT NULL auto_increment
 messages_book_places: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_book_places: BOOK_ID int(10) NOT NULL DEFAULT '0'
 messages_book_places: CHAPTER int(10) NOT NULL DEFAULT '0'
 messages_book_places: FRAGMENT int(10) NOT NULL DEFAULT '0'
 messages_book_places: PERCENT float NOT NULL DEFAULT '0'
 messages_book_places: VOICE varchar(150) NOT NULL DEFAULT ''
 messages_book_places: SPEED float NOT NULL DEFAULT '1'
 messages_book_places: UPDATED int(10) NOT NULL DEFAULT '0'
 messages_book_places: INDEX (OWNER, BOOK_ID)
 messages_reader_casts: ID int(10) unsigned NOT NULL auto_increment
 messages_reader_casts: RUN varchar(32) NOT NULL DEFAULT ''
 messages_reader_casts: TERMINAL_ID int(10) NOT NULL DEFAULT '0'
 messages_reader_casts: OWNER varchar(50) NOT NULL DEFAULT ''
 messages_reader_casts: BOOK_ID int(10) NOT NULL DEFAULT '0'
 messages_reader_casts: CHECK_AT int(10) NOT NULL DEFAULT '0'
 messages_reader_casts: DATA mediumtext
 messages_reader_casts: INDEX (RUN)
 messages_reader_casts: INDEX (TERMINAL_ID)

 messages_push: ID int(10) unsigned NOT NULL auto_increment
 messages_push: TOKEN text
 messages_push: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_push: TERMINAL_ID int(10) NOT NULL DEFAULT '0'
 messages_push: TITLE varchar(100) NOT NULL DEFAULT ''
 messages_push: ADDED int(10) NOT NULL DEFAULT '0'
 messages_push: CHECK_AT int(10) NOT NULL DEFAULT '0'
 messages_push: SENT_AT int(10) NOT NULL DEFAULT '0'
 messages_push: LAST_ID int(10) NOT NULL DEFAULT '0'
 messages_push: LAST_COUNT int(10) NOT NULL DEFAULT '0'
 messages_push: SHOUT_ID int(10) NOT NULL DEFAULT '0'
 messages_push: SHOUT_NEW int(3) NOT NULL DEFAULT '0'
 messages_push: FAILS int(5) NOT NULL DEFAULT '0'
 messages_push: ERROR varchar(255) NOT NULL DEFAULT ''

 messages_players: ID int(10) unsigned NOT NULL auto_increment
 messages_players: TERMINAL_ID int(10) NOT NULL DEFAULT '0'
 messages_players: ITEM text
 messages_players: INDEX (TERMINAL_ID)

 messages_colors: ID int(10) unsigned NOT NULL auto_increment
 messages_colors: CHAT_KEY varchar(100) NOT NULL DEFAULT ''
 messages_colors: COLOR varchar(10) NOT NULL DEFAULT ''
 messages_colors: EMOJI varchar(100) NOT NULL DEFAULT ''

 messages_groups: ID int(10) unsigned NOT NULL auto_increment
 messages_groups: TITLE varchar(255) NOT NULL DEFAULT ''
 messages_groups: MEMBERS text
 messages_groups: NOTE text
 messages_groups: ADDED int(10) NOT NULL DEFAULT '0'

 messages_reactions: ID int(10) unsigned NOT NULL auto_increment
 messages_reactions: TARGET varchar(40) NOT NULL DEFAULT ''
 messages_reactions: WHO varchar(30) NOT NULL DEFAULT ''
 messages_reactions: EMOJI varchar(100) NOT NULL DEFAULT ''
 messages_reactions: ADDED int(10) NOT NULL DEFAULT '0'
 messages_reactions: INDEX (TARGET)

 messages_sticker_sets: ID int(10) unsigned NOT NULL auto_increment
 messages_sticker_sets: NAME varchar(64) NOT NULL DEFAULT ''
 messages_sticker_sets: TITLE text
 messages_sticker_sets: ADDED int(10) NOT NULL DEFAULT '0'

 messages_stickers: ID int(10) unsigned NOT NULL auto_increment
 messages_stickers: SET_ID int(10) NOT NULL DEFAULT '0'
 messages_stickers: POS int(10) NOT NULL DEFAULT '0'
 messages_stickers: UNIQUE_ID varchar(64) NOT NULL DEFAULT ''
 messages_stickers: FILE_ID varchar(255) NOT NULL DEFAULT ''
 messages_stickers: PICTURE_ID varchar(255) NOT NULL DEFAULT ''
 messages_stickers: SET_NAME varchar(64) NOT NULL DEFAULT ''
 messages_stickers: FILE varchar(100) NOT NULL DEFAULT ''
 messages_stickers: EMOJI varchar(255) NOT NULL DEFAULT ''
 messages_stickers: TRIES int(3) NOT NULL DEFAULT '0'
 messages_stickers: ADDED int(10) NOT NULL DEFAULT '0'
 messages_stickers: INDEX (SET_ID)
 messages_stickers: INDEX (UNIQUE_ID)
 messages_stickers: INDEX (FILE)

 messages_telegram: ID int(10) unsigned NOT NULL auto_increment
 messages_telegram: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram: CHAT_ID varchar(32) NOT NULL DEFAULT ''
 messages_telegram: NAME varchar(255) NOT NULL DEFAULT ''
 messages_telegram: MODE int(3) NOT NULL DEFAULT '1'
 messages_telegram: DELAY int(10) NOT NULL DEFAULT '5'
 messages_telegram: VOICE int(3) NOT NULL DEFAULT '1'
 messages_telegram: ROOMS int(3) NOT NULL DEFAULT '0'
 messages_telegram: SHOUT_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram: CLEAN int(3) NOT NULL DEFAULT '0'
 messages_telegram: MENU varchar(20) NOT NULL DEFAULT ''
 messages_telegram: SUMMARY_ID bigint(20) NOT NULL DEFAULT '0'
 messages_telegram: SUMMARY varchar(32) NOT NULL DEFAULT ''
 messages_telegram: SUMMARY_LAST int(10) NOT NULL DEFAULT '0'
 messages_telegram: SUMMARY_AT int(10) NOT NULL DEFAULT '0'
 messages_telegram: CURRENT_CHAT varchar(50) NOT NULL DEFAULT ''
 messages_telegram: CODE varchar(32) NOT NULL DEFAULT ''
 messages_telegram: CODE_EXPIRES int(10) NOT NULL DEFAULT '0'
 messages_telegram: COMMAND text
 messages_telegram: COMMAND_AT int(10) NOT NULL DEFAULT '0'
 messages_telegram: LINKED int(10) NOT NULL DEFAULT '0'
 messages_telegram: ERROR varchar(255) NOT NULL DEFAULT ''
 messages_telegram: CHANNEL varchar(10) NOT NULL DEFAULT ''
 messages_telegram: BOT_CHAT varchar(32) NOT NULL DEFAULT ''
 messages_telegram: ACCOUNT_CHAT varchar(32) NOT NULL DEFAULT ''
 messages_telegram: COMMAND_CHANNEL varchar(10) NOT NULL DEFAULT ''
 messages_telegram: INDEX (USER_ID)
 messages_telegram: INDEX (CHAT_ID)

 messages_account: ID int(10) unsigned NOT NULL auto_increment
 messages_account: STATE varchar(20) NOT NULL DEFAULT 'off'
 messages_account: LOGGED int(3) NOT NULL DEFAULT '0'
 messages_account: ACTION varchar(20) NOT NULL DEFAULT ''
 messages_account: VALUE varchar(255) NOT NULL DEFAULT ''
 messages_account: MESSAGE text
 messages_account: HINT varchar(255) NOT NULL DEFAULT ''
 messages_account: NAME varchar(255) NOT NULL DEFAULT ''
 messages_account: USERNAME varchar(100) NOT NULL DEFAULT ''
 messages_account: PHONE varchar(30) NOT NULL DEFAULT ''
 messages_account: FAILED_AT int(10) NOT NULL DEFAULT '0'

 messages_telegram_queue: ID int(10) unsigned NOT NULL auto_increment
 messages_telegram_queue: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: HISTORY_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: SHOUT_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: REACTION varchar(40) NOT NULL DEFAULT ''
 messages_telegram_queue: MESSAGE text
 messages_telegram_queue: RUN_AT int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: TRIES int(3) NOT NULL DEFAULT '0'
 messages_telegram_queue: ADDED int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: CHANNEL varchar(10) NOT NULL DEFAULT ''
 messages_telegram_queue: CLAIM int(10) NOT NULL DEFAULT '0'
 messages_telegram_queue: LAST varchar(10) NOT NULL DEFAULT ''
 messages_telegram_queue: INDEX (RUN_AT)

 messages_telegram_map: ID int(10) unsigned NOT NULL auto_increment
 messages_telegram_map: USER_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram_map: TG_ID bigint(20) NOT NULL DEFAULT '0'
 messages_telegram_map: CHAT varchar(50) NOT NULL DEFAULT ''
 messages_telegram_map: HISTORY_ID int(10) NOT NULL DEFAULT '0'
 messages_telegram_map: TARGET varchar(40) NOT NULL DEFAULT ''
 messages_telegram_map: DONE int(3) NOT NULL DEFAULT '0'
 messages_telegram_map: ADDED int(10) NOT NULL DEFAULT '0'
 messages_telegram_map: CHANNEL varchar(10) NOT NULL DEFAULT ''
 messages_telegram_map: INDEX (TG_ID)
 messages_telegram_map: INDEX (TARGET)
EOD;
        // before the links of both channels were separated a user had one, and so had all his messages
        $one_channel = SQLSelectOne("SHOW TABLES LIKE 'messages_telegram_map'") && !SQLSelectOne("SHOW COLUMNS FROM messages_telegram_map LIKE 'CHANNEL'");
        parent::dbInstall($data);
        if ($one_channel) {
            SQLExec("UPDATE messages_telegram SET BOT_CHAT=CHAT_ID WHERE USER_ID>0 AND CHANNEL='' AND BOT_CHAT=''");
            SQLExec("UPDATE messages_telegram SET ACCOUNT_CHAT=CHAT_ID WHERE USER_ID>0 AND CHANNEL='account' AND ACCOUNT_CHAT=''");
            SQLExec("UPDATE messages_telegram_map p JOIN messages_telegram t ON t.USER_ID=p.USER_ID SET p.CHANNEL='account' WHERE t.CHANNEL='account'");
            foreach (array('cycle_app_messages', 'cycle_app_messages_account') as $cycle) {
                setGlobal($cycle . 'Control', 'restart'); // they have the old code
            }
        }
        // stickers of the common chat had their emoji as a text, the core shows it as a caption
        SQLExec("UPDATE shouts SET MESSAGE='' WHERE MESSAGE!='' AND IMAGE LIKE '%" . MESSAGES_STICKERS_DIR . "/%'");
        $this->migrateTables();
        // ключ доступа к странице — каждому терминалу
        messagesTokenEnsureAll();
        // переписка узнаёт терминалы по ID (переименование не теряет историю): прежним записям — ID по имени
        SQLExec("UPDATE messages_history m JOIN terminals t ON t.NAME=m.TO_NAME SET m.TO_ID=t.ID WHERE m.TO_ID=0 AND m.TO_USER=0");
        SQLExec("UPDATE messages_history m JOIN terminals t ON t.NAME=m.FROM_NAME SET m.FROM_ID=t.ID WHERE m.FROM_ID=0 AND m.FROM_USER=0");
    }

    // Однократный перенос из полной версии «Терминалов» (ветка main majordomo-terminals): таблицы terminals_messages,
    // terminals_groups, terminals_colors, terminals_tokens — только если своя таблица пуста; прежние таблицы не удаляются
    // (удалить вручную после проверки)
    function migrateTables()
    {
        $tables = array('terminals_messages' => 'messages_history', 'terminals_groups' => 'messages_groups',
            'terminals_colors' => 'messages_colors', 'terminals_tokens' => 'messages_tokens');
        foreach ($tables as $old => $new) {
            if (!SQLSelectOne("SHOW TABLES LIKE '$old'")) {
                continue;
            }
            $has = SQLSelectOne("SELECT ID FROM `$new` LIMIT 1");
            if (!empty($has['ID'])) {
                continue;
            }
            $new_columns = array();
            foreach (SQLSelect("SHOW COLUMNS FROM `$new`") as $column) {
                $new_columns[] = $column['Field'];
            }
            $columns = array();
            foreach (SQLSelect("SHOW COLUMNS FROM `$old`") as $column) {
                if (in_array($column['Field'], $new_columns, true)) {
                    $columns[] = '`' . $column['Field'] . '`';
                }
            }
            if (count($columns)) {
                $list = implode(', ', $columns);
                SQLExec("INSERT INTO `$new` ($list) SELECT $list FROM `$old`");
                $count = SQLSelectOne("SELECT COUNT(*) AS TOTAL FROM `$new`");
                DebMes("Migrated $old -> $new: " . (int)$count['TOTAL'] . ' row(s)', 'app_messages');
            }
        }
    }

    // Настройки «Сообщений» из конфигурации модуля terminals — то, чего ещё нет в своей (один раз).
    // Настройки камер переносит модуль go2rtc
    function migrateSettings()
    {
        $this->getConfig();
        if (empty($this->config['MIGRATED_FROM_TERMINALS'])) {
            $rec = SQLSelectOne("SELECT DATA FROM project_modules WHERE NAME='terminals'");
            $old = !empty($rec['DATA']) ? @unserialize($rec['DATA']) : array();
            $old = is_array($old) ? $old : array();
            $moved = array();
            foreach ($old as $key => $value) {
                if (preg_match('/^MESSAGES_/', (string)$key) && !isset($this->config[$key])) {
                    $this->config[$key] = $value;
                    $moved[] = $key;
                }
            }
            $this->config['MIGRATED_FROM_TERMINALS'] = 1;
            $this->saveConfig();
            if (count($moved)) {
                DebMes('Migrated settings from terminals: ' . implode(', ', $moved), 'app_messages');
            }
        }
    }
}
