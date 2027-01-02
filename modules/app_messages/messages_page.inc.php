<?php
/*
 * Страница «Сообщения» (модуль app_messages): обмен сообщениями между терминалами.
 * Открывается на устройстве-терминале как приложение app_messages: /popup/app_messages.html
 * (или /module/app_messages.html); [#module name="app_messages"#] показывает эту же страницу во фрейме.
 *
 * Отправитель — терминал, с которого открыта страница (по ключу, из панели управления или как прежде), и (или)
 * пользователь MajorDoMo (ключ пользователя или вход на сайт); без терминала — от пользователя (ниже).
 * Чаты как в мессенджере: «Все терминалы», комнаты MajorDoMo (терминал, привязанный к комнате,
 * сам состоит в её чате), свои группы терминалов и личные чаты с каждым терминалом.
 * Можно отправить текст (с озвучкой на терминале-получателе или без), фото, видео, музыку, файл
 * и голосовое сообщение (запись в браузере по HTTPS или на localhost, иначе — выбор файла записи).
 * Доставка — messagesSend() и очередь получателя.
 *
 * Выполняется внутри app_messages::usual(&$out).
 */

global $session;

$messages_dir = 'cms/cached/terminals';
$image_ext = messagesFileExt('image');
$audio_ext = messagesFileExt('sound');
$video_ext = messagesFileExt('video');
$file_ext = messagesFileExt('file');
// предел размера: свой (картинки и звук 15 МБ, видео и файлы 50 МБ), но не больше настроек PHP
$ini_bytes = function ($value) {
    $value = trim((string)$value);
    $n = (float)$value;
    switch (strtolower(substr($value, -1))) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return (int)$n;
};
$php_limit = 0;
foreach (array('upload_max_filesize', 'post_max_size') as $ini) {
    $bytes = $ini_bytes(ini_get($ini));
    if ($bytes > 0 && ($php_limit == 0 || $bytes < $php_limit)) {
        $php_limit = $bytes;
    }
}
$limit = function ($own) use ($php_limit) {
    return ($php_limit > 0) ? min($own, $php_limit) : $own;
};
$max_media = $limit(15 * 1024 * 1024);
$max_file = $limit(50 * 1024 * 1024);
$upload_error = '';

// Кто открыл страницу: терминал этого устройства и (или) пользователь MajorDoMo.
// Терминал:
// 1) Ключ (messages_auth.inc.php): ?token=… (ссылка из карточки терминала, API) или cookie tmmsg_key —
//    страница открывается как терминал ключа, с любого адреса; адрес, сессия, ?terminal= и from= не смотрятся.
// 2) Вход в панель управления в этом браузере (AUTHORIZED в общей сессии ядра, modules/panel.class.php) —
//    от пользователя, без терминала; терминал — только если выбран под стрелкой у имени (from). Пользователь
//    не узнан (панель без пользователей) — как раньше: узнанный терминал, иначе MAIN.
// 3) Как прежде: выбранный на странице (from), из сессии (ядро пишет в неё ?terminal=) или по адресу
//    устройства; не узнан — страница закрыта, выбрать можно только терминал без «Только по ключу». Терминал с галочкой «Только по ключу» так не открывается
//    и в выборе его нет — это закрывает подмену по адресу (обратный прокси), сессии и ?terminal=.
// Затем «Контроль доступа» (правила безопасности) своего терминала: не пускает — страница закрыта.
// Пользователь — пишет от своего имени:
// 1) ключ пользователя (настройки «Сообщений»): ?token=… или cookie tmmsg_user;
// 2) вход на сайт MajorDoMo в этом браузере (SITE_USER_ID) — если у пользователя есть пароль
//    или открыта панель управления (без пароля ядро входит пользователем само, это ничего не доказывает).
// Пользователь узнан, а терминал — нет (или он «Только по ключу», или закрыт правилами): страница открывается
// от пользователя, без терминала — его личные чаты, группы, комнаты, чаты MajorDoMo.
$me = array();
$me_user = array();
$by_key = false;
$user_by_key = false;
$as_admin = false;
$lock = '';
// theme of MajorDoMo now ("auto" goes by the clock of the server); '' - the core does not tell
$md_theme = defined('MJ_THEME') ? MJ_THEME : (defined('SETTINGS_THEME') ? SETTINGS_THEME : '');
if ($md_theme != 'dark' && $md_theme != 'light') {
    $md_theme = '';
}
// one-time code (opened from the Telegram Mini App): the key goes to the cookie, the code - out of the address.
// A code that does not work any more changes nothing: this browser may have its own key
if (gr('enter') != '' && !gr('ajax') && gr('mode') == '' && !headers_sent()) {
    $key = messagesLoginUse(strtolower(trim((string)gr('enter'))));
    if ($key != '') {
        messagesTokenCookie($key, 'tmmsg_user');
    }
    $query = $_GET;
    unset($query['enter'], $query['token']);
    header('Cache-Control: no-store');
    header('Location: ' . strtok((string)$_SERVER['REQUEST_URI'], '?') . (count($query) ? '?' . http_build_query($query) : ''));
    exit;
}
$url_key = strtolower(trim((string)gr('token')));
$terminal_cookie = !empty($_COOKIE['tmmsg_key']) ? (string)$_COOKIE['tmmsg_key'] : '';
$user_cookie = !empty($_COOKIE['tmmsg_user']) ? (string)$_COOKIE['tmmsg_user'] : '';
if ($url_key != '') {
    // ссылка с ключом терминала или пользователя: ключ — в свою cookie
    $me = messagesTokenFind($url_key);
    if (!empty($me['ID'])) {
        $by_key = true;
        messagesTokenCookie($url_key);
    } else {
        $me_user = messagesUserTokenFind($url_key);
        if (!empty($me_user['ID'])) {
            $user_by_key = true;
            messagesTokenCookie($url_key, 'tmmsg_user');
        } else {
            $lock = 'bad_key';
        }
    }
    // страница по ссылке с ключом: ключ — в cookie, из адресной строки и истории — убрать
    if ($lock == '' && !gr('ajax') && gr('mode') == '' && !headers_sent()) {
        $query = $_GET;
        unset($query['token']);
        $uri = strtok((string)$_SERVER['REQUEST_URI'], '?');
        header('Location: ' . $uri . (count($query) ? '?' . http_build_query($query) : ''));
        exit;
    }
}
// ключ в cookie больше не действует (пересоздан, терминал или пользователь удалён): убрать, дальше — как без ключа
if (!$by_key && $lock == '' && $terminal_cookie != '') {
    $me = messagesTokenFind($terminal_cookie);
    if (!empty($me['ID'])) {
        $by_key = true;
    } else {
        messagesTokenCookie('');
    }
}
if (!$user_by_key && $lock == '' && $user_cookie != '') {
    $me_user = messagesUserTokenFind($user_cookie);
    if (!empty($me_user['ID'])) {
        $user_by_key = true;
    } else {
        messagesTokenCookie('', 'tmmsg_user');
    }
}
// вход на сайт пользователем без пароля не принят — для пояснения на закрытой странице
$site_user_no_password = '';
if (empty($me_user['ID']) && $lock == '' && is_object($session) && !empty($session->data['SITE_USER_ID'])) {
    $site_user = SQLSelectOne("SELECT * FROM users WHERE ID=" . (int)$session->data['SITE_USER_ID']);
    if (!empty($site_user['ID']) && (messagesUserHasPassword($site_user) || !empty($session->data['AUTHORIZED']))) {
        $me_user = $site_user;
    } elseif (!empty($site_user['ID'])) {
        $site_user_no_password = ($site_user['NAME'] != '') ? $site_user['NAME'] : $site_user['USERNAME'];
    }
}
if (!$by_key && $lock == '') {
    // как прежде: from, сессия, адрес устройства
    $found = array();
    if (gr('from') != '') {
        $found = messagesTerminal(gr('from'));
    }
    if (empty($found['ID']) && is_object($session) && !empty($session->data['TERMINAL'])) {
        $found = messagesTerminal($session->data['TERMINAL']);
    }
    if (empty($found['ID']) && !empty($_SERVER['REMOTE_ADDR'])) {
        $list = getTerminalsByHost($_SERVER['REMOTE_ADDR'], 1);
        $found = !empty($list[0]['ID']) ? $list[0] : array();
    }
    if (is_object($session) && !empty($session->data['AUTHORIZED'])) {
        // панель управления: от пользователя; терминал — только выбранный под стрелкой (from)
        $as_admin = true;
        $me = (gr('from') != '') ? messagesTerminal(gr('from')) : array();
        if (empty($me['ID']) && empty($me_user['ID'])) {
            // пользователя нет — как раньше: узнанный терминал, иначе MAIN
            $me = $found;
        }
        if (empty($me['ID']) && empty($me_user['ID'])) {
            $list = getTerminalsByName('MAIN', 1);
            $me = !empty($list[0]['ID']) ? $list[0] : SQLSelectOne("SELECT * FROM terminals ORDER BY ID LIMIT 1");
        }
    } elseif (!empty($found['ID']) && messagesTokenRequired($found['ID'])) {
        // без ключа этот терминал не открывается: пользователь — без терминала, иначе страница закрыта
        if (empty($me_user['ID'])) {
            $lock = 'need_key';
        }
    } else {
        $me = $found;
    }
}
// Правила безопасности ядра смотрят терминал и пользователя в сессии: на время запроса в ней — эти.
// Вход по ключу терминала записывается в сессию насовсем (правила ядра на этом устройстве видят проверенный
// терминал); иначе сессия в конце запроса возвращается как была. Ключ пользователя на сайт не входит:
// пользователь в сессии — только на время запроса
$session_saved = array();
foreach (array('TERMINAL', 'SITE_USER_ID', 'SITE_USERNAME') as $k) {
    $session_saved[$k] = (is_object($session) && isset($session->data[$k])) ? $session->data[$k] : null;
}
$restore_user = function () use (&$session, $session_saved) {
    foreach (array('SITE_USER_ID', 'SITE_USERNAME') as $k) {
        if ($session_saved[$k] === null) {
            unset($session->data[$k]);
        } else {
            $session->data[$k] = $session_saved[$k];
        }
    }
};
$finish_session = function () use (&$session, &$by_key, &$user_by_key, $session_saved, $restore_user) {
    if (!is_object($session)) {
        return;
    }
    if (!$by_key) {
        if ($session_saved['TERMINAL'] === null) {
            unset($session->data['TERMINAL'], $session->data['TERMINAL_ID']);
        } else {
            $session->data['TERMINAL'] = $session_saved['TERMINAL'];
        }
    }
    if ($user_by_key) {
        $restore_user();
    }
    if (method_exists($session, 'save')) {
        $session->save();
    }
};
if ($user_by_key && is_object($session)) {
    $session->data['SITE_USER_ID'] = (int)$me_user['ID'];
    $session->data['SITE_USERNAME'] = $me_user['USERNAME'];
}
if (!empty($me['ID']) && is_object($session)) {
    $session->data['TERMINAL'] = $me['NAME'];
    unset($session->data['TERMINAL_ID']);
    if (function_exists('checkAccess') && !checkAccess('terminal', $me['ID'])) {
        // терминал закрыт правилами: пользователь — без терминала, иначе страница закрыта
        $me = array();
        $by_key = false;
        $as_admin = false;
        if (empty($me_user['ID'])) {
            $lock = 'rules';
        }
    }
}
// Nobody is recognized (no key, no sign-in, an unknown address): the page is closed. Terminals without
// "Only with the key" can be chosen, no chats are shown before that
$choose = array();
if ($lock == '' && !$as_admin && empty($me['ID']) && empty($me_user['ID'])) {
    foreach (SQLSelect("SELECT t.ID, t.NAME, t.TITLE FROM terminals t JOIN messages_tokens k ON k.TERMINAL_ID=t.ID WHERE k.REQUIRED=0 ORDER BY t.TITLE") as $t) {
        $query = $_GET;
        unset($query['token']);
        $query['from'] = $t['NAME'];
        $choose[] = array('URL' => htmlspecialchars(strtok((string)$_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($query), ENT_QUOTES, 'UTF-8'),
            'TITLE' => htmlspecialchars($t['TITLE'] != '' ? $t['TITLE'] : $t['NAME'], ENT_QUOTES, 'UTF-8'));
    }
    $lock = count($choose) ? 'choose' : 'unknown';
}
// выход с устройства (who=user — пользователя): ключ из cookie — убрать; дальше страница узнаёт как без ключа
if (gr('mode') == 'logout') {
    if (gr('who') == 'user') {
        messagesTokenCookie('', 'tmmsg_user');
    } else {
        messagesTokenCookie('');
        $by_key = false;
    }
    $finish_session();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => 1));
    exit;
}
// страница закрыта: API получает ошибку, страница — только пояснение, без чатов и переписки
if ($lock != '') {
    $finish_session();
    if (gr('ajax')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('sent' => 0, 'ok' => 0, 'error' => ($lock == 'rules') ? 'rules' : 'key'));
        exit;
    }
    $out['LOCK'] = $lock;
    $out['LOCK_CHOOSE'] = $choose;
    $out['LOCK_USER_NOTE'] = (in_array($lock, array('need_key', 'choose', 'unknown'), true) && $site_user_no_password != '')
        ? sprintf(messagesLang('MESSAGES_LOCK_NO_PASSWORD'), htmlspecialchars($site_user_no_password, ENT_QUOTES, 'UTF-8')) : '';
    $out['ME_NAME'] = '';
    $out['ME_TITLE'] = '';
    $out['ALL_TERMINALS'] = array();
    foreach (array('CONVERSATION_JSON', 'CHATS_JSON') as $k) {
        $out[$k] = '[]';
    }
    foreach (array('TITLES_JSON', 'STATUS_JSON', 'COLORS_JSON', 'EMOJIS_JSON', 'REACTIONS_JSON', 'MORE_JSON', 'AVATARS_JSON', 'PINS_JSON', 'MUTES_JSON') as $k) {
        $out[$k] = '{}';
    }
    $out['USER_NAME_JSON'] = $out['GEO_TILES_JSON'] = '""';
    $out['GEO_YANDEX'] = $out['GEO_ZOOM'] = $out['SPEECH'] = $out['SPEECH_SEND'] = 0;
    $out['SPEECH_LANG'] = '';
    $out['GEO_LOGO'] = 'en';
    $out['ME_USER_KEY'] = '';
    $out['USER_BY_KEY'] = 0;
    $out['WS_EXTERNAL_JSON'] = '""';
    $out['CAM_VIEWER_JS'] = '';
    $out['MUSIC_FADE'] = '0';
    $out['CAM_VIEWER_TEXTS'] = '';
    $out['WS_PORT'] = '';
    $out['MAX_MEDIA_MB'] = 15;
    $out['MAX_FILE_MB'] = 50;
    return;
}

// Запросы страницы (ajax, mode) — короткие, но некоторые ждут сеть (снимки камер, доставка устройствам).
// Файл сессии ядра заперт до конца запроса, и остальные запросы этой страницы (обновление, снимки,
// отправка) стояли бы в очереди за ним. Сессию сохраняем и закрываем сразу; в памяти её данные остаются
// до конца запроса (правила безопасности смотрят их)
if (gr('ajax') || gr('mode') != '') {
    $session_now = is_object($session) ? $session->data : null;
    $finish_session();
    if (function_exists('session_write_close') && session_id()) {
        session_write_close();
    }
    if (is_object($session)) {
        $session->data = $session_now;
    }
}
// Ответ браузеру сейчас, а работа (доставка устройствам) — дальше, уже без него: отправка не ждёт
// медленные или выключенные устройства. Content-Length и Connection: close — браузер получает ответ
// целиком; под PHP-FPM — fastcgi_finish_request()
$respond_now = function ($data) {
    ignore_user_abort(true);
    $json = json_encode($data);
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($json));
        header('Connection: close');
        header('Content-Encoding: none');
    }
    echo $json;
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
};
// после записи сообщения в переписку — ответить сразу (messagesSend, опция after_record)
$responded = false;
$answer_after_record = function ($extra = array()) use (&$responded, $respond_now) {
    return function ($sent) use (&$responded, $respond_now, $extra) {
        if ($sent > 0 && !$responded) {
            $responded = true;
            $respond_now(array_merge(array('sent' => $sent, 'error' => ''), $extra));
        }
    };
};

// сохранить загруженный файл в cms/cached/terminals; вернуть путь от веб-корня или ''
// (ошибка — в $upload_error: too_big, type, upload)
$save_upload = function ($field, $allowed, $max_size) use ($messages_dir, &$upload_error) {
    if (empty($_FILES[$field]) || (isset($_FILES[$field]['error']) && $_FILES[$field]['error'] == UPLOAD_ERR_NO_FILE)) {
        return '';
    }
    $error = isset($_FILES[$field]['error']) ? (int)$_FILES[$field]['error'] : UPLOAD_ERR_OK;
    if ($error == UPLOAD_ERR_INI_SIZE || $error == UPLOAD_ERR_FORM_SIZE) {
        $upload_error = 'too_big';
        return '';
    }
    if ($error != UPLOAD_ERR_OK || empty($_FILES[$field]['tmp_name']) || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
        $upload_error = 'upload';
        return '';
    }
    if ((int)$_FILES[$field]['size'] <= 0 || (int)$_FILES[$field]['size'] > $max_size) {
        $upload_error = 'too_big';
        return '';
    }
    $ext = strtolower(pathinfo((string)$_FILES[$field]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowed, true)) {
        $upload_error = 'type';
        return '';
    }
    $dir = ROOT . $messages_dir;
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    // старые файлы удаляются вместе с сообщениями (messagesCleanup, раз в сутки)
    $name = md5(uniqid('', true) . mt_rand()) . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $dir . '/' . $name)) {
        $upload_error = 'upload';
        return '';
    }
    return $messages_dir . '/' . $name;
};
// имя файла для показа: без пути и управляющих символов, не длиннее 120 символов
$upload_name = function ($field) {
    $name = isset($_FILES[$field]['name']) ? (string)$_FILES[$field]['name'] : '';
    $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '', basename(str_replace('\\', '/', $name)));
    if (function_exists('mb_substr') && mb_strlen($name, 'UTF-8') > 120) {
        $name = mb_substr($name, 0, 120, 'UTF-8');
    }
    return $name;
};

// все терминалы: имя => запись
$all_terminals = array();
// администратор смотрит страницу от имени другого терминала (не MAIN): терминал не отмечается в сети,
// его входящие не помечаются доставленными и прочитанными
$peek = $as_admin && !empty($me['NAME']) && strcasecmp($me['NAME'], 'MAIN') != 0;
// страница открыта — терминал в сети: отметить активность, как shoutbox и command.php (не чаще раза в минуту)
if (!$peek && gr('mode') != 'app_unread' && !empty($me['ID']) && (empty($me['LATEST_ACTIVITY']) || strtotime($me['LATEST_ACTIVITY']) < time() - 60)) {
    $activity = array('ID' => (int)$me['ID'], 'LATEST_ACTIVITY' => date('Y-m-d H:i:s'), 'IS_ONLINE' => 1);
    SQLUpdate('terminals', $activity);
}
foreach (SQLSelect("SELECT ID, NAME, TITLE, LOCATION_ID, LATEST_ACTIVITY, IS_ONLINE FROM terminals ORDER BY TITLE") as $t) {
    // «Контроль доступа» терминала-получателя: не пускает этот терминал (пользователя, время) — его не видно,
    // ни в личных чатах, ни в составе комнат и групп, и сообщения от этого терминала ему не уходят
    if (!empty($me['ID']) && $t['NAME'] != $me['NAME'] && function_exists('checkAccess') && !checkAccess('terminal', $t['ID'])) {
        continue;
    }
    $all_terminals[$t['NAME']] = $t;
}
$me_name = !empty($me['ID']) ? $me['NAME'] : '';
// переписка хранит ID терминалов (FROM_ID, TO_ID): после переименования история остаётся; имена — текущие.
// HIDE_TO / HIDE_FROM — получатель / отправитель очистил историю у себя
$me_id = !empty($me['ID']) ? (int)$me['ID'] : 0;
$id_names = array();
foreach (SQLSelect("SELECT ID, NAME FROM terminals") as $t) {
    $id_names[(int)$t['ID']] = $t['NAME'];
}
// пользователь MajorDoMo (по ключу или вход на сайт, см. выше): пишет от своего имени (как в общем чате);
// его личные сообщения (TO_USER) видны на любой странице, где он узнан
$user_id = !empty($me_user['ID']) ? (int)$me_user['ID'] : 0;
// пользователи MajorDoMo: ID => запись (имя, цвет, аватар) — личные чаты и участники групп (user:ID)
$all_users = array();
foreach (SQLSelect("SELECT ID, NAME, USERNAME, COLOR, AVATAR FROM users ORDER BY NAME") as $u) {
    $all_users[(int)$u['ID']] = $u;
}
if (!isset($all_users[$user_id])) {
    $user_id = 0;
}
$me_user_key = $user_id ? 'user:' . $user_id : '';
// из панели управления от пользователя (без терминала): пометка к сообщениям — «Admin (из панели управления)»
$from_note = ($as_admin && $me_name == '' && $user_id) ? messagesLang('MESSAGES_FROM_PANEL') : '';
// строки, адресованные мне (терминалу или пользователю) и отправленные мной; нет ни того, ни другого — ничьи
$to_me = array();
$from_me = array();
if ($me_id) {
    $to_me[] = "TO_ID=$me_id";
    $from_me[] = "(FROM_ID=$me_id AND FROM_USER=0)";
}
if ($user_id) {
    $to_me[] = "TO_USER=$user_id";
    $from_me[] = "FROM_USER=$user_id";
}
$to_me_sql = count($to_me) ? '(' . implode(' OR ', $to_me) . ')' : '0';
$from_me_sql = count($from_me) ? '(' . implode(' OR ', $from_me) . ')' : '0';
// страницу открыл кто-то: терминал или пользователь без терминала — можно писать и читать переписку
$can_write = ($me_name != '' || $user_id);
// свои ключи участника групп: терминал и пользователь
$me_keys = array_values(array_filter(array($me_name, $me_user_key)));
$is_member = function ($members) use ($me_keys) {
    return count(array_intersect($me_keys, $members)) > 0;
};
$mine_sql = "(($to_me_sql AND HIDE_TO=0) OR ($from_me_sql AND HIDE_FROM=0))";
$term_id = function ($name) use ($all_terminals) {
    return isset($all_terminals[$name]) ? (int)$all_terminals[$name]['ID'] : 0;
};
// собеседник личного чата: условие на поля FROM_* / TO_* (term:ИМЯ, user:ID, system)
$party_sql = function ($key, $side) use ($term_id) {
    if (strpos($key, 'user:') === 0) {
        return "{$side}_USER=" . (int)substr($key, 5);
    }
    if ($key == 'system') {
        return "{$side}_ID=0 AND {$side}_USER=0";
    }
    return "{$side}_ID=" . $term_id(substr($key, 5)) . " AND {$side}_USER=0";
};

// своя группа: участники — имена терминалов и пользователи (user:ID), JSON; удалённых пропускаем
$member_ok = function ($name) use ($all_terminals, $all_users) {
    return is_string($name) && (isset($all_terminals[$name]) || (strpos($name, 'user:') === 0 && isset($all_users[(int)substr($name, 5)])));
};
$group_members = function ($group) use ($member_ok) {
    $members = json_decode((string)$group['MEMBERS'], true);
    $result = array();
    foreach ((array)$members as $name) {
        if ($member_ok($name) && !in_array($name, $result, true)) {
            $result[] = $name;
        }
    }
    return $result;
};
// имя компьютера — автор сообщений дома в общем чате (как в shoutbox)
$computer_name = (defined('SETTINGS_GENERAL_ALICE_NAME') && SETTINGS_GENERAL_ALICE_NAME != '') ? SETTINGS_GENERAL_ALICE_NAME
    : (defined('LANG_DEFAULT_COMPUTER_NAME') ? LANG_DEFAULT_COMPUTER_NAME : 'MajorDoMo');

// чаты этого терминала: key, type (everyone|all|house|shoutroom|room|group|term), title, members;
// readonly — писать нельзя (не выполнен вход), text_only — только текст
$chats = array();
// saved: own notes and files, of the user or, without one, of the terminal
if ($can_write) {
    $chats[] = array('key' => 'saved', 'type' => 'saved', 'title' => messagesLang('MESSAGES_SAVED'), 'members' => array($me_user_key != '' ? $me_user_key : $me_name));
}
// everyone: all terminals and all users
$everyone = array_keys($all_terminals);
foreach ($all_users as $uid => $u) {
    $everyone[] = 'user:' . $uid;
}
if (count(array_diff($everyone, $me_keys))) {
    $chats[] = array('key' => 'everyone', 'type' => 'everyone', 'title' => messagesLang('MESSAGES_EVERYONE'), 'members' => $everyone);
}
if (count($all_terminals) > 1 || $me_name == '') {
    $chats[] = array('key' => 'all', 'type' => 'all', 'title' => messagesLang('MESSAGES_ALL'), 'members' => array_keys($all_terminals));
}
// общий чат MajorDoMo (shoutbox): сообщение — команда дому, как из чата (say от пользователя),
// ответ дома приходит сюда же и звучит на этом терминале
$chats[] = array('key' => 'house', 'type' => 'house', 'title' => $computer_name, 'members' => array(),
    'readonly' => $user_id ? 0 : 1, 'text_only' => 1);
// публичные комнаты чата MajorDoMo (shoutrooms): переписка людей, без команд и озвучки
$shout_rooms = array();
$has_rooms = SQLSelectOne("SHOW TABLES LIKE 'shoutrooms'");
if (!empty($has_rooms)) {
    $shout_rooms = SQLSelect("SELECT shoutrooms.ID, shoutrooms.TITLE, shoutrooms.ADDED, users.NAME AS USER_NAME FROM shoutrooms"
        . " LEFT JOIN users ON users.ID=shoutrooms.ADDED_BY WHERE shoutrooms.IS_PUBLIC=1 ORDER BY shoutrooms.PRIORITY DESC, shoutrooms.TITLE");
}
foreach ($shout_rooms as $room) {
    // кто и когда создал комнату — для карточки
    $created = (!empty($room['ADDED']) && strtotime($room['ADDED']) > 0) ? date('d.m.Y', strtotime($room['ADDED'])) : '';
    $chats[] = array('key' => 'shout:' . $room['ID'], 'type' => 'shoutroom', 'title' => $room['TITLE'], 'members' => array(),
        'readonly' => $user_id ? 0 : 1, 'text_only' => 1,
        'created_by' => (string)$room['USER_NAME'], 'created' => $created);
}
// «Камеры» (go2rtc, модуль go2rtc): потоки, видимые этому терминалу или пользователю (права —
// в настройках «Сообщений»; администратор видит все). Чат — пульт: сетка снимков, просмотр, показ на терминалах,
// снимок в чат, ссылка для внешнего просмотра (WebTorrent)
$cam_admin = $as_admin || (!empty($me_user['IS_ADMIN']));
$my_cameras = ($can_write && messagesGo2rtcEnabled()) ? messagesCamerasFor($me_name, $user_id, $cam_admin) : array();
// временный доступ (ссылка «участникам чата», модуль go2rtc): только смотреть — снимки и видео,
// без «Показать на…», «Снимок в чат» и ссылок; в чате «Камеры» — с отметкой «до …»
$link_cameras = ($can_write && messagesGo2rtcEnabled()) ? messagesCamLinkCameras($me_keys) : array();
foreach ($link_cameras as $name => $until) {
    if (in_array($name, $my_cameras, true) || !messagesGo2rtcHas($name)) {
        unset($link_cameras[$name]);
    }
}
$view_cameras = array_merge($my_cameras, array_keys($link_cameras));
if (count($view_cameras)) {
    $go2rtc_cfg = messagesGo2rtcConfig();
    $shares = messagesGo2rtcShares();
    $cameras = array();
    foreach ($my_cameras as $name) {
        $cameras[] = array('name' => $name, 'shared' => isset($shares[$name]) ? (int)$shares[$name] : 0);
    }
    foreach ($link_cameras as $name => $until) {
        $cameras[] = array('name' => $name, 'shared' => 0, 'until' => $until);
    }
    // снимки — браузер берёт прямо у go2rtc (api/frame.jpeg, свежий кадр), если у API нет пароля: пароль API
    // браузеру не отдаём. Не загрузилось (вне дома, страница по HTTPS) — через сервер (mode=cam_frame)
    $frame_base = ($go2rtc_cfg['user'] == '' && $go2rtc_cfg['password'] == '') ? messagesGo2rtcDeviceBase() : '';
    $chats[] = array('key' => 'cameras', 'type' => 'cameras', 'title' => messagesLang('MESSAGES_CAMERAS'), 'members' => array(),
        'readonly' => 1, 'cameras' => $cameras, 'webtorrent' => $go2rtc_cfg['webtorrent'] ? 1 : 0, 'frame_base' => $frame_base);
}
// "Music" (the yamusic module): playlists, listening on the page, playing on terminals, sending to a chat
$this->getConfig();
// exceptions are of the user, without one - of the terminal; the control panel without a user has none
$access_who = $user_id ? 'user:' . $user_id : ($as_admin ? '' : 'terminal:' . $me_id);
$access_has = function ($kind, $check = null) use ($access_who, $can_write, $user_id, $cam_admin) {
    return $can_write && messagesAccessHas($this->config, $access_who, $kind, $user_id, $cam_admin, $check);
};
$music_on = $access_has('music', 'messagesMusicAllowed');
if ($music_on) {
    $chats[] = array('key' => 'music', 'type' => 'music', 'title' => messagesLang('MESSAGES_MUSIC'), 'members' => array(),
        'readonly' => 1,
        'terminals' => array_values(array_filter(messagesMusicTerminals(), function ($t) use ($all_terminals) {
            return isset($all_terminals[$t['name']]);
        })));
}
// "Charts" (the charts module): saved charts, a picture of a chart to a chat
$charts_on = $access_has('charts', 'messagesChartsAllowed');
if ($charts_on) {
    $chats[] = array('key' => 'charts', 'type' => 'charts', 'title' => messagesLang('MESSAGES_CHARTS'), 'members' => array(),
        'readonly' => 1, 'charts' => messagesChartsList(), 'draw' => messagesChartsCanDraw() ? 1 : 0);
}
// "RSS" (the rss_channels module): news, a link to a chat
$rss_on = $access_has('rss', 'messagesRssAllowed');
if ($rss_on) {
    $chats[] = array('key' => 'rss', 'type' => 'rss', 'title' => messagesLang('MESSAGES_RSS'), 'members' => array(), 'readonly' => 1) + messagesRssChat();
}
// "Yandex devices" (the yadevices module): states and control
$yandex_on = $access_has('yandex', 'messagesYandexAllowed');
if ($yandex_on) {
    $chats[] = array('key' => 'yandex', 'type' => 'yandex', 'title' => messagesLang('MESSAGES_YANDEX'), 'members' => array(), 'readonly' => 1,
        'total' => messagesYandexCount());
}
// Tuya devices (the tuya module): states and control
$tuya_on = $access_has('tuya', 'messagesTuyaAllowed');
if ($tuya_on) {
    $chats[] = array('key' => 'tuya', 'type' => 'tuya', 'title' => messagesLang('MESSAGES_TUYA'), 'members' => array(), 'readonly' => 1,
        'total' => messagesTuyaCount());
}
// "MQTT devices": those that describe themselves to the broker
$mqttd_on = $access_has('mqttd', 'messagesMqttdAllowed');
if ($mqttd_on) {
    $chats[] = array('key' => 'mqttd', 'type' => 'mqttd', 'title' => messagesLang('MESSAGES_MQTTD'), 'members' => array(), 'readonly' => 1,
        'total' => messagesMqttdCount());
}
// Keenetic routers (the keenetic module): the network of the house
$keenetic_on = $access_has('keenetic', 'messagesKeeneticAllowed');
if ($keenetic_on) {
    $chats[] = array('key' => 'keenetic', 'type' => 'keenetic', 'title' => messagesLang('MESSAGES_KN'), 'members' => array(), 'readonly' => 1);
}
// The MQTT broker: topics and values
$mqtt_on = $access_has('mqtt', 'messagesMqttAllowed');
if ($mqtt_on) {
    $chats[] = array('key' => 'mqtt', 'type' => 'mqtt', 'title' => messagesLang('MESSAGES_MQ'), 'members' => array(), 'readonly' => 1, 'way' => messagesMqttWay($this->config),
        'topics' => messagesMqttFilter($this->config), 'write' => !$peek && $access_has('mqtt_write', 'messagesMqttCanWrite') ? 1 : 0);
}
// "Reader": books and texts read aloud by the TTS modules
$reader_on = $access_has('reader', 'messagesReaderAllowed');
if ($reader_on) {
    $chats[] = array('key' => 'reader', 'type' => 'reader', 'title' => messagesLang('MESSAGES_READER'), 'members' => array(), 'readonly' => 1,
        'total' => messagesReaderCount(($me_name != '') ? 'terminal:' . $me_id : $me_user_key), 'terminals' => messagesMusicTerminals());
}
// devices and networks nearby: heard by the phone itself, the page shows the chats only in the Android app
// "This device": the app tells about the phone, a browser about itself
foreach (array('bluetooth' => 'MESSAGES_BT', 'wifi' => 'MESSAGES_WIFI', 'net' => 'MESSAGES_NET', 'cell' => 'MESSAGES_CELL', 'device' => 'MESSAGES_DEV') as $tool => $tool_title) {
    if ($access_has($tool)) {
        $chats[] = array('key' => $tool, 'type' => $tool, 'title' => messagesLang($tool_title), 'members' => array(), 'readonly' => 1);
    }
}
// "Location": where the users are, in browsers too
$geo_on = $access_has('geo', 'messagesGeoAllowed');
if ($geo_on) {
    $chats[] = array('key' => 'geo', 'type' => 'geo', 'title' => messagesLang('MESSAGES_GEO'), 'members' => array(), 'readonly' => 1);
}
// rooms: the terminals of the room and all users
$rooms = SQLSelect("SELECT ID, TITLE FROM locations ORDER BY PRIORITY DESC, TITLE");
foreach ($rooms as $room) {
    $members = array();
    foreach ($all_terminals as $name => $t) {
        if ((int)$t['LOCATION_ID'] == (int)$room['ID']) {
            $members[] = $name;
        }
    }
    $terminals = count($members);
    foreach ($all_users as $uid => $u) {
        $members[] = 'user:' . $uid;
    }
    // nobody to write to - read only
    $empty = count(array_diff($members, $me_keys)) ? 0 : 1;
    $chats[] = array('key' => 'room:' . $room['ID'], 'type' => 'room', 'title' => $room['TITLE'], 'members' => $members,
        'readonly' => $empty, 'empty' => $empty, 'terminals' => $terminals);
}
// свои группы: видны участникам (терминалу или пользователю; если никто не узнан — все)
foreach (SQLSelect("SELECT * FROM messages_groups ORDER BY TITLE") as $group) {
    $members = $group_members($group);
    if (!$can_write || $is_member($members)) {
        $chats[] = array('key' => 'group:' . $group['ID'], 'type' => 'group', 'title' => $group['TITLE'], 'members' => $members,
            'note' => (isset($group['NOTE']) && is_string(json_decode($group['NOTE'], true))) ? json_decode($group['NOTE'], true) : '');
    }
}
// личные чаты со всеми терминалами
foreach ($all_terminals as $name => $t) {
    if ($name != $me_name) {
        $chats[] = array('key' => 'term:' . $name, 'type' => 'term', 'title' => $t['TITLE'], 'members' => array($name));
    }
}
// личные чаты с пользователями MajorDoMo (кроме себя)
foreach ($all_users as $uid => $u) {
    if ($uid != $user_id) {
        $chats[] = array('key' => 'user:' . $uid, 'type' => 'user', 'title' => $u['NAME'] != '' ? $u['NAME'] : $u['USERNAME'],
            'members' => array('user:' . $uid), 'username' => (string)$u['USERNAME']);
    }
}
// «Система»: личные сообщения не от терминала (сценарий, карточка терминала без отправителя или с текстом
// вместо терминала) — только чтение; есть, только если такие сообщения есть
if ($can_write) {
    $system = SQLSelectOne("SELECT ID FROM messages_history WHERE CHAT='' AND $to_me_sql AND FROM_ID=0 AND FROM_USER=0 AND HIDE_TO=0 LIMIT 1");
    if (!empty($system['ID'])) {
        $chats[] = array('key' => 'system', 'type' => 'system', 'title' => messagesLang('MESSAGES_SYSTEM_CHAT'), 'members' => array(),
            'readonly' => 1, 'text_only' => 1);
    }
}
// свои аватарки (общие для всех устройств): ключ чата => цвет #rrggbb и эмодзи.
// Эмодзи хранится в JSON (\uXXXX): таблицы в utf8 4-байтовые символы не принимают
$colors = array();
$emojis = array();
foreach (SQLSelect("SELECT * FROM messages_colors") as $row) {
    if ($row['COLOR'] != '') {
        $colors[$row['CHAT_KEY']] = $row['COLOR'];
    }
    $emoji = (isset($row['EMOJI']) && $row['EMOJI'] != '') ? json_decode($row['EMOJI'], true) : '';
    if (is_string($emoji) && $emoji != '') {
        $emojis[$row['CHAT_KEY']] = $emoji;
    }
}
// пользователи: цвет из MajorDoMo, если свой не выбран; аватар — картинка из cms/avatars
foreach ($all_users as $uid => $u) {
    if (!isset($colors['user:' . $uid]) && preg_match('/^#[0-9a-f]{6}$/i', trim((string)$u['COLOR']))) {
        $colors['user:' . $uid] = trim($u['COLOR']);
    }
}
foreach ($chats as $i => $chat) {
    $chats[$i]['color'] = isset($colors[$chat['key']]) ? $colors[$chat['key']] : '';
}
$user_avatars = array();
foreach ($all_users as $uid => $u) {
    if ($u['AVATAR'] != '' && is_file(ROOT . 'cms/avatars/' . basename($u['AVATAR']))) {
        $user_avatars['user:' . $uid] = ROOTHTML . 'cms/avatars/' . rawurlencode(basename($u['AVATAR']));
    }
}
// эмодзи-аватарка — у терминалов, пользователей, комнат, своих групп и чатов MajorDoMo (у «Все терминалы» — свой значок)
$emoji_allowed = function ($key) {
    return (bool)preg_match('/^(term:.+|user:\d+|room:\d+|group:\d+|house|cameras|music|charts|rss|yandex|tuya|mqttd|keenetic|mqtt|reader|bluetooth|wifi|net|cell|geo|device|shout:\d+)$/', $key);
};
// статус терминалов: в сети, на связи, последняя активность
$statuses = array();
foreach ($all_terminals as $name => $t) {
    $statuses[$name] = messagesTerminalStatus($t);
}

$find_chat = function ($key) use (&$chats) {
    foreach ($chats as $chat) {
        if ($chat['key'] === $key) {
            return $chat;
        }
    }
    return array();
};

$json_out = function ($data) use ($finish_session) {
    $finish_session();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
};

// code for opening the page of this user in the browser
if (gr('mode') == 'browser_code') {
    $json_out(array('code' => ($user_by_key && $_SERVER['REQUEST_METHOD'] == 'POST') ? messagesLoginCreate($user_id) : '', 'ttl' => MESSAGES_LOGIN_TTL));
}

// pin a chat to the top of the list or unpin it
$pin_owner = ($me_name != '') ? 'terminal:' . $me_id : $me_user_key;
if (gr('mode') == 'pin') {
    $key = (string)gr('chat');
    $ok = $can_write && $_SERVER['REQUEST_METHOD'] == 'POST' && $find_chat($key) && messagesPinSet($pin_owner, $key, gr('on', 'int'));
    if ($ok) {
        // other devices with the same key
        messagesNotify($me_name != '' ? $me_name : $me_user_key, array());
    }
    $json_out(array('ok' => $ok ? 1 : 0, 'pins' => messagesPins($pin_owner)));
}
// notifications of a chat off and on
if (gr('mode') == 'mute') {
    $key = (string)gr('chat');
    $ok = $can_write && $_SERVER['REQUEST_METHOD'] == 'POST' && $find_chat($key) && messagesMuteSet($pin_owner, $key, gr('on', 'int'));
    if ($ok) {
        messagesNotify($me_name != '' ? $me_name : $me_user_key, array());
    }
    $json_out(array('ok' => $ok ? 1 : 0, 'mutes' => messagesMutes($pin_owner)));
}

// аватарка чата: цвет и/или эмодзи — меняется то, что передано (пусто — по умолчанию)
if (gr('mode') == 'set_color') {
    $key = (string)gr('chat');
    $ok = 0;
    if ($find_chat($key) || $key == 'term:' . $me_name || ($me_user_key != '' && $key == $me_user_key)) {
        $row = SQLSelectOne("SELECT * FROM messages_colors WHERE CHAT_KEY='" . DBSafe($key) . "'");
        if (empty($row['ID'])) {
            $row = array('CHAT_KEY' => $key, 'COLOR' => '', 'EMOJI' => '');
        }
        if (isset($_REQUEST['color'])) {
            $color = strtolower(trim((string)gr('color')));
            $row['COLOR'] = preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '';
        }
        if (isset($_REQUEST['emoji']) && $emoji_allowed($key)) {
            // одна эмодзи (с модификаторами): без букв, цифр и разметки, не длиннее 8 символов
            $emoji = trim((string)gr('emoji'));
            $valid = $emoji != '' && !preg_match('/[\p{L}\p{N}<>&"\'\s]/u', $emoji)
                && (!function_exists('mb_strlen') || mb_strlen($emoji, 'UTF-8') <= 8);
            if ($valid) {
                $row['EMOJI'] = json_encode($emoji);
            } elseif ($emoji == '') {
                $row['EMOJI'] = '';
            } else {
                // не эмодзи — ничего не меняем
                $json_out(array('ok' => 0));
            }
        }
        if ($row['COLOR'] == '' && $row['EMOJI'] == '') {
            SQLExec("DELETE FROM messages_colors WHERE CHAT_KEY='" . DBSafe($key) . "'");
        } elseif (!empty($row['ID'])) {
            SQLUpdate('messages_colors', $row);
        } else {
            SQLInsert('messages_colors', $row);
        }
        $ok = 1;
    }
    $json_out(array('ok' => $ok));
}

// карточка терминала: возможности и текущие настройки (только просмотр)
if (gr('ajax') && gr('info') != '') {
    $terminal_rec = messagesTerminal(gr('info'));
    $json_out(!empty($terminal_rec['ID']) ? messagesTerminalInfo($terminal_rec) : array());
}

// своя группа: создать или изменить (название, участники); этот терминал (без терминала — пользователь)
// всегда в группе
if (gr('mode') == 'group_save' && $can_write) {
    $id = gr('id', 'int');
    $title = trim((string)gr('title'));
    $members = gr('members');
    $members = is_array($members) ? $members : array();
    $members[] = ($me_name != '') ? $me_name : $me_user_key;
    $list = array();
    foreach ($members as $name) {
        if ($member_ok($name) && !in_array($name, $list, true)) {
            $list[] = $name;
        }
    }
    $result = array('ok' => 0);
    if ($title != '' && count($list) > 1) {
        $group = $id ? SQLSelectOne("SELECT * FROM messages_groups WHERE ID=" . (int)$id) : array();
        if ($id && (empty($group['ID']) || !$is_member($group_members($group)))) {
            $json_out($result);
        }
        $group['TITLE'] = $title;
        $group['MEMBERS'] = json_encode($list);
        // своя заметка к группе (до 1000 символов); в JSON — чтобы эмодзи не терялись в utf8-таблице
        $note = trim((string)gr('note'));
        if (function_exists('mb_substr')) {
            $note = mb_substr($note, 0, 1000, 'UTF-8');
        }
        $group['NOTE'] = ($note != '') ? json_encode($note) : '';
        if (!empty($group['ID'])) {
            SQLUpdate('messages_groups', $group);
        } else {
            $group['ADDED'] = time();
            $group['ID'] = SQLInsert('messages_groups', $group);
        }
        $result = array('ok' => 1, 'key' => 'group:' . $group['ID']);
    }
    $json_out($result);
}

// своя группа: удалить (может любой участник); её сообщения больше не показываются
if (gr('mode') == 'group_delete' && $can_write) {
    $group = SQLSelectOne("SELECT * FROM messages_groups WHERE ID=" . gr('id', 'int'));
    $ok = 0;
    if (!empty($group['ID']) && $is_member($group_members($group))) {
        SQLExec("DELETE FROM messages_groups WHERE ID=" . (int)$group['ID']);
        messagesPinsRename('group:' . (int)$group['ID'], '');
        $ok = 1;
    }
    $json_out(array('ok' => $ok));
}

// общий чат MajorDoMo и его комнаты: только текст, от пользователя. Возвращает 1 — записано.
// Без терминала — как shoutbox без терминала (source «terminal»): ответ дома — по правилам ядра (sayReply)
// $image — фото (путь от веб-корня, файл на сервере): что умеет ядро — shouts.IMAGE, shoutbox показывает его
// под сообщением. Фото — не команда дому: запись в чат, как say() от пользователя, но без события COMMAND
// (подпись к фото не запустит сценарий). Голосовые, видео и файлы ядро в shouts не хранит — сюда не идут
$send_to_shouts = function ($chat, $text, $image = '', $command = true) use ($user_id, $me, $me_name, &$session, $peek, $by_key, $user_by_key, $restore_user) {
    $text = trim((string)$text);
    $image = ($image != '' && !preg_match('/^https?:/i', $image) && is_file(ROOT . ltrim($image, '/'))) ? ltrim($image, '/') : '';
    if (($text == '' && $image == '') || !$user_id) {
        return 0;
    }
    $html = messagesIsSticker($image) ? '' : messagesShoutText(htmlspecialchars($text));
    $source = 'terminal' . ($me_name != '' ? $me['ID'] : '');
    // $command = false: a record only, the house does not take the text as a command
    if ($image != '' || !$command) {
        $shout = array('MESSAGE' => $html, 'IMAGE' => $image, 'ADDED' => date('Y-m-d H:i:s'),
            'ROOM_ID' => ($chat['type'] == 'house') ? 0 : (int)substr($chat['key'], 6), 'MEMBER_ID' => $user_id, 'SOURCE' => $source);
        SQLInsert('shouts', $shout);
        return 1;
    }
    if ($chat['type'] == 'house' && $me_name == '') {
        say($html, 0, $user_id, $source);
    } elseif ($chat['type'] == 'house') {
        // как shoutbox и command.php: отметить запрос терминала — по нему sayReply() находит,
        // куда отвечать, — и отдать команду дому от пользователя (source terminalID)
        $now = date('Y-m-d H:i:s');
        $activity = array('ID' => (int)$me['ID'], 'LATEST_ACTIVITY' => $now, 'LATEST_REQUEST_TIME' => $now,
            'LATEST_REQUEST' => $html, 'IS_ONLINE' => 1);
        if ($peek) {
            // из панели от имени другого терминала: ответ дома — ему, но «в сети» он не отмечается
            unset($activity['LATEST_ACTIVITY'], $activity['IS_ONLINE']);
        }
        SQLUpdate('terminals', $activity);
        // правила шаблонов поведения смотрят терминал в сессии, а событие COMMAND получает эту сессию:
        // в ней должен быть этот терминал, сохранённый до say(). Только при входе по ключу: сессия
        // закрывается до say() и вернуть её уже нельзя — из панели управления терминал остался бы
        // в сессии насовсем (ядро отмечало бы его «в сети»); команда из панели идёт с сессией панели
        if ($by_key && is_object($session)) {
            $session->data['TERMINAL'] = $me['NAME'];
            unset($session->data['TERMINAL_ID']);
            if ($user_by_key) {
                // ключ пользователя на сайт не входит: в сохраняемой сессии — прежний пользователь
                $restore_user();
            }
            if (method_exists($session, 'save')) {
                $session->save();
            }
            if (function_exists('session_write_close') && session_id()) {
                session_write_close();
            }
        }
        say($html, 0, $user_id, $source);
    } else {
        $shout = array('MESSAGE' => $html, 'IMAGE' => '', 'ADDED' => date('Y-m-d H:i:s'),
            'ROOM_ID' => (int)substr($chat['key'], 6), 'MEMBER_ID' => $user_id, 'SOURCE' => $source);
        SQLInsert('shouts', $shout);
    }
    return 1;
};

// терминалам чата (или списку $to): текст и вложения ($media — image, sound, file, file_name, video),
// $forwarded — от кого пересланное сообщение: имя или array('name' => имя, 'from' => user:ID | terminal:ID | house | system). Возвращает число получателей
$send_to_terminals = function ($chat, $to, $text, $media, $voice, $forwarded = '', $after_record = null) use ($me_name, $user_id, $from_note) {
    if (!empty($chat['key']) && $chat['type'] == 'saved') {
        $to = $chat['members'];
    }
    $media = array_merge(array('image' => '', 'sound' => '', 'file' => '', 'file_name' => '', 'video' => '',
        'sound_duration' => 0, 'video_duration' => 0), (array)$media);
    if (($me_name == '' && !$user_id) || !count($to) || ($text == '' && $media['image'] == '' && $media['sound'] == '' && $media['file'] == '' && $media['video'] == '' && empty($media['music']))) {
        return 0;
    }
    $options = array(
        'from' => $me_name,
        'image' => $media['image'],
        'sound' => $media['sound'],
        'file' => $media['file'],
        'video' => $media['video'],
        'file_name' => $media['file_name'],
        'sound_duration' => $media['sound_duration'],
        'video_duration' => $media['video_duration'],
        'voice' => $voice ? true : false,
        'forwarded' => is_array($forwarded) ? $forwarded['name'] : $forwarded,
        'forwarded_from' => is_array($forwarded) ? $forwarded['from'] : '',
        'link' => isset($media['link']) ? (string)$media['link'] : '',
        'music' => isset($media['music']) ? $media['music'] : array(),
    );
    // вошедший на сайт пишет от своего имени (на устройстве — его имя в заголовке)
    if ($user_id) {
        $options['from_user'] = $user_id;
    }
    if ($from_note != '') {
        $options['from_note'] = $from_note;
    }
    if ($after_record) {
        $options['after_record'] = $after_record;
    }
    // групповой чат: на странице сообщение попадёт в этот чат, на устройстве — «Отправитель · Чат»
    if (!empty($chat['key']) && $chat['type'] != 'term' && $chat['type'] != 'user') {
        $options['chat'] = $chat['key'];
        $options['chat_title'] = $chat['title'];
    }
    return messagesSend($to, $text, $options);
};

// Music. The "Music" chat is for those who have access; music of a message - for everyone who sees the message (msg=ID)
if (in_array(gr('mode'), array('music', 'music_tracks', 'music_stream', 'music_play', 'music_send', 'music_status', 'music_command'), true)) {
    $item = array('type' => 'track', 'owner' => messagesMusicId((string)gr('owner')), 'playlist' => messagesMusicId((string)gr('playlist')),
        'song' => messagesMusicId((string)gr('song')), 'title' => '', 'artists' => '');
    if ($item['song'] == '') {
        $item['type'] = 'playlist';
    }
    $shared = array();
    if (gr('msg', 'int') && $can_write && messagesMusicReady()) {
        $row = SQLSelectOne("SELECT MUSIC FROM messages_history WHERE ID=" . gr('msg', 'int') . " AND $mine_sql");
        $shared = !empty($row['MUSIC']) ? messagesMusicDecode($row['MUSIC']) : array();
        // the track itself or a track of the playlist that was sent
        $same = !empty($shared) && $shared['owner'] === $item['owner'] && $shared['playlist'] === $item['playlist']
            && ($shared['type'] == 'playlist' || $shared['song'] === $item['song']);
        if ($same && $shared['type'] == 'playlist' && $item['song'] != '') {
            $same = (bool)SQLSelectOne("SELECT ID FROM yamusic_music WHERE OWNER='" . DBSafe($item['owner']) . "' AND PLAYLISTID='" . DBSafe($item['playlist'])
                . "' AND SONGID='" . DBSafe($item['song']) . "' LIMIT 1");
        } elseif ($same) {
            $item = $shared;
        }
        if (!$same) {
            $shared = array();
        }
    }
    if (!$music_on && !(messagesMusicEnabled() && !empty($shared) && in_array(gr('mode'), array('music_tracks', 'music_stream'), true))) {
        if (gr('mode') == 'music_stream') {
            $finish_session();
            http_response_code(403);
            exit;
        }
        $json_out(array('error' => 'no_access'));
    }
    if (gr('mode') == 'music') {
        $json_out(array('playlists' => messagesMusicPlaylists()));
    }
    if (gr('mode') == 'music_tracks') {
        $search = !empty($shared) ? '' : mb_substr((string)gr('q'), 0, 100, 'UTF-8');
        if ($item['playlist'] == '' && trim($search) == '') {
            $json_out(array('total' => 0, 'tracks' => array()));
        }
        $json_out(messagesMusicTracks($item['owner'], $item['playlist'], $search, max(0, gr('offset', 'int'))));
    }
    if (gr('mode') == 'music_stream') {
        $link = messagesMusicLink($item);
        $finish_session();
        header('Cache-Control: no-store');
        if ($link == '') {
            http_response_code(404);
        } else {
            header('Referrer-Policy: no-referrer');
            header('Location: ' . $link, true, 302);
        }
        exit;
    }
    if (gr('mode') == 'music_send') {
        $chat = $find_chat((string)gr('chat'));
        $item = messagesMusicFind($item);
        if (empty($item) || empty($chat['key']) || !empty($chat['readonly']) || !empty($chat['text_only'])) {
            $json_out(array('sent' => 0, 'error' => 'not_found'));
        }
        $sent = $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), '', array('music' => $item), false, '',
            $answer_after_record(array('chat' => $chat['key'])));
        if ($responded) {
            exit;
        }
        $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'not_sent', 'chat' => $chat['key']));
    }
    $terminal = (string)gr('terminal');
    if (!isset($all_terminals[$terminal])) {
        $json_out(array('ok' => 0, 'error' => 'terminal'));
    }
    if (gr('mode') == 'music_status') {
        $rec = messagesTerminal($terminal);
        $json_out((!empty($rec['ID']) && (int)$rec['CANPLAY']) ? messagesPlayerStatus($rec, (string)gr('known')) : array('ok' => 0, 'error' => 'terminal'));
    }
    if (gr('mode') == 'music_command') {
        $error = messagesPlayerCommand($terminal, (string)gr('command'), gr('value', 'int'));
        $json_out(array('ok' => ($error == '' || $error == 'queued') ? 1 : 0, 'error' => $error));
    }
    $error = messagesMusicPlay($terminal, !empty($shared) ? $item : messagesMusicFind($item));
    $json_out(array('ok' => $error == '' ? 1 : 0, 'error' => $error));
}

// Charts: a picture for the page, a picture to a chat
if (gr('mode') == 'chart_image') {
    $finish_session();
    $png = $charts_on ? messagesChartPicture(gr('id', 'int'), array(), 800, 450) : '';
    if ($png == '') {
        // the chart was never opened in its editor: the card shows a note
        http_response_code($charts_on ? 204 : 403);
        header('Cache-Control: no-store');
        exit;
    }
    header('Content-Type: image/png');
    header('Cache-Control: private, max-age=300');
    echo $png;
    exit;
}
if (gr('mode') == 'chart_send') {
    $chat = $find_chat((string)gr('chat'));
    $chart = $charts_on ? SQLSelectOne("SELECT ID, TITLE FROM charts WHERE ID=" . gr('id', 'int')) : array();
    if (empty($chart['ID']) || empty($chat['key']) || !empty($chat['readonly'])) {
        $json_out(array('sent' => 0, 'error' => 'not_found'));
    }
    $shout = $chat['type'] == 'house' || $chat['type'] == 'shoutroom';
    if ($shout && !$user_id) {
        $json_out(array('sent' => 0, 'error' => 'login'));
    }
    $picture = messagesChartFile($chart['ID'], array('hd' => gr('hd'), 'ht' => gr('ht'), 'min' => gr('min'), 'max' => gr('max'), 'hidden' => gr('hidden')));
    if ($picture == '') {
        $json_out(array('sent' => 0, 'error' => 'chart'));
    }
    $sent = $shout ? $send_to_shouts($chat, $chart['TITLE'], $picture)
        : $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), $chart['TITLE'], array('image' => $picture), false, '',
            $answer_after_record(array('chat' => $chat['key'])));
    if ($responded) {
        exit;
    }
    $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'not_sent', 'chat' => $chat['key']));
}

// Reader: the library, a book, the text of a chapter, the sound of a fragment
if (strpos((string)gr('mode'), 'reader') === 0) {
    $mode = (string)gr('mode');
    if (!$reader_on || $pin_owner == '') {
        $json_out(array('error' => 'no_access'));
    }
    if ($mode == 'reader') {
        $json_out(array('books' => messagesReaderList($pin_owner), 'max' => messagesReaderUploadMax()));
    }
    if ($mode == 'reader_book') {
        $json_out(messagesReaderOpen($pin_owner, gr('id', 'int')));
    }
    if ($mode == 'reader_casts') {
        $json_out(array('casts' => (object)messagesReaderCasts($pin_owner)));
    }
    if ($mode == 'reader_text') {
        $json_out(messagesReaderText($pin_owner, gr('id', 'int'), gr('chapter', 'int')));
    }
    if ($mode == 'reader_sound') {
        $finish_session(); // the speech may take several seconds
        $json_out(messagesReaderSound($pin_owner, gr('id', 'int'), gr('chapter', 'int'), gr('fragment', 'int'), (string)gr('voice')));
    }
    if ($_SERVER['REQUEST_METHOD'] != 'POST') {
        $json_out(array('error' => 'no_access'));
    }
    if ($mode == 'reader_add') {
        $finish_session();
        $file = isset($_FILES['book']) ? $_FILES['book'] : array();
        if (empty($file)) {
            $json_out(messagesReaderAdd($pin_owner, isset($_POST['text']) ? (string)$_POST['text'] : '', '', isset($_POST['title']) ? (string)$_POST['title'] : '', (bool)gr('temp', 'int')));
        }
        if (is_array($file['name']) || !empty($file['error']) || !is_uploaded_file($file['tmp_name'])) {
            $json_out(array('error' => in_array($file['error'], array(1, 2), true) ? 'big' : 'disk'));
        }
        $json_out($file['size'] > MESSAGES_READER_FILE_MAX ? array('error' => 'big')
            : messagesReaderAdd($pin_owner, (string)file_get_contents($file['tmp_name']), (string)$file['name']));
    }
    if ($mode == 'reader_cast' || $mode == 'reader_command') {
        $finish_session();
        if ($mode == 'reader_cast') {
            $error = messagesReaderCastStart($pin_owner, gr('id', 'int'), (string)gr('terminal'), gr('chapter', 'int'), gr('fragment', 'int'), (string)gr('voice'), max(0.5, min(2, (float)gr('speed'))),
                gr('sleep') === 'end' ? 'end' : gr('sleep', 'int'));
        } else {
            $cast = messagesReaderCastRow("OWNER='" . DBSafe($pin_owner) . "' AND BOOK_ID=" . gr('id', 'int'));
            $error = $cast ? messagesReaderCastCommand($cast['RUN'], (string)gr('command'), (string)gr('value')) : 'not_found';
        }
        $casts = messagesReaderCasts($pin_owner);
        $id = gr('id', 'int');
        $json_out(array('error' => $error, 'cast' => isset($casts[$id]) ? $casts[$id] : null));
    }
    $ok = false;
    if ($mode == 'reader_delete') {
        $ok = messagesReaderDelete($pin_owner, gr('id', 'int'));
    } elseif ($mode == 'reader_share') {
        $ok = messagesReaderShare($pin_owner, gr('id', 'int'), gr('on', 'int'));
    } elseif ($mode == 'reader_place') {
        $ok = messagesReaderPlace($pin_owner, gr('id', 'int'), gr('chapter', 'int'), gr('fragment', 'int'), (string)gr('voice'), gr('speed'));
    }
    $json_out(array('ok' => $ok ? 1 : 0));
}

// Yandex, Tuya and MQTT devices: the list with states, history, a command to a device, a command to a station
if (gr('mode') == 'yandex') {
    $json_out($yandex_on ? array('devices' => messagesYandexDevices(), 'types' => messagesYandexTypes(), 'view' => messagesYandexView($pin_owner)) + messagesYandexState() : array('error' => 'no_access'));
}
if (gr('mode') == 'tuya') {
    $json_out($tuya_on ? messagesTuyaList($pin_owner) : array('error' => 'no_access'));
}
if (gr('mode') == 'mqttd') {
    $finish_session();
    $json_out($mqttd_on ? messagesMqttdList($this->config, $pin_owner) : array('error' => 'no_access'));
}
$ya_mode = preg_match('/^(?:(yandex|tuya|mqttd)_(view|history|csv|picture|send|set|station)|(bluetooth)_(csv|picture|send))$/', (string)gr('mode'), $m) ? end($m) : '';
$ya_tuya = $ya_mode != '' && $m[1] == 'tuya';
$ya_mqtt = $ya_mode != '' && $m[1] == 'mqttd';
$ya_phone = $ya_mode != '' && !empty($m[3]); // sensors heard by the phone: only the export
$ya_on = $ya_mode != '' && ($ya_phone ? $can_write : ($ya_tuya ? $tuya_on : ($ya_mqtt ? $mqttd_on : $yandex_on)));
$ya_data = array();
if ($ya_on && in_array($ya_mode, array('history', 'csv', 'picture', 'send'), true)) {
    $ya_data = $ya_phone ? messagesBluetoothData((string)gr('title'), (string)gr('unit'), isset($_POST['data']) ? (string)$_POST['data'] : '')
        : ($ya_mqtt ? messagesMqttdRaw($this->config, gr('id', 'int'), gr('hours', 'int')) : ($ya_tuya ? messagesTuyaRaw(gr('id', 'int'), gr('hours', 'int')) : messagesYandexRaw(gr('id', 'int'), gr('hours', 'int'))));
}
if ($ya_mode == 'view') {
    $ok = $ya_on && $_SERVER['REQUEST_METHOD'] == 'POST' && messagesYandexViewSave($pin_owner != '' && ($ya_tuya || $ya_mqtt) ? ($ya_tuya ? 'tuya:' : 'mqttd:') . $pin_owner : $pin_owner, isset($_POST['data']) ? $_POST['data'] : '');
    $json_out(array('ok' => $ok ? 1 : 0));
}
if ($ya_mode == 'history') {
    $json_out($ya_on ? messagesYandexHistory($ya_data) : array('error' => 'no_access'));
}
if ($ya_mode == 'csv' || $ya_mode == 'picture') {
    $path = '';
    if ($ya_on && $_SERVER['REQUEST_METHOD'] == 'POST') {
        $path = $ya_mode == 'csv' ? messagesYandexCsv($ya_data)
            : messagesYandexPicture($ya_data, isset($_FILES['picture']) ? $_FILES['picture'] : array());
    }
    $json_out($path != '' ? array('ok' => 1, 'url' => ROOTHTML . $path, 'name' => basename($path)) : array('ok' => 0, 'error' => $ya_on ? 'file' : 'no_access'));
}
if ($ya_mode == 'send') {
    $chat = $find_chat((string)gr('chat'));
    $title = mb_substr(trim((string)gr('title')), 0, 255, 'UTF-8');
    if (!$ya_on || empty($chat['key']) || !empty($chat['readonly'])) {
        $json_out(array('sent' => 0, 'error' => 'not_found'));
    }
    $shout = $chat['type'] == 'house' || $chat['type'] == 'shoutroom';
    if ($shout && !$user_id) {
        $json_out(array('sent' => 0, 'error' => 'login'));
    }
    $path = messagesYandexPicture($ya_data, isset($_FILES['picture']) ? $_FILES['picture'] : array());
    $picture = $messages_dir . '/' . md5(uniqid('', true) . mt_rand()) . '.png';
    if (!is_dir(ROOT . $messages_dir)) {
        @mkdir(ROOT . $messages_dir, 0777, true);
    }
    if ($path == '' || !@rename(ROOT . $path, ROOT . $picture)) {
        $json_out(array('sent' => 0, 'error' => 'chart'));
    }
    $sent = $shout ? $send_to_shouts($chat, $title, $picture)
        : $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), $title, array('image' => $picture), false, '',
            $answer_after_record(array('chat' => $chat['key'])));
    if ($responded) {
        exit;
    }
    $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'not_sent', 'chat' => $chat['key']));
}
if ($ya_mode == 'set' || $ya_mode == 'station') {
    $finish_session(); // the device or the cloud may answer for several seconds
    $error = 'no_access';
    if ($ya_on && $_SERVER['REQUEST_METHOD'] == 'POST') {
        $error = $ya_mqtt ? messagesMqttdSet($this->config, gr('id', 'int'), gr('value'), (string)gr('command')) : ($ya_tuya ? messagesTuyaSet(gr('id', 'int'), gr('value'), (string)gr('command'))
            : ($ya_mode == 'set' ? messagesYandexSet(gr('id', 'int'), gr('value')) : messagesYandexCommand(gr('id', 'int'), (string)gr('command'), gr('value'))));
    }
    $json_out(array('ok' => $error == '' ? 1 : 0, 'error' => $error));
}
// Network devices: MAC addresses for the app and waking up from the server
if (gr('mode') == 'net_arp' || gr('mode') == 'net_wake') {
    if (!$access_has('net') || $_SERVER['REQUEST_METHOD'] != 'POST') {
        $json_out(array('error' => 'no_access'));
    }
    $finish_session();
    $json_out(gr('mode') == 'net_arp' ? messagesNetArp((string)gr('ips')) : array('ok' => messagesNetWake((string)gr('mac')) ? 1 : 0));
}
// Readings of the tools for the objects of MajorDoMo
if (gr('mode') == 'tool_values') {
    if (!$can_write || $peek || $_SERVER['REQUEST_METHOD'] != 'POST' || (!$user_id && !$me_id)) {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    if (!messagesValuesOn($this->config)) {
        $json_out(array('ok' => 0, 'error' => 'off'));
    }
    $finish_session();
    $tool_who = $user_id ? ($me_user['NAME'] != '' ? $me_user['NAME'] : $me_user['USERNAME']) : ($me['TITLE'] != '' ? $me['TITLE'] : $me_name);
    // with the page closed the app names the phone itself
    $tool_model = isset($_POST['model']) ? messagesValuesText($_POST['model'], 60) : messagesValuesModel(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '');
    $tool_rows = isset($_POST['rows']) && strlen($_POST['rows']) < 300000 ? json_decode($_POST['rows'], true) : array();
    // readings of a tool that is not permitted are dropped, otherwise the app would send them again and again
    $tool_rows = array_filter(is_array($tool_rows) ? $tool_rows : array(), function ($row) use ($access_has, $geo_on) {
        static $has = array();
        $tool = is_array($row) && isset($row['tool']) && is_string($row['tool']) ? $row['tool'] : '';
        if (!isset($has[$tool])) {
            $has[$tool] = $tool == 'geo' ? $geo_on : in_array($tool, array('bluetooth', 'wifi', 'net', 'cell', 'device'), true) && $access_has($tool);
        }
        return $has[$tool];
    });
    $tool_write = messagesValuesSave(($user_id ? 'user:' . $user_id : 'terminal:' . $me_id) . '/' . substr(preg_replace('/\W+/', '', (string)gr('device')), 0, 20),
        messagesValuesText($tool_who . ($tool_model != '' ? ' · ' . $tool_model : ''), 255), $tool_rows, $tool_same);
    $respond_now(array('ok' => 1)); // scenarios may take long
    messagesValuesWrite($tool_write, $tool_same);
    exit;
}
// MQTT: the stream of messages, links of the mqtt module, a whole long payload, publishing and deleting
if (in_array(gr('mode'), array('mqtt', 'mqtt_news', 'mqtt_probe', 'mqtt_links', 'mqtt_get', 'mqtt_publish', 'mqtt_clear'), true)) {
    if (!$mqtt_on) {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    $finish_session();
    if (gr('mode') == 'mqtt') {
        messagesMqttStream($this->config, gr('pad', 'int'), gr('short', 'int') ? 4 : MESSAGES_MQTT_PART, gr('live', 'int'));
        exit;
    }
    if (gr('mode') == 'mqtt_news') {
        $mqtt_news = messagesMqttWay($this->config) == 'cycle' ? messagesMqttNews($this->config, (string)gr('run'), gr('since', 'int')) : null;
        $json_out($mqtt_news ?: array('ok' => 0, 'error' => 'cycle'));
    }
    if (gr('mode') == 'mqtt_probe') {
        messagesMqttProbe(gr('pad', 'int'));
        exit;
    }
    if (gr('mode') == 'mqtt_links') {
        $json_out(array('ok' => 1, 'links' => (object)messagesMqttLinks()));
    }
    if (gr('mode') == 'mqtt_get') {
        $mqtt_topic = isset($_POST['topic']) ? (string)$_POST['topic'] : '';
        $mqtt_row = $mqtt_topic != '' && !preg_match('/[+#\x00]/', $mqtt_topic) && strlen($mqtt_topic) <= 1000 ? messagesMqttGet($this->config, $mqtt_topic) : null;
        $json_out($mqtt_row ? array('ok' => 1, 'row' => $mqtt_row) : array('ok' => 0, 'error' => 'gone'));
    }
    // a list comes as JSON: names of topics may have any characters
    $mqtt_topics = gr('mode') == 'mqtt_clear' ? json_decode(isset($_POST['topics']) ? (string)$_POST['topics'] : '', true) : array(isset($_POST['topic']) ? (string)$_POST['topic'] : '');
    $mqtt_topics = array_values(array_filter(array_map('messagesMqttTopic', is_array($mqtt_topics) ? array_filter($mqtt_topics, 'is_string') : array())));
    $mqtt_payload = gr('mode') == 'mqtt_publish' && isset($_POST['payload']) ? (string)$_POST['payload'] : '';
    if ($_SERVER['REQUEST_METHOD'] != 'POST' || $peek || !$access_has('mqtt_write', 'messagesMqttCanWrite')) {
        $error = 'no_access';
    } elseif (!$mqtt_topics || count($mqtt_topics) > 2000 || strlen($mqtt_payload) > 256000) {
        $error = 'topic';
    } elseif (gr('mode') == 'mqtt_clear') {
        $error = messagesMqttPublish($this->config, $mqtt_topics, '', 0, true);
    } else {
        $error = messagesMqttPublish($this->config, $mqtt_topics, $mqtt_payload, max(0, min(2, gr('qos', 'int'))), gr('retain', 'int') ? 1 : 0);
    }
    // the value may be a secret, the log has only the topic
    DebMes('mqtt: ' . (gr('mode') == 'mqtt_clear' ? 'delete ' : 'publish ') . ($mqtt_topics ? $mqtt_topics[0] . (count($mqtt_topics) > 1 ? ' +' . (count($mqtt_topics) - 1) : '') : '-') . ' by ' . ($me_user_key != '' ? $me_user_key : $me_name) . ($error != '' ? ' - ' . $error : ''), 'app_messages');
    $json_out($error == '' ? array('ok' => 1) : array('ok' => 0, 'error' => $error));
}
// Keenetic: the state of a router and commands to it
if (gr('mode') == 'keenetic' || gr('mode') == 'keenetic_do' || gr('mode') == 'keenetic_lines') {
    $router = $keenetic_on ? messagesKeeneticRouter(gr('mode') != 'keenetic_do' ? gr('id', 'int') : gr('router', 'int')) : null;
    if ($keenetic_on && !$router && gr('mode') == 'keenetic') {
        $router = SQLSelectOne("SELECT * FROM keenetic_routers ORDER BY ID LIMIT 1");
    }
    if (!$router) {
        $json_out(array('ok' => 0, 'error' => $keenetic_on ? 'gone' : 'no_access'));
    }
    $finish_session(); // the router may answer slowly
    $keenetic_days = messagesKeeneticLogOn($this->config);
    if ($keenetic_days) {
        messagesKeeneticLogStart();
    }
    if (gr('mode') == 'keenetic') {
        $json_out(messagesKeeneticState($router, (string)gr('wan'), $cam_admin && !$peek, (bool)gr('apart', 'int')) + array('days' => $keenetic_days));
    }
    if (gr('mode') == 'keenetic_lines') {
        $json_out($keenetic_days ? array('ok' => 1) + messagesKeeneticLogLines($router, max(30, min($keenetic_days * 1440, gr('minutes', 'int'))), explode(',', (string)gr('keys')), $this->config) : array('ok' => 0, 'error' => 'off'));
    }
    $error = ($peek || $_SERVER['REQUEST_METHOD'] != 'POST') ? 'no_access' : messagesKeeneticDo($router, (string)gr('do'), gr('id', 'int'), gr('on', 'int') ? 1 : 0, $cam_admin);
    DebMes('keenetic: ' . preg_replace('/\W/', '', (string)gr('do')) . ' ' . gr('id', 'int') . ' ' . gr('on', 'int') . ' by ' . ($me_user_key != '' ? $me_user_key : $me_name) . ($error != '' ? ' - ' . $error : ''), 'app_messages');
    $json_out($error == '' ? array('ok' => 1) : array('ok' => 0, 'error' => $error));
}
// Positions of the users: the list, the way of one of them, a mark and deleting the marks
if (in_array(gr('mode'), array('geo', 'geo_track', 'geo_yandex', 'geo_mark', 'geo_forget'), true)) {
    if (!$geo_on) {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    if (gr('mode') == 'geo') {
        $json_out(array_merge(array('ok' => 1, 'me' => $user_id), messagesGeoList($all_users)));
    }
    if (gr('mode') == 'geo_track') {
        $json_out(array('ok' => 1, 'id' => gr('id', 'int'), 'track' => isset($all_users[gr('id', 'int')]) ? messagesGeoTrack(gr('id', 'int')) : array()));
    }
    if (!$user_id || $peek || $_SERVER['REQUEST_METHOD'] != 'POST') {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    $finish_session();
    // only the own place or way: the terms of Yandex do not allow to watch other people with its maps
    if (gr('mode') == 'geo_yandex') {
        $error = 'key';
        $lat = (float)gr('lat');
        $lon = (float)gr('lon');
        $track = gr('way', 'int') ? messagesGeoTrack($user_id) : (abs($lat) <= 85 && abs($lon) <= 180 && ($lat || $lon) ? array(array(0, $lat, $lon)) : array());
        if (!$track) {
            $error = 'map';
        }
        $picture = $track && messagesGeoYandexKey($this->config) != '' ? messagesGeoYandexPicture($this->config, $track, gr('fade', 'int'), $error) : '';
        if ($picture == '') {
            $json_out(array('ok' => 0, 'error' => $error));
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: image/png');
        header('Cache-Control: no-store');
        echo $picture;
        exit;
    }
    if (gr('mode') == 'geo_forget') {
        messagesGeoForget($user_id);
        $json_out(array('ok' => 1));
    }
    $point = messagesGeoPoint($_POST);
    if (isset($point['error'])) {
        $json_out(array('ok' => 0, 'error' => $point['error']));
    }
    messagesGeoSave($user_id, $point);
    $respond_now(array('ok' => 1)); // scenarios may take long
    $geo_user = SQLSelectOne("SELECT * FROM users WHERE ID=" . (int)$user_id);
    if (messagesValuesOn($this->config)) {
        messagesValuesGeo($geo_user, $point);
    }
    messagesGeoTell($geo_user, $point);
    exit;
}
// News: a page of the list, title and link to a chat
if (gr('mode') == 'rss') {
    $json_out($rss_on ? messagesRssItems(gr('channel', 'int'), max(0, gr('offset', 'int'))) : array('error' => 'no_access'));
}
if (gr('mode') == 'rss_send') {
    $chat = $find_chat((string)gr('chat'));
    $item = $rss_on ? messagesRssItem(gr('id', 'int')) : array();
    if (empty($item) || empty($chat['key']) || !empty($chat['readonly'])) {
        $json_out(array('sent' => 0, 'error' => 'not_found'));
    }
    $text = trim(($item['title'] != $item['url'] ? $item['title'] : '') . "\n" . $item['url']);
    if ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
        $sent = $send_to_shouts($chat, $text, '', false);
        $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'login', 'chat' => $chat['key']));
    }
    $sent = $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), $text, array(), false, '',
        $answer_after_record(array('chat' => $chat['key'])));
    if ($responded) {
        exit;
    }
    $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'not_sent', 'chat' => $chat['key']));
}

// Камеры. Снимок для страницы (через сервер: браузеру не нужен доступ к go2rtc и его пароль)
if (gr('mode') == 'cam_frame') {
    $name = (string)gr('name');
    $jpeg = in_array($name, $view_cameras, true) ? messagesGo2rtcFrame($name, min(1280, max(0, gr('w', 'int')))) : '';
    $finish_session();
    if ($jpeg == '') {
        // no frame from the camera is not an error of the page: an empty answer, the card shows "no connection"
        http_response_code(in_array($name, $view_cameras, true) ? 204 : 403);
        header('Cache-Control: no-store');
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Cache-Control: no-store');
    echo $jpeg;
    exit;
}
// signed links for viewer.js: issued after the access check, renewed by the page while the camera window is open
if (gr('mode') == 'cam_view') {
    $name = (string)gr('name');
    if (!in_array($name, $view_cameras, true)) {
        // no stream list - go2rtc does not answer, this is not a closed access
        $json_out(array('error' => count(messagesGo2rtcStreams()) ? 'no_access' : 'camera'));
    }
    if (!messagesCamViewerReady()) {
        $json_out(array('error' => 'module'));
    }
    $this->getConfig();
    $json_out(messagesCamViewer($name, messagesCamLinkMinutes($this->config), isset($link_cameras[$name]) ? (int)$link_cameras[$name] : 0));
}
// показать камеру на терминалах чата (chat) на duration секунд; в чат — сообщение со снимком.
// Терминал, которому эта камера не разрешена, её не получает (кроме входа администратора)
if (gr('mode') == 'cam_show' || gr('mode') == 'cam_photo') {
    $name = (string)gr('name');
    $chat = $find_chat((string)gr('chat'));
    if (!in_array($name, $my_cameras, true) || empty($chat['key']) || !empty($chat['readonly'])) {
        $json_out(array('sent' => 0, 'error' => 'not_found'));
    }
    // общий чат MajorDoMo и комнаты: только «Снимок в чат» — фото (не команда), подпись — имя камеры
    if ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
        if (gr('mode') != 'cam_photo') {
            $json_out(array('sent' => 0, 'error' => 'text_only'));
        }
        if (!$user_id) {
            $json_out(array('sent' => 0, 'error' => 'login'));
        }
        $snapshot = messagesGo2rtcDown($name) ? '' : messagesGo2rtcSnapshot($name);
        $sent = ($snapshot != '') ? $send_to_shouts($chat, $name, $snapshot) : 0;
        $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'camera', 'chat' => $chat['key']));
    }
    $to = array();
    foreach (array_values(array_diff($chat['members'], array($me_name, $me_user_key))) as $member) {
        $is_user = strpos($member, 'user:') === 0;
        if ($cam_admin || messagesCameraAllowed($name, $is_user ? '' : $member, $is_user ? (int)substr($member, 5) : 0, false)) {
            $to[] = $member;
        }
    }
    if ($chat['type'] == 'saved' && gr('mode') == 'cam_photo') {
        $to = $chat['members'];
    }
    if (!count($to)) {
        $json_out(array('sent' => 0, 'error' => 'no_access'));
    }
    $options = array('from' => $me_name, 'voice' => false);
    if ($user_id) {
        $options['from_user'] = $user_id;
    }
    if ($from_note != '') {
        $options['from_note'] = $from_note;
    }
    if ($chat['type'] != 'term' && $chat['type'] != 'user') {
        $options['chat'] = $chat['key'];
        $options['chat_title'] = $chat['title'];
    }
    // камера недавно не ответила — сразу ошибка
    if (messagesGo2rtcDown($name)) {
        $json_out(array('sent' => 0, 'error' => 'camera'));
    }
    if (gr('mode') == 'cam_show') {
        // показ: ответ браузеру сейчас — сообщение записывается в любом случае (со снимком или без,
        // если камера не ответила), снимок и доставка на устройства идут уже без браузера
        $responded = true;
        $respond_now(array('sent' => count($to), 'error' => '', 'chat' => $chat['key']));
    } else {
        // снимок в чат: снимок и есть сообщение — ответ после записи (после снимка); не вышел — ошибка
        $options['after_record'] = $answer_after_record(array('chat' => $chat['key']));
    }
    if (gr('mode') == 'cam_show') {
        $options['stream'] = $name;
        $options['stream_duration'] = max(10, min(600, gr('duration', 'int') ? gr('duration', 'int') : 60));
        $sent = messagesSend($to, '', $options);
    } else {
        $snapshot = messagesGo2rtcSnapshot($name);
        $options['image'] = $snapshot;
        $sent = ($snapshot != '') ? messagesSend($to, '', $options) : 0;
    }
    if ($responded) {
        exit;
    }
    $json_out(array('sent' => $sent, 'error' => $sent ? '' : 'camera', 'chat' => $chat['key']));
}
// ссылка для внешнего просмотра (WebTorrent) — создать или продлить; закрыть
// временный доступ к камере: kind=chat — участникам чата chat (карточка в чате; смотреть — на этой странице),
// kind=guest — гостевая ссылка (страница просмотра без входа): с chat — текстом в чат, без chat — только ссылка
// (скопировать). minutes — на сколько (1 мин — 30 дней). Создаёт тот, кому камера доступна
if (gr('mode') == 'cam_link') {
    $name = (string)gr('name');
    $kind = (gr('kind') == 'guest') ? 'guest' : 'chat';
    $chat = (gr('chat') != '') ? $find_chat((string)gr('chat')) : array();
    if (!in_array($name, $my_cameras, true)) {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    if ((gr('chat') != '' || $kind == 'chat') && (empty($chat['key']) || !empty($chat['readonly']) || $chat['type'] == 'cameras')) {
        $json_out(array('ok' => 0, 'error' => 'not_found'));
    }
    // общий чат MajorDoMo и его комнаты: у них нет списка участников — только гостевая ссылка текстом
    if ($kind == 'chat' && !empty($chat['text_only'])) {
        $json_out(array('ok' => 0, 'error' => 'text_only'));
    }
    $members = ($kind == 'chat') ? array_merge($chat['members'], $me_keys) : array();
    $who = $user_id ? $me_user_key : $me_name;
    $who_title = ($user_id && !empty($me_user['NAME'])) ? $me_user['NAME'] : (!empty($me['ID']) ? $me['TITLE'] : $me_name);
    $id = messagesCamLinkCreate($name, $kind, gr('minutes', 'int'), $members, $who, $who_title);
    if ($id == '') {
        $json_out(array('ok' => 0, 'error' => 'no_access'));
    }
    $link = messagesCamLinkGet($id);
    $until = date('H:i', $link['expires']) . ((date('Y-m-d', $link['expires']) != date('Y-m-d')) ? ' ' . date('d.m', $link['expires']) : '');
    // гостевая страница — модуль go2rtc (api.php/module/go2rtc/guest/<id>)
    $url = ($kind == 'guest') ? messagesCamGuestUrl($id) : '';
    $sent = 0;
    $result = array('ok' => 1, 'id' => $id, 'url' => $url, 'expires' => $link['expires'], 'chat' => !empty($chat['key']) ? $chat['key'] : '');
    if (!empty($chat['key'])) {
        $text = ($kind == 'guest') ? str_replace(array('%cam', '%until'), array($name, $until), messagesLang('MESSAGES_CAM_GUEST_TEXT')) . ' ' . $url
            : str_replace(array('%cam', '%until'), array($name, $until), messagesLang('MESSAGES_CAM_ACCESS_TEXT'));
        if ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
            $sent = $send_to_shouts($chat, $text);
        } else {
            // ответ браузеру — после записи в переписку, до доставки устройствам
            $sent = $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), $text,
                array('link' => $id), false, '', $answer_after_record($result));
        }
        if ($responded) {
            $finish_session();
            exit;
        }
        if (!$sent) {
            messagesCamLinkClose($id);
            $json_out(array('ok' => 0, 'error' => 'not_sent'));
        }
    }
    $json_out(array_merge($result, array('sent' => $sent)));
}
if (gr('mode') == 'cam_link_close') {
    $id = strtolower((string)gr('id'));
    $link = messagesCamLinkGet($id);
    if (empty($link['cam']) || !($cam_admin || in_array($link['by'], $me_keys, true))) {
        $json_out(array('ok' => 0));
    }
    messagesCamLinkClose($id);
    // у участников карточка сразу становится «закрыта»
    messagesNotify($user_id ? $me_user_key : $me_name, array_merge((array)$link['members'], $me_keys));
    $json_out(array('ok' => 1));
}
if (gr('mode') == 'cam_share' || gr('mode') == 'cam_unshare') {
    $name = (string)gr('name');
    if (!in_array($name, $my_cameras, true)) {
        $json_out(array('ok' => 0));
    }
    if (gr('mode') == 'cam_unshare') {
        $json_out(array('ok' => messagesGo2rtcUnshare($name) ? 1 : 0));
    }
    $share = messagesGo2rtcShare($name, gr('minutes', 'int'));
    $json_out(!empty($share['url']) ? array('ok' => 1, 'url' => $share['url'], 'expires' => $share['expires']) : array('ok' => 0));
}

// The text of one's own voice message, recognized by the phone. The server can not check it, so the messages of others
// (forwarded ones too) keep only the text made by the server
if (gr('mode') == 'speech_text') {
    $id = gr('id', 'int');
    $text = mb_substr(trim((string)gr('text')), 0, 20000, 'UTF-8');
    $row = $can_write && $id && $text != '' ? SQLSelectOne("SELECT * FROM messages_history WHERE ID=$id AND $from_me_sql") : array();
    $ok = !empty($row['ID']) && $row['SOUND'] != '' && empty($row['FORWARDED_FROM']) && empty($row['FORWARDED']) && array_key_exists('SOUND_TEXT', $row);
    if ($ok && $row['SOUND_TEXT'] == '') {
        SQLExec("UPDATE messages_history SET SOUND_TEXT='" . DBSafe($text) . "' WHERE SOUND='" . DBSafe($row['SOUND']) . "' AND $from_me_sql");
    }
    $json_out(array('ok' => $ok ? 1 : 0));
}

// speech to text: id= - a stored voice message, its text is kept; a WAV from the page - a command (command=1)
// or a message that this server can not decode itself
if (gr('mode') == 'speech') {
    if (!$can_write || !messagesSpeechOn($this->config)) {
        $json_out(array('ok' => 0, 'error' => 'off'));
    }
    $id = gr('id', 'int');
    if ($id) {
        $row = SQLSelectOne("SELECT * FROM messages_history WHERE ID=$id AND $mine_sql");
        $sound = !empty($row['ID']) ? (string)$row['SOUND'] : '';
        if ($sound == '' || preg_match('/^https?:/i', $sound) || !is_file(ROOT . ltrim($sound, '/'))) {
            $json_out(array('ok' => 0, 'error' => 'sound'));
        }
        if (!empty($row['SOUND_TEXT'])) {
            $json_out(array('ok' => 1, 'text' => $row['SOUND_TEXT']));
        }
        list($text, $error) = messagesSpeechFile(ROOT . ltrim($sound, '/'), $this->config);
        // the same record of every member; no column - the module is not reinstalled yet
        if ($text != '' && array_key_exists('SOUND_TEXT', $row)) {
            SQLExec("UPDATE messages_history SET SOUND_TEXT='" . DBSafe($text) . "' WHERE SOUND='" . DBSafe($sound) . "'");
        }
    } else {
        $wav = isset($_FILES['wav']['tmp_name']) ? (string)$_FILES['wav']['tmp_name'] : '';
        if ($wav == '' || !is_uploaded_file($wav) || (int)$_FILES['wav']['size'] > MESSAGES_SPEECH_SECONDS * 32000 + 1000) {
            $json_out(array('ok' => 0, 'error' => 'sound'));
        }
        list($text, $error) = messagesSpeechText($wav, $this->config);
        $text = gr('command', 'int') ? messagesSpeechCommand($text) : $text;
    }
    $json_out(array('ok' => $error == '' ? 1 : 0, 'text' => $text, 'error' => $error));
}

// отправка: в чат (chat=everyone|all|room:ID|group:ID|term:ИМЯ — получатели все участники, кроме себя)
if ($this->mode == 'send_message' || gr('mode') == 'send_message') {
    $client_id = (string)gr('client_id');
    $claim = messagesSentClaim($client_id);
    if ($claim != 'new') {
        $json_out(array('sent' => ($claim == 'done') ? 1 : 0, 'error' => ($claim == 'done') ? '' : 'busy'));
    }
    $sent_out = function ($sent, $error) use ($client_id, $json_out) {
        messagesSentFinish($client_id, $sent > 0);
        $json_out(array('sent' => $sent, 'error' => $error));
    };
    $chat_key = (string)gr('chat');
    $chat = ($chat_key != '') ? $find_chat($chat_key) : array();
    $to = !empty($chat['key']) ? array_values(array_diff($chat['members'], array($me_name, $me_user_key))) : array();
    $text = gr('message');
    $sticker = gr('sticker', 'int') ? messagesStickerGet(gr('sticker', 'int')) : array();
    if (gr('sticker', 'int')) {
        if (!count($sticker)) {
            $sent_out(0, 'upload');
        }
        $text = $sticker['emoji'];
    }
    if (!empty($chat['key']) && ($chat['type'] == 'house' || $chat['type'] == 'shoutroom')) {
        // общий чат MajorDoMo и комнаты: текст и фото (что умеет ядро); голосовые, видео, файлы — нет
        foreach (array('audio', 'file', 'video', 'video_camera') as $field) {
            if (!empty($_FILES[$field]['name']) && (!isset($_FILES[$field]['error']) || $_FILES[$field]['error'] != UPLOAD_ERR_NO_FILE)) {
                $sent_out(0, 'text_only');
            }
        }
        if (!$user_id) {
            $sent_out(0, 'login');
        }
        $image = count($sticker) ? $sticker['image'] : $save_upload('image', $image_ext, $max_media);
        if ($image == '' && $upload_error == '') {
            $image = $save_upload('image_camera', $image_ext, $max_media);
        }
        if ($upload_error == '') {
            messagesSentFinish($client_id, true); // a command must not run twice, even if a scenario breaks the request
        }
        $sent_out(($upload_error == '') ? $send_to_shouts($chat, $text, $image) : 0, $upload_error);
    }
    $image = count($sticker) ? $sticker['image'] : $save_upload('image', $image_ext, $max_media);
    if ($image == '') {
        // снимок с камеры (отдельный пункт меню)
        $image = $save_upload('image_camera', $image_ext, $max_media);
    }
    $sound = $save_upload('audio', $audio_ext, $max_media);
    $file = $save_upload('file', $file_ext, $max_file);
    $video = $save_upload('video', $video_ext, $max_file);
    if ($video == '') {
        // видео с камеры (отдельный пункт меню)
        $video = $save_upload('video_camera', $video_ext, $max_file);
    }
    // превью видео — кадр, снятый браузером отправителя (JPEG до 2 МБ): лежит рядом с видео, «имя видео.jpg».
    // В переписке показывается оно, а само видео грузится по нажатию
    if ($video != '' && !empty($_FILES['video_poster']['tmp_name']) && is_uploaded_file($_FILES['video_poster']['tmp_name'])
        && (int)$_FILES['video_poster']['size'] > 0 && (int)$_FILES['video_poster']['size'] <= 2 * 1024 * 1024) {
        $info = @getimagesize($_FILES['video_poster']['tmp_name']);
        if (is_array($info) && isset($info[2]) && $info[2] == IMAGETYPE_JPEG) {
            @move_uploaded_file($_FILES['video_poster']['tmp_name'], ROOT . $video . '.jpg');
        }
    }
    $sent = 0;
    if ($upload_error == '') {
        // длительность звука и видео — от браузера (знает её при выборе файла и при записи голосового;
        // в записях из браузера её часто нет в самом файле), не больше 10 минут
        $browser_seconds = function ($name) {
            $value = (float)str_replace(',', '.', (string)gr($name));
            return ($value > 0 && $value <= 600) ? round($value, 2) : 0;
        };
        $answer = $answer_after_record();
        $recorded = function ($sent) use ($answer, $client_id) {
            if ($sent > 0) {
                messagesSentFinish($client_id, true); // before the page gets the answer
            }
            $answer($sent);
        };
        $sent = $send_to_terminals($chat, $to, $text, array('image' => $image, 'sound' => $sound, 'file' => $file,
            'file_name' => ($file != '') ? $upload_name('file') : '', 'video' => $video,
            'sound_duration' => ($sound != '') ? $browser_seconds('audio_duration') : 0,
            'video_duration' => ($video != '') ? $browser_seconds('video_duration') : 0), gr('voice', 'int'), '', $recorded);
    }
    if ($responded) {
        $finish_session();
        exit;
    }
    $sent_out($sent, $upload_error);
}

// переслать сообщение в другой чат: kind=msg (переписка терминалов, только своя) или shout (общий чат
// и публичные комнаты); те же текст и вложения, «Переслано от …». В общий чат — только текст
if (gr('mode') == 'forward' && $can_write) {
    $chat = $find_chat((string)gr('chat'));
    $id = gr('id', 'int');
    $src = array();
    if (gr('kind') == 'shout') {
        $row = SQLSelectOne("SELECT shouts.*, users.NAME AS USER_NAME FROM shouts LEFT JOIN users ON shouts.MEMBER_ID=users.ID WHERE shouts.ID=$id");
        $public = !empty($row['ID']) && ((int)$row['ROOM_ID'] == 0 || SQLSelectOne("SELECT ID FROM shoutrooms WHERE IS_PUBLIC=1 AND ID=" . (int)$row['ROOM_ID']));
        if ($public) {
            $text = html_entity_decode((string)$row['MESSAGE'], ENT_QUOTES, 'UTF-8');
            $author = ((int)$row['MEMBER_ID'] && $row['USER_NAME'] != '') ? $row['USER_NAME'] : $computer_name;
            $author_id = ((int)$row['MEMBER_ID'] && $row['USER_NAME'] != '') ? 'user:' . (int)$row['MEMBER_ID'] : 'house';
            if (preg_match('/^terminal: (.+)$/u', (string)$row['SOURCE'], $m)) {
                $author = $m[1];
                $author_id = ''; // found by the name on the page
                if (strpos($text, $author . ': ') === 0) {
                    $text = substr($text, strlen($author . ': '));
                }
            }
            $image = (string)$row['IMAGE'];
            if ($image != '' && strpos($image, ROOT) === 0) {
                $image = substr($image, strlen(ROOT));
            }
            $text = ($text == '' && messagesIsSticker($image)) ? messagesStickerEmoji($image) : $text;
            $src = array('text' => $text, 'media' => array('image' => ($image != '' && file_exists(ROOT . ltrim($image, '/'))) ? $image : ''), 'from' => $author, 'from_id' => $author_id);
        }
    } else {
        $row = SQLSelectOne("SELECT * FROM messages_history WHERE ID=$id AND $mine_sql");
        if (!empty($row['ID'])) {
            $text = json_decode($row['MESSAGE'], true);
            $from_name = isset($id_names[(int)$row['FROM_ID']]) ? $id_names[(int)$row['FROM_ID']] : $row['FROM_NAME'];
            $from = (isset($row['FORWARDED']) && $row['FORWARDED'] != '') ? $row['FORWARDED']
                : (isset($all_terminals[$from_name]) ? $all_terminals[$from_name]['TITLE'] : $from_name);
            if (isset($row['FORWARDED']) && $row['FORWARDED'] != '') {
                $from_id = isset($row['FORWARDED_FROM']) ? (string)$row['FORWARDED_FROM'] : '';
            } else {
                $from_id = !empty($row['FROM_USER']) ? 'user:' . (int)$row['FROM_USER'] : (!empty($row['FROM_ID']) ? 'terminal:' . (int)$row['FROM_ID'] : 'system');
                $from = ($from != '') ? $from : $computer_name;
            }
            foreach (array('IMAGE', 'SOUND', 'VIDEO', 'FILE') as $field) {
                if (isset($row[$field]) && messagesFileGone($row[$field])) {
                    $row[$field] = '';
                }
            }
            $src = array('text' => is_string($text) ? $text : '', 'from' => $from, 'from_id' => $from_id, 'media' => array('image' => $row['IMAGE'], 'sound' => $row['SOUND'],
                'file' => isset($row['FILE']) ? $row['FILE'] : '', 'file_name' => isset($row['FILE_NAME']) ? $row['FILE_NAME'] : '',
                'video' => isset($row['VIDEO']) ? $row['VIDEO'] : '', 'music' => messagesMusicDecode(isset($row['MUSIC']) ? $row['MUSIC'] : '')));
        }
    }
    if (!empty($src) && !empty($chat['key'])) {
        foreach (array('image', 'sound', 'video', 'file') as $field) {
            if (!empty($src['media'][$field])) {
                $src['media'][$field] = messagesForwardFile($src['media'][$field]);
            }
        }
    }
    $sent = 0;
    $error = '';
    if (empty($src) || empty($chat['key'])) {
        $error = 'not_found';
    } elseif ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
        // текст и фото (фото — не команда); голосовые, видео, файлы ядро в shouts не хранит
        $media = $src['media'];
        $image = isset($media['image']) ? (string)$media['image'] : '';
        unset($media['image'], $media['file_name']);
        $local_image = ($image == '' || (!preg_match('/^https?:/i', $image) && is_file(ROOT . ltrim($image, '/'))));
        if (count(array_filter($media)) > 0 || !$local_image || (trim($src['text']) == '' && $image == '')) {
            $error = 'text_only';
        } elseif (!$user_id) {
            $error = 'login';
        } else {
            $sent = $send_to_shouts($chat, $src['text'], $image);
        }
    } else {
        $sent = $send_to_terminals($chat, array_values(array_diff($chat['members'], array($me_name, $me_user_key))), $src['text'], $src['media'],
            gr('voice', 'int'), array('name' => $src['from'], 'from' => $src['from_id']), $answer_after_record(array('chat' => $chat['key'])));
    }
    if ($responded) {
        exit;
    }
    $json_out(array('sent' => $sent, 'error' => $error, 'chat' => !empty($chat['key']) ? $chat['key'] : ''));
}

if (gr('ajax') && gr('mode') == 'stickers' && $can_write) {
    $json_out(array('sets' => messagesStickerSets()));
}
// reaction to a message the page can see: emoji, empty - remove
$me_reacts = $user_id ? 'user:' . (int)$user_id : (!empty($me['ID']) ? 'terminal:' . (int)$me['ID'] : '');
if (gr('mode') == 'react' && $can_write) {
    $id = gr('id', 'int');
    $target = '';
    if (gr('kind') == 'shout') {
        $row = SQLSelectOne("SELECT ID, ROOM_ID FROM shouts WHERE ID=$id");
        if (!empty($row['ID']) && ((int)$row['ROOM_ID'] == 0 || SQLSelectOne("SELECT ID FROM shoutrooms WHERE IS_PUBLIC=1 AND ID=" . (int)$row['ROOM_ID']))) {
            $target = 'shout:' . (int)$row['ID'];
        }
    } else {
        $row = SQLSelectOne("SELECT ID, SEND_ID FROM messages_history WHERE ID=$id AND $mine_sql");
        $target = !empty($row['ID']) ? messagesReactionTarget($row) : '';
    }
    $json_out(array('ok' => ($target != '' && messagesReactionSet($target, $me_reacts, (string)gr('emoji'))) ? 1 : 0));
}

// прочитано: получатель открыл чат на своей странице — его входящие в этом чате прочитаны (и доставлены)
if (gr('mode') == 'mark_read' && $can_write && $peek) {
    $json_out(array('ok' => 1, 'read' => 0));
}
if (gr('mode') == 'mark_read' && $can_write) {
    $key = (string)gr('chat');
    $cond = '';
    if (strpos($key, 'term:') === 0 || strpos($key, 'user:') === 0 || $key == 'system') {
        $cond = "CHAT='' AND " . $party_sql($key, 'FROM');
    } elseif (preg_match('/^(everyone|all|room:\d+|group:\d+)$/', $key)) {
        $cond = "CHAT='" . DBSafe($key) . "'";
    }
    $count = 0;
    // the closed Android app: the page itself keeps this mark in the browser
    $chat = $find_chat($key);
    if (!empty($chat['key']) && ($chat['type'] == 'house' || $chat['type'] == 'shoutroom')) {
        $room = ($chat['type'] == 'house') ? 0 : (int)substr($key, 6);
        $last = SQLSelectOne("SELECT MAX(ID) AS M FROM shouts WHERE ROOM_ID=$room");
        messagesAppShoutMark($me_name != '' ? $me_name : $me_user_key, $key, $last['M']);
    }
    if ($cond != '') {
        $rows = SQLSelect("SELECT ID, FROM_ID, FROM_USER, FROM_NAME FROM messages_history WHERE $to_me_sql AND READ_AT=0 AND $cond");
        if (count($rows)) {
            $ids = array();
            $senders = array();
            foreach ($rows as $row) {
                $ids[] = (int)$row['ID'];
                $senders[] = (int)$row['FROM_USER'] ? 'user:' . (int)$row['FROM_USER']
                    : (isset($id_names[(int)$row['FROM_ID']]) ? $id_names[(int)$row['FROM_ID']] : $row['FROM_NAME']);
            }
            $now = time();
            SQLExec("UPDATE messages_history SET READ_AT=$now, DELIVERED=IF(DELIVERED=0, $now, DELIVERED) WHERE ID IN (" . implode(',', $ids) . ")");
            // which device has read it
            $agent = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr(preg_replace('/[^\x20-\x7e]/', '', $_SERVER['HTTP_USER_AGENT']), 0, 120) : '';
            DebMes('read by ' . implode(' + ', $me_keys) . ' on the page (IP ' . $_SERVER['REMOTE_ADDR'] . ", $agent), chat $key: #" . implode(', #', $ids), 'app_messages');
            messagesTelegramSeen($ids);
            messagesNotify($user_id ? $me_user_key : $me_name, $senders);
            $count = count($ids);
            messagesUnreadUpdate();
        }
    }
    $json_out(array('ok' => 1, 'read' => $count));
}

// доставлено: страница получателя загрузила переписку
if ($can_write && !$peek) {
    $rows = SQLSelect("SELECT ID FROM messages_history WHERE $to_me_sql AND DELIVERED=0");
    if (count($rows)) {
        $ids = array();
        foreach ($rows as $row) {
            $ids[] = (int)$row['ID'];
        }
        messagesDelivered($ids);
    }
}

// переписка этого терминала: входящие и отправленные. Чат сообщения — групповой (everyone, all, room:, group:)
// или личный (term:собеседник). Отправка в группу — по строке на получателя: показываем одну (SEND_ID).
// Сначала — последние $page_first сообщений всех чатов; «Показать раньше» (older=1, chat, before) —
// ещё по $page_older сообщений одного чата. min_id — самый ранний номер строки сообщения (для before)
$page_first = 500;
$page_older = 100;
// размер картинки (ширина и высота) — страница заранее отводит ей место: переписка не прыгает, пока картинки
// догружаются. Только файлы веб-корня (getimagesize читает заголовок файла); не узнали — пусто
$image_size = function ($path) {
    static $cache = array();
    $path = (string)$path;
    if ($path == '' || preg_match('/^https?:/i', $path)) {
        return array();
    }
    if (strpos($path, ROOT) === 0) {
        $path = substr($path, strlen(ROOT));
    }
    $file = ROOT . ltrim($path, '/');
    if (!isset($cache[$file])) {
        $info = is_file($file) ? @getimagesize($file) : false;
        $cache[$file] = (is_array($info) && $info[0] > 0 && $info[1] > 0) ? array((int)$info[0], (int)$info[1]) : array();
    }
    return $cache[$file];
};
// временный доступ к камере (сообщение с LINK): карточка — камера, вид, срок, можно ли закрыть (автор, администратор)
$cam_links = messagesGo2rtcEnabled() ? messagesCamLinks() : array();
$link_card = function ($id) use ($cam_links, $me_keys, $cam_admin) {
    if ($id == '') {
        return null;
    }
    if (!isset($cam_links[$id])) {
        return array('id' => $id, 'active' => 0);
    }
    $link = $cam_links[$id];
    return array('id' => $id, 'active' => 1, 'kind' => $link['kind'], 'cam' => $link['cam'], 'expires' => (int)$link['expires'],
        'close' => ($cam_admin || in_array($link['by'], $me_keys, true)) ? 1 : 0);
};
// messages_history.FORWARDED_FROM -> key of the personal chat with the author
$author_key = function ($from) use ($id_names) {
    if (strpos($from, 'terminal:') === 0) {
        $id = (int)substr($from, 9);
        return isset($id_names[$id]) ? 'term:' . $id_names[$id] : $from;
    }
    return $from;
};
$build_messages = function ($rows, $limit) use ($author_key, $me_id, $user_id, $id_names, $all_terminals, $all_users, $computer_name, $image_size, $link_card) {
    $conversation = array();
    $seen = array();
    foreach ($rows as $row) {
        // входящее — адресовано этому терминалу или вошедшему пользователю (а не отправлено ими)
        $from_me = ((int)$row['FROM_USER'] && (int)$row['FROM_USER'] == $user_id) || (!(int)$row['FROM_USER'] && (int)$row['FROM_ID'] == $me_id && $me_id);
        $incoming = !$from_me;
        // собеседник: пользователь (user:ID), терминал (имя) или никто — сценарий («Система»)
        $side = $incoming ? 'FROM' : 'TO';
        $other_user = (int)$row[$side . '_USER'];
        $other_id = (int)$row[$side . '_ID'];
        if ($other_user) {
            $other = 'user:' . $other_user;
            $other_title = isset($all_users[$other_user]) ? ($all_users[$other_user]['NAME'] != '' ? $all_users[$other_user]['NAME'] : $all_users[$other_user]['USERNAME']) : $row[$side . '_NAME'];
            $personal = 'user:' . $other_user;
        } elseif ($other_id) {
            $other = isset($id_names[$other_id]) ? $id_names[$other_id] : $row[$side . '_NAME'];
            $other_title = isset($all_terminals[$other]) ? $all_terminals[$other]['TITLE'] : $other;
            $personal = 'term:' . $other;
        } else {
            $other = '';
            $other_title = ($row[$side . '_NAME'] != '') ? $row[$side . '_NAME'] : $computer_name;
            $personal = 'system';
        }
        // пометка отправителя («из панели управления»)
        if ($incoming && !empty($row['FROM_NOTE'])) {
            $other_title .= ' (' . $row['FROM_NOTE'] . ')';
        }
        $chat_key = (isset($row['CHAT']) && $row['CHAT'] != '') ? $row['CHAT'] : $personal;
        $send_id = (isset($row['SEND_ID']) && $row['SEND_ID'] != '') ? $row['SEND_ID'] : 'id' . $row['ID'];
        $uniq = $chat_key . '|' . $send_id . '|' . ($incoming ? 'in' : 'out');
        // состояние отправленного: 1 — отправлено, 2 — доставлено, 3 — прочитано;
        // в группе — лучшее по всем получателям (как в мессенджерах: прочитал хотя бы один)
        $state = !empty($row['READ_AT']) ? 3 : (!empty($row['DELIVERED']) ? 2 : 1);
        if (isset($seen[$uniq])) {
            $k = $seen[$uniq];
            if (!$incoming && $state > $conversation[$k]['status']) {
                $conversation[$k]['status'] = $state;
            }
            $conversation[$k]['min_id'] = min($conversation[$k]['min_id'], (int)$row['ID']);
            continue;
        }
        if (count($conversation) >= $limit) {
            break;
        }
        $seen[$uniq] = count($conversation);
        $text = json_decode($row['MESSAGE'], true);
        // deleted files: the page shows a note instead of requesting them
        $media = array();
        $gone = array();
        foreach (array('IMAGE', 'SOUND', 'VIDEO', 'FILE') as $field) {
            $path = isset($row[$field]) ? (string)$row[$field] : '';
            $media[$field] = ($path != '' && !preg_match('/^https?:/i', $path)) ? ROOTHTML . ltrim($path, '/') : $path;
            if (messagesFileGone($path)) {
                $media[$field] = '';
                if ($field != 'IMAGE' || !messagesIsSticker($path)) {
                    $gone[] = strtolower($field);
                }
            }
        }
        $conversation[] = array(
            'id' => (int)$row['ID'],
            'target' => $send_id,
            'min_id' => (int)$row['ID'],
            'chat' => $chat_key,
            'incoming' => $incoming,
            'other' => $other,
            'other_title' => $other_title,
            'text' => is_string($text) ? $text : '',
            'image' => $media['IMAGE'],
            'sticker' => ($media['IMAGE'] != '' && messagesIsSticker($row['IMAGE'])) ? 1 : 0,
            'image_size' => ($media['IMAGE'] != '') ? $image_size($row['IMAGE']) : array(),
            'sound' => $media['SOUND'],
            'sound_text' => $media['SOUND'] != '' && isset($row['SOUND_TEXT']) ? (string)$row['SOUND_TEXT'] : '',
            'video' => $media['VIDEO'],
            // превью видео (кадр от браузера отправителя), если есть
            'video_poster' => ($media['VIDEO'] != '' && !preg_match('/^https?:/i', $row['VIDEO']) && is_file(ROOT . ltrim($row['VIDEO'], '/') . '.jpg'))
                ? ROOTHTML . ltrim($row['VIDEO'], '/') . '.jpg' : '',
            'file' => $media['FILE'],
            'gone' => $gone,
            'file_name' => isset($row['FILE_NAME']) ? $row['FILE_NAME'] : '',
            'time' => date('d.m H:i', (int)$row['ADDED']),
            'ts' => (int)$row['ADDED'],
            'status' => ($incoming || $chat_key == 'saved') ? 0 : $state,
            'forwarded' => isset($row['FORWARDED']) ? (string)$row['FORWARDED'] : '',
            'forwarded_key' => $author_key(isset($row['FORWARDED_FROM']) ? (string)$row['FORWARDED_FROM'] : ''),
            // камера go2rtc, показанная этим сообщением (снимок — в image)
            'stream' => isset($row['STREAM']) ? (string)$row['STREAM'] : '',
            'link' => $link_card(isset($row['LINK']) ? (string)$row['LINK'] : ''),
            'music' => messagesMusicDecode(isset($row['MUSIC']) ? $row['MUSIC'] : ''),
            'kind' => 'msg',
            'read' => ($incoming && !empty($row['READ_AT'])) ? 1 : 0,
        );
    }
    return $conversation;
};
// общий чат MajorDoMo и публичные комнаты (shouts).
// Свои — записанные с этого терминала (source terminalID) или его копии «всем» (source «terminal: Название»);
// без терминала — записанные этим пользователем
$build_shouts = function ($rows, $chat_key) use ($me, $user_id, $all_terminals, $computer_name, $image_size) {
    $out_rows = array();
    foreach ($rows as $row) {
        $source = (string)$row['SOURCE'];
        $text = html_entity_decode((string)$row['MESSAGE'], ENT_QUOTES, 'UTF-8');
        $author = ((int)$row['MEMBER_ID'] && $row['USER_NAME'] != '') ? $row['USER_NAME'] : $computer_name;
        $color = ((int)$row['MEMBER_ID'] && trim((string)$row['USER_COLOR']) != '') ? trim($row['USER_COLOR']) : '';
        // копия сообщения терминала «всем»: автор — терминал, имя из начала текста убираем
        if (preg_match('/^terminal: (.+)$/u', $source, $m)) {
            $author = $m[1];
            if (strpos($text, $author . ': ') === 0) {
                $text = substr($text, strlen($author . ': '));
            }
        } elseif (preg_match('/^terminal(\d+)$/', $source, $m) && (int)$row['MEMBER_ID']) {
            // написано с терминала: «Пользователь (Терминал)»
            foreach ($all_terminals as $t) {
                if ((int)$t['ID'] == (int)$m[1]) {
                    $author .= ' (' . $t['TITLE'] . ')';
                }
            }
        }
        $mine = !empty($me['ID']) ? ($source == 'terminal' . $me['ID'] || $source == 'terminal: ' . $me['TITLE'])
            : ($user_id && (int)$row['MEMBER_ID'] == $user_id && strpos($source, 'terminal: ') !== 0);
        $image = '';
        $gone = array();
        if ($row['IMAGE'] != '') {
            $path = (string)$row['IMAGE'];
            if (strpos($path, ROOT) === 0) {
                $path = substr($path, strlen(ROOT));
            }
            if (preg_match('/^https?:/i', $path)) {
                $image = $path;
            } elseif (file_exists(ROOT . ltrim($path, '/'))) {
                $image = ROOTHTML . ltrim($path, '/');
            } elseif (!messagesIsSticker($path)) {
                $gone[] = 'image';
            }
        }
        $sticker = $image != '' && messagesIsSticker(str_replace(ROOT, '', $row['IMAGE']));
        $ts = strtotime($row['ADDED']);
        $out_rows[] = array(
            'id' => (int)$row['ID'],
            'target' => 'shout:' . (int)$row['ID'],
            'min_id' => (int)$row['ID'],
            'chat' => $chat_key,
            'incoming' => !$mine,
            'other' => '',
            'other_title' => $author,
            'color' => $color,
            'text' => ($text == '' && $sticker) ? messagesStickerEmoji(str_replace(ROOT, '', $row['IMAGE'])) : $text,
            'image' => $image,
            'sticker' => $sticker ? 1 : 0,
            'image_size' => ($image != '') ? $image_size($row['IMAGE']) : array(),
            'sound' => '', 'video' => '', 'file' => '', 'file_name' => '', 'gone' => $gone, 'forwarded' => '', 'kind' => 'shout',
            'time' => date('d.m H:i', $ts),
            'ts' => $ts,
        );
    }
    return $out_rows;
};
// reactions => array(array('e' => emoji, 'who' => names, 'me' => own)) of every message
$add_reactions = function ($list) use ($me_reacts, $all_users, $all_terminals, $id_names) {
    $all = messagesReactionsGet(array_map(function ($m) {
        return $m['target'];
    }, $list));
    foreach ($list as $i => $m) {
        $found = array();
        foreach (isset($all[$m['target']]) ? $all[$m['target']] : array() as $r) {
            list($type, $id) = explode(':', $r['who']);
            if ($type == 'user') {
                $name = isset($all_users[$id]) ? ($all_users[$id]['NAME'] != '' ? $all_users[$id]['NAME'] : $all_users[$id]['USERNAME']) : '?';
            } else {
                $name = isset($id_names[$id]) ? $all_terminals[$id_names[$id]]['TITLE'] : '?';
            }
            if (!isset($found[$r['emoji']])) {
                $found[$r['emoji']] = array('e' => $r['emoji'], 'who' => array(), 'me' => 0);
            }
            $found[$r['emoji']]['who'][] = $name;
            if ($r['who'] === $me_reacts) {
                $found[$r['emoji']]['me'] = 1;
            }
        }
        $list[$i]['reactions'] = array_values($found);
    }
    return $list;
};
$shout_chats = array(0 => 'house');
foreach ($shout_rooms as $room) {
    $shout_chats[(int)$room['ID']] = 'shout:' . $room['ID'];
}
$shout_select = function ($room_id, $before, $limit) {
    return SQLSelect("SELECT shouts.*, users.NAME AS USER_NAME, users.COLOR AS USER_COLOR FROM shouts"
        . " LEFT JOIN users ON shouts.MEMBER_ID=users.ID WHERE shouts.ROOM_ID=" . (int)$room_id
        . ($before > 0 ? " AND shouts.ID<" . (int)$before : '') . " ORDER BY shouts.ID DESC LIMIT " . (int)$limit);
};

// Google notifications of the Android app: what it needs to connect, its device on and off
if (gr('ajax') && gr('mode') == 'app_push') {
    if (!$can_write || $peek) {
        $json_out(array('error' => 'key'));
    }
    $push = messagesPushEnabled() ? messagesPushConfig() : array('app' => null);
    if ($_SERVER['REQUEST_METHOD'] == 'POST' && messagesPushReady() && gr('remove', 'int')) {
        messagesPushRemove((string)gr('push_token'));
        $json_out(array('ok' => 1));
    }
    if ($_SERVER['REQUEST_METHOD'] == 'POST') {
        $json_out(array('ok' => ($push['app'] && messagesPushRegister((string)gr('push_token'), $user_id, $me_id, gr('device'))) ? 1 : 0));
    }
    $json_out(array('ok' => 1, 'config' => $push['app']));
}

// unread chats for the Android app while its page is closed
if (gr('ajax') && gr('mode') == 'app_unread') {
    if (!$can_write || $peek) {
        $json_out(array('error' => 'key'));
    }
    $unread = $build_messages(SQLSelect("SELECT * FROM messages_history WHERE $to_me_sql AND HIDE_TO=0 AND READ_AT=0 ORDER BY ID DESC LIMIT 1000"), $page_first);
    $who = ($me_name != '') ? $me_name : $me_user_key;
    foreach ($shout_chats as $room_id => $chat_key) {
        $read = messagesAppShoutRead($who, $chat_key);
        foreach ($build_shouts($shout_select($room_id, 0, 50), $chat_key) as $m) {
            if ($m['id'] > $read) {
                $unread[] = $m;
            }
        }
    }
    $mutes = messagesMutes($pin_owner);
    $unread = array_filter($unread, function ($m) use ($mutes) {
        return $m['incoming'] && empty($m['read']) && !in_array($m['chat'], $mutes, true);
    });
    $this->getConfig();
    $json_out(array('chats' => messagesAppChats($unread, $chats, $colors, $emojis), 'me' => array_values(array_filter(array($me_name, $me_user_key))),
        'ws_port' => (defined('WEBSOCKETS_PORT') && !(defined('DISABLE_WEBSOCKETS') && DISABLE_WEBSOCKETS == 1)) ? (int)WEBSOCKETS_PORT : 0,
        'ws_external' => isset($this->config['MESSAGES_WS_EXTERNAL']) ? messagesWsUrl($this->config['MESSAGES_WS_EXTERNAL']) : ''));
}

// строки переписки чата, видимые этому терминалу (личный: между ним и собеседником; групповой: CHAT)
$chat_sql = function ($chat) use ($mine_sql, $to_me_sql, $from_me_sql, $party_sql) {
    if ($chat['type'] == 'term' || $chat['type'] == 'user' || $chat['type'] == 'system') {
        return "CHAT='' AND (($to_me_sql AND " . $party_sql($chat['key'], 'FROM') . " AND HIDE_TO=0)"
            . ($chat['type'] == 'system' ? '' : " OR ($from_me_sql AND " . $party_sql($chat['key'], 'TO') . " AND HIDE_FROM=0)") . ")";
    }
    return "CHAT='" . DBSafe($chat['key']) . "' AND $mine_sql";
};

// «Очистить историю» чата (меню ⋮ в заголовке): у себя — сообщения скрываются для этого терминала
// (у собеседников остаются); all=1 — из панели управления: удалить переписку чата у всех участников.
// Общий чат MajorDoMo и его комнаты — не очищаются (их ведёт ядро)
if (gr('ajax') && gr('mode') == 'clear_history' && $can_write) {
    $chat = $find_chat((string)gr('chat'));
    if (empty($chat['key']) || $chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
        $json_out(array('ok' => 0, 'error' => 'not_found'));
    }
    $members = array_values(array_diff($chat['members'], array($me_name, $me_user_key)));
    $personal = ($chat['type'] == 'term' || $chat['type'] == 'user' || $chat['type'] == 'system');
    $to_cond = $personal ? "CHAT='' AND $to_me_sql AND " . $party_sql($chat['key'], 'FROM') : "CHAT='" . DBSafe($chat['key']) . "' AND $to_me_sql";
    $from_cond = $personal ? "CHAT='' AND $from_me_sql AND " . $party_sql($chat['key'], 'TO') : "CHAT='" . DBSafe($chat['key']) . "' AND $from_me_sql";
    if ($chat['type'] == 'system') {
        // «Система»: отправитель не терминал и не пользователь — сообщения удаляются сразу
        SQLExec("DELETE FROM messages_history WHERE $to_cond");
    } elseif (gr('all') && $as_admin && $chat['type'] != 'saved') {
        SQLExec("DELETE FROM messages_history WHERE " . ($personal ? "($to_cond) OR ($from_cond)" : "CHAT='" . DBSafe($chat['key']) . "'"));
    } else {
        SQLExec("UPDATE messages_history SET HIDE_TO=1 WHERE $to_cond");
        SQLExec("UPDATE messages_history SET HIDE_FROM=1 WHERE $from_cond");
        // скрытые обеими сторонами больше никому не видны
        SQLExec("DELETE FROM messages_history WHERE HIDE_TO=1 AND (HIDE_FROM=1 OR (FROM_ID=0 AND FROM_USER=0))");
    }
    messagesNotify($user_id ? $me_user_key : $me_name, $members);
    messagesUnreadUpdate();
    $json_out(array('ok' => 1));
}

// delete own messages of the "saved" chat
if (gr('mode') == 'saved_delete') {
    $ids = array_filter(array_map('intval', (array)gr('ids')));
    $ok = $can_write && $_SERVER['REQUEST_METHOD'] == 'POST' && count($ids);
    if ($ok) {
        SQLExec("DELETE FROM messages_history WHERE CHAT='saved' AND ID IN (" . implode(',', $ids) . ") AND $mine_sql");
        messagesNotify($user_id ? $me_user_key : $me_name, array());
    }
    $json_out(array('ok' => $ok ? 1 : 0));
}

// search: messages by pages (before, shout_before), the rest with the first page only
if (gr('ajax') && gr('mode') == 'search') {
    $words = messagesSearchWords(gr('q'));
    if (!$can_write || !count($words)) {
        $json_out(array('messages' => array()));
    }
    $first = !gr('next', 'int');
    $before = gr('before', 'int');
    $shout_before = gr('shout_before', 'int');
    $found = array();
    $next = array('before' => 0, 'shout_before' => 0);
    if ($first || $before) {
        $rows = SQLSelect("SELECT * FROM messages_history WHERE $mine_sql" . ($before ? " AND ID<$before" : '') . " AND " . messagesSearchHistory($words) . " ORDER BY ID DESC LIMIT 300");
        $messages = $build_messages($rows, 30);
        if (count($messages) >= 30 || count($rows) >= 300) {
            $next['before'] = count($messages) ? min(array_column($messages, 'min_id')) : 0;
        }
        $found = $messages;
    }
    if (count($shout_chats) && ($first || $shout_before)) {
        $rows = SQLSelect("SELECT shouts.*, users.NAME AS USER_NAME, users.COLOR AS USER_COLOR FROM shouts LEFT JOIN users ON shouts.MEMBER_ID=users.ID"
            . " WHERE shouts.ROOM_ID IN (" . implode(',', array_keys($shout_chats)) . ")" . ($shout_before ? " AND shouts.ID<$shout_before" : '')
            . " AND " . messagesSearchLike($words, array('shouts.MESSAGE'), true) . " ORDER BY shouts.ID DESC LIMIT 30");
        foreach ($rows as $row) {
            $found = array_merge($found, $build_shouts(array($row), $shout_chats[(int)$row['ROOM_ID']]));
        }
        $next['shout_before'] = count($rows) >= 30 ? (int)$rows[count($rows) - 1]['ID'] : 0;
    }
    $found = array_values(array_filter($found, function ($m) use ($words, $find_chat) {
        return messagesSearchHas($words, messagesSearchText($m)) && $find_chat($m['chat']);
    }));
    $res = array('messages' => $found, 'next' => $next);
    if ($first) {
        $camera_chat = $find_chat('cameras');
        $res['yandex'] = $yandex_on ? messagesSearchDevices('yandex', $words) : array();
        $res['tuya'] = $tuya_on ? messagesSearchDevices('tuya', $words) : array();
        $res['mqttd'] = $mqttd_on ? messagesSearchDevices('mqttd', $words) : array();
        $res['cameras'] = !empty($camera_chat['cameras']) ? messagesSearchRows($camera_chat['cameras'], $words, array('name')) : array();
        $res['charts'] = $charts_on ? messagesSearchRows(messagesChartsList(), $words, array('title', 'subtitle')) : array();
        $res['books'] = $reader_on ? messagesSearchRows(messagesReaderList($pin_owner), $words, array('title', 'author')) : array();
        $res['news'] = $rss_on ? messagesSearchNews($words) : array();
    }
    $json_out($res);
}

// «Показать раньше»: ещё сообщения одного чата до номера before; till - all down to this one (found by the search)
if (gr('ajax') && gr('older') && $can_write) {
    $key = (string)gr('chat');
    $before = (int)gr('before');
    $till = gr('till', 'int');
    $page_older = $till ? 1500 : $page_older;
    $chat = $find_chat($key);
    $messages = array();
    // the found one with a few before it
    $near = function ($rows) use ($till) {
        $extra = 0;
        return !$till ? $rows : array_values(array_filter($rows, function ($row) use ($till, &$extra) {
            return (int)$row['ID'] >= $till || ++$extra <= 30;
        }));
    };
    if (!empty($chat['key']) && $before > 0) {
        if ($chat['type'] == 'house' || $chat['type'] == 'shoutroom') {
            $room_id = array_search($chat['key'], $shout_chats, true);
            $messages = ($room_id !== false) ? $build_shouts($near($shout_select($room_id, $before, $page_older)), $chat['key']) : array();
        } else {
            $cond = $chat_sql($chat);
            $rows = SQLSelect("SELECT * FROM messages_history WHERE $cond AND ID<$before ORDER BY ID DESC LIMIT " . ($till ? 5000 : $page_older * 20));
            $messages = $build_messages($near($rows), $page_older);
        }
    }
    $json_out(array('messages' => $add_reactions($messages), 'more' => ($till ? (count($messages) > 0) : (count($messages) >= $page_older)) ? 1 : 0));
}

// последние сообщения всех чатов; more — у каких чатов могут быть более ранние ('*' — у всех чатов терминалов)
$conversation = array();
$more = array();
if ($can_write) {
    $row_limit = $page_first * 5;
    $rows = SQLSelect("SELECT * FROM messages_history WHERE $mine_sql ORDER BY ID DESC LIMIT $row_limit");
    $conversation = $build_messages($rows, $page_first);
    if (count($conversation) >= $page_first || count($rows) >= $row_limit) {
        $more['*'] = 1;
        // the last message of each chat that is silent for long: the list of chats goes by it
        $ids = array_map('intval', array_column(SQLSelect("SELECT MAX(ID) AS ID FROM messages_history WHERE $mine_sql AND ID<"
            . (count($conversation) ? (int)min(array_column($conversation, 'id')) : 0)
            . " GROUP BY CHAT, FROM_USER, FROM_ID, TO_USER, TO_ID"), 'ID'));
        $shown = array_flip(array_column($conversation, 'chat'));
        $rows = count($ids) ? SQLSelect("SELECT * FROM messages_history WHERE ID IN (" . implode(',', $ids) . ") ORDER BY ID DESC") : array();
        foreach ($build_messages($rows, count($rows)) as $message) {
            if (!isset($shown[$message['chat']])) {
                $shown[$message['chat']] = true;
                $conversation[] = $message;
            }
        }
    }
}
foreach ($shout_chats as $room_id => $chat_key) {
    $rows = $shout_select($room_id, 0, 50);
    if (count($rows) >= 50) {
        $more[$chat_key] = 1;
    }
    $conversation = array_merge($conversation, $build_shouts($rows, $chat_key));
}

$conversation = $add_reactions($conversation);

if (gr('ajax') && gr('list')) {
    $json_out(array('theme' => $md_theme, 'messages' => $conversation, 'more' => (object)$more, 'chats' => $chats, 'status' => $statuses, 'colors' => $colors, 'emojis' => $emojis, 'pins' => messagesPins($pin_owner), 'mutes' => messagesMutes($pin_owner)));
}

$out['ME_NAME'] = $me_name;
$out['ME_TITLE'] = !empty($me['ID']) ? $me['TITLE'] : '';
$out['AS_ADMIN'] = $as_admin ? 1 : 0;
$out['BY_KEY'] = $by_key ? 1 : 0;
$out['ALL_TERMINALS'] = array_values($all_terminals);
if (!$as_admin && $me_name == '') {
    // выбор терминала на неузнанном устройстве: терминалов «Только по ключу» (и новых, без ключа) в нём нет
    $open = array();
    foreach (SQLSelect("SELECT TERMINAL_ID FROM messages_tokens WHERE REQUIRED=0") as $row) {
        $open[(int)$row['TERMINAL_ID']] = true;
    }
    $out['ALL_TERMINALS'] = array_values(array_filter($out['ALL_TERMINALS'], function ($t) use ($open) {
        return !empty($open[(int)$t['ID']]);
    }));
}
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$out['CONVERSATION_JSON'] = json_encode($conversation, $flags);
$out['MORE_JSON'] = json_encode((object)$more, $flags);
$out['MD_THEME'] = $md_theme;
// the Android app compares it with that of its saved page: new code - the page is opened anew
$out['PAGE_CODE'] = dechex(max((int)@filemtime(DIR_TEMPLATES . 'app_messages/action_usual.html'), (int)@filemtime(__FILE__)));
$out['CHATS_JSON'] = json_encode($chats, $flags);
$titles = array();
foreach ($all_terminals as $name => $t) {
    $titles[$name] = $t['TITLE'];
}
foreach ($all_users as $uid => $u) {
    $titles['user:' . $uid] = ($u['NAME'] != '') ? $u['NAME'] : $u['USERNAME'];
}
$out['ME_USER_KEY'] = $me_user_key;
$out['USER_BY_KEY'] = $user_by_key ? 1 : 0;
// без терминала, от пользователя: в заголовке — он
$out['USER_ONLY'] = ($me_name == '' && $user_id) ? 1 : 0;
$out['USER_TITLE'] = $user_id ? htmlspecialchars($titles['user:' . $user_id], ENT_QUOTES, 'UTF-8') : '';
$out['AVATARS_JSON'] = json_encode((object)$user_avatars, $flags);
$out['GEO_TILES_JSON'] = json_encode(messagesGeoTiles($this->config), $flags);
$out['GEO_ZOOM'] = messagesGeoZoom($this->config);
$out['GEO_LOGO'] = defined('SETTINGS_SITE_LANGUAGE') && in_array(SETTINGS_SITE_LANGUAGE, array('ru', 'ua'), true) ? 'ru' : 'en';
$out['SPEECH'] = $can_write && messagesSpeechOn($this->config) ? 1 : 0;
$out['SPEECH_SEND'] = messagesSpeechSend($this->config);
$out['SPEECH_LANG'] = messagesSpeechLangUse($this->config);
$out['GEO_YANDEX'] = $user_id && messagesGeoYandexKey($this->config) != '' ? 1 : 0;
$out['TITLES_JSON'] = json_encode((object)$titles, $flags);
$out['STATUS_JSON'] = json_encode((object)$statuses, $flags);
$out['COLORS_JSON'] = json_encode((object)$colors, $flags);
$out['HAS_STICKERS'] = ($can_write && messagesStickersExist()) ? 1 : 0;
$out['REACTIONS_JSON'] = json_encode(($can_write && messagesReactionsReady()) ? messagesReactionList() : array(), $flags);
$out['EMOJIS_JSON'] = json_encode((object)$emojis, $flags);
$out['PINS_JSON'] = json_encode(messagesPins($pin_owner), $flags);
$out['MUTES_JSON'] = json_encode(messagesMutes($pin_owner), $flags);
$out['CAN_MUTE'] = ($can_write && messagesMutesReady()) ? 1 : 0;
$out['CAN_PIN'] = ($can_write && messagesPinsReady()) ? 1 : 0;
// пользователь этой страницы — для карточки общего чата и заголовка без терминала
$user_name = $user_id ? $titles['user:' . $user_id] : '';
$out['USER_NAME_JSON'] = json_encode($user_name, $flags);
// пределы размера для проверки в браузере до отправки (МБ)
$out['MAX_MEDIA_MB'] = round($max_media / 1048576, 1);
$out['MAX_FILE_MB'] = round($max_file / 1048576, 1);
// вебсокет MajorDoMo: мгновенное обновление переписки; без него — опрос
$out['WS_PORT'] = (defined('WEBSOCKETS_PORT') && !(defined('DISABLE_WEBSOCKETS') && DISABLE_WEBSOCKETS == 1)) ? (int)WEBSOCKETS_PORT : '';
// внешний адрес вебсокета (настройка приложения «Сообщения»): используется, когда страница открыта
// не по локальному адресу (интернет, обратный прокси); локально — порт WEBSOCKETS_PORT на том же хосте
$this->getConfig();
$out['WS_EXTERNAL_JSON'] = json_encode(isset($this->config['MESSAGES_WS_EXTERNAL']) ? messagesWsUrl($this->config['MESSAGES_WS_EXTERNAL']) : '', $flags);
// shared camera viewer of the go2rtc module
$out['MUSIC_FADE'] = (string)messagesMusicFade($this->config);
$out['CAM_VIEWER_JS'] = messagesCamViewerReady() ? go2rtcJs('viewer.js') : '';
$out['CAM_VIEWER_TEXTS'] = messagesCamViewerReady() ? go2rtcUiScript() : '';
$finish_session();
