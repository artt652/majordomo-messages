<?php
/*
 * "MQTT devices": the devices that describe themselves to the broker in the format of Home Assistant MQTT Discovery
 * (Zigbee2MQTT, ESPHome, the R4S gateway and others). scripts/cycle_app_messages_mqtt.php keeps one subscription only to
 * the descriptions and to the topics named in them, the page asks it through the local port of messages_mqtt_hub.inc.php.
 */

include_once(DIR_MODULES . 'app_messages/messages_mqttd_template.inc.php');

define('MESSAGES_MQTTD_FILE', 'cms/cached/app_messages_mqttd.php'); // the last values: not every device keeps them on the broker

// Who has the chat: users of MajorDoMo (by default: the devices are controlled from it), all, admins, off
function messagesMqttdAccess($config)
{
    $access = isset($config['MESSAGES_MQTTD_ACCESS']) ? (string)$config['MESSAGES_MQTTD_ACCESS'] : '';
    return in_array($access, array('all', 'admins', 'off'), true) ? $access : 'users';
}

// The topic of the descriptions
function messagesMqttdPrefix($config)
{
    $prefix = trim(isset($config['MESSAGES_MQTTD_PREFIX']) ? (string)$config['MESSAGES_MQTTD_PREFIX'] : '', " /\t\r\n");
    return $prefix != '' && strlen($prefix) <= 200 && messagesMqttTopic($prefix) != '' ? $prefix : 'homeassistant';
}

function messagesMqttdOn($config)
{
    return messagesMqttdAccess($config) != 'off' && messagesMqttBroker($config) !== null;
}

function messagesMqttdCount()
{
    return (int)getGlobal(MESSAGES_MQTT_CYCLE . 'Devices');
}

// The chat appears when somebody has described itself
function messagesMqttdAllowed($config, $user_id, $is_admin)
{
    $access = messagesMqttdAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesMqttdCount() && messagesMqttdOn($config);
}

// Every minute from processSubscription(): the cycle works all the time, after an update of the module it starts again
function messagesMqttdWatch($config)
{
    if (!messagesMqttdOn($config)) {
        return;
    }
    if (time() - (int)getGlobal(MESSAGES_MQTT_CYCLE . 'Run') > 120) {
        messagesMqttStart();
    } elseif ((string)getGlobal(MESSAGES_MQTT_CYCLE . 'Code') !== messagesMqttCode()) {
        setGlobal(MESSAGES_MQTT_CYCLE . 'Control', 'restart');
    }
}

// The answer of the cycle: devices, set, cap; null - it does not work
function messagesMqttdAsk($config, $ask)
{
    return messagesMqttNews($config, '', 0, $ask);
}

function messagesMqttdTypes()
{
    return messagesYandexTypes();
}

function messagesMqttdList($config, $owner)
{
    $answer = messagesMqttdAsk($config, array('do' => 'devices'));
    if (!is_array($answer) || !isset($answer['devices'])) {
        return array('live' => 0, 'auth' => 1);
    }
    $rooms = array_filter(array_column($answer['devices'], 'room'), 'strlen');
    return $answer + array('auth' => 1, 'types' => messagesMqttdTypes(), 'view' => messagesYandexView($owner != '' ? 'mqttd:' . $owner : '', count($rooms) ? 'room' : 'type'));
}

function messagesMqttdSet($config, $id, $value, $command = '')
{
    $answer = messagesMqttdAsk($config, array('do' => 'set', 'id' => (int)$id, 'value' => mb_substr((string)$value, 0, 250, 'UTF-8'), 'command' => (string)$command));
    $error = is_array($answer) && isset($answer['error']) ? (string)$answer['error'] : 'offline';
    DebMes('mqtt device: ' . (int)$id . ' = ' . mb_substr((string)$value, 0, 100, 'UTF-8') . ($error == '' ? '' : ': ' . $error), 'app_messages');
    return $error;
}

function messagesMqttdRaw($config, $id, $hours)
{
    $cap = messagesMqttdAsk($config, array('do' => 'cap', 'id' => (int)$id));
    if (empty($cap['title'])) {
        return array();
    }
    return messagesYandexRecords(array('ID' => (int)$id, 'LINKED_OBJECT' => '', 'LINKED_PROPERTY' => ''), $hours, count($cap['states']) > 0, 'messages_mqttd_history', '')
        + array('states' => $cap['states'], 'unit' => $cap['unit'], 'title' => $cap['title'], 'file' => $cap['file']);
}

// Short names of the format and the long ones, only those that are used here
function messagesMqttdLong($config)
{
    static $names = null;
    if ($names === null) {
        $names = array();
        foreach (explode(' ', 'avty=availability avty_mode=availability_mode avty_t=availability_topic avty_tpl=availability_template bri_cmd_t=brightness_command_topic'
            . ' bri_cmd_tpl=brightness_command_template bri_scl=brightness_scale bri_stat_t=brightness_state_topic bri_val_tpl=brightness_value_template clr_temp_cmd_t=color_temp_command_topic'
            . ' clr_temp_cmd_tpl=color_temp_command_template clr_temp_k=color_temp_kelvin clr_temp_stat_t=color_temp_state_topic clr_temp_val_tpl=color_temp_value_template cmd_off_tpl=command_off_template'
            . ' cmd_on_tpl=command_on_template cmd_t=command_topic cmd_tpl=command_template cmps=components curr_hum_t=current_humidity_topic curr_hum_tpl=current_humidity_template'
            . ' curr_temp_t=current_temperature_topic curr_temp_tpl=current_temperature_template dev=device dev_cla=device_class en=enabled_by_default ent_cat=entity_category'
            . ' fan_mode_cmd_t=fan_mode_command_topic fan_mode_cmd_tpl=fan_mode_command_template fan_mode_stat_t=fan_mode_state_topic fan_mode_stat_tpl=fan_mode_state_template fx_cmd_t=effect_command_topic'
            . ' fx_cmd_tpl=effect_command_template fx_list=effect_list fx_stat_t=effect_state_topic fx_val_tpl=effect_value_template hs_cmd_t=hs_command_topic hs_cmd_tpl=hs_command_template hs_stat_t=hs_state_topic'
            . ' hs_val_tpl=hs_value_template hum_cmd_t=target_humidity_command_topic hum_cmd_tpl=target_humidity_command_template hum_stat_t=target_humidity_state_topic hum_state_tpl=target_humidity_state_template'
            . ' ic=icon max_hum=max_humidity min_hum=min_humidity max_mirs=max_mireds min_mirs=min_mireds mode_cmd_t=mode_command_topic mode_cmd_tpl=mode_command_template mode_stat_t=mode_state_topic'
            . ' mode_stat_tpl=mode_state_template obj_id=object_id on_cmd_type=on_command_type ops=options p=platform pct_cmd_t=percentage_command_topic pct_cmd_tpl=percentage_command_template'
            . ' pct_stat_t=percentage_state_topic pct_val_tpl=percentage_value_template pl_avail=payload_available pl_cls=payload_close pl_home=payload_home pl_lock=payload_lock pl_not_avail=payload_not_available'
            . ' pl_not_home=payload_not_home pl_off=payload_off pl_on=payload_on pl_open=payload_open pl_prs=payload_press pl_stop=payload_stop pl_unlk=payload_unlock pl_strt=payload_start pl_paus=payload_pause'
            . ' pl_ret=payload_return_to_base pos_clsd=position_closed pos_open=position_open pos_t=position_topic pos_tpl=position_template pow_cmd_t=power_command_topic'
            . ' pr_mode_cmd_t=preset_mode_command_topic pr_mode_cmd_tpl=preset_mode_command_template pr_mode_stat_t=preset_mode_state_topic pr_mode_val_tpl=preset_mode_value_template pr_modes=preset_modes'
            . ' ret=retain rgb_cmd_t=rgb_command_topic rgb_cmd_tpl=rgb_command_template rgb_stat_t=rgb_state_topic rgb_val_tpl=rgb_value_template set_pos_t=set_position_topic set_pos_tpl=set_position_template'
            . ' spd_rng_max=speed_range_max spd_rng_min=speed_range_min stat_clsd=state_closed stat_closing=state_closing stat_locked=state_locked stat_off=state_off stat_on=state_on stat_open=state_open'
            . ' stat_opening=state_opening stat_t=state_topic stat_tpl=state_template stat_val_tpl=state_value_template sug_dsp_prc=suggested_display_precision sup_clrm=supported_color_modes'
            . ' sup_feat=supported_features swing_mode_cmd_t=swing_mode_command_topic swing_mode_cmd_tpl=swing_mode_command_template swing_mode_stat_t=swing_mode_state_topic'
            . ' swing_mode_stat_tpl=swing_mode_state_template t=topic temp_cmd_t=temperature_command_topic temp_cmd_tpl=temperature_command_template temp_stat_t=temperature_state_topic'
            . ' temp_stat_tpl=temperature_state_template temp_unit=temperature_unit uniq_id=unique_id unit_of_meas=unit_of_measurement val_tpl=value_template'
            . ' cns=connections ids=identifiers mdl=model mf=manufacturer sa=suggested_area') as $pair) {
            list($short, $long) = explode('=', $pair);
            $names[$short] = $long;
        }
    }
    $long = array();
    foreach ($config as $key => $value) {
        $key = isset($names[$key]) ? $names[$key] : $key;
        $long[$key] = in_array($key, array('device', 'availability'), true) && is_array($value)
            ? (isset($value[0]) ? array_map(function ($x) { return is_array($x) ? messagesMqttdLong($x) : $x; }, $value) : messagesMqttdLong($value)) : $value;
    }
    return $long;
}

// 31 bits: the page and the history keep numbers, and not every PHP has 64 bits
function messagesMqttdId($text)
{
    return crc32($text) & 0x7fffffff;
}

// What a device class of Home Assistant is called here: [name in MESSAGES_YANDEX_NAMES, words of "no" and "yes", it is an alert]
function messagesMqttdClass($class)
{
    $list = array('temperature' => 'temperature', 'humidity' => 'humidity', 'battery' => 'battery_level', 'power' => 'power', 'voltage' => 'voltage', 'current' => 'amperage', 'illuminance' => 'illumination',
        'pressure' => 'pressure', 'atmospheric_pressure' => 'pressure', 'energy' => 'electricity_meter', 'carbon_dioxide' => 'co2_level', 'co2' => 'co2_level', 'volatile_organic_compounds' => 'tvoc', 'pm1' => 'pm1_density',
        'pm25' => 'pm2.5_density', 'pm10' => 'pm10_density', 'water' => 'water_meter', 'gas' => 'gas_meter', 'temp' => 'temperature', 'hum' => 'humidity', 'brightness' => 'brightness', 'volume' => 'volume');
    $states = array('door' => 'open', 'window' => 'open', 'opening' => 'open', 'garage_door' => 'open', 'contact' => 'open', 'moisture' => 'water_leak', 'water_leak' => 'water_leak', 'smoke' => 'smoke', 'gas' => 'gas',
        'carbon_monoxide' => 'gas', 'motion' => 'motion', 'occupancy' => 'motion', 'presence' => 'motion', 'moving' => 'motion', 'vibration' => 'vibration', 'battery' => 'battery_level');
    return array(isset($list[$class]) ? $list[$class] : '', isset($states[$class]) ? $states[$class] : '');
}

// A mode or another word of a device
function messagesMqttdWord($value)
{
    $key = strtolower(trim((string)$value));
    foreach (array('MESSAGES_MQTTD_VALUES', 'MESSAGES_YANDEX_VALUES', 'MESSAGES_TUYA_VALUES') as $list) {
        $words = messagesYandexWords($list);
        if (isset($words[$key])) {
            return $words[$key][0];
        }
    }
    return str_replace('_', ' ', (string)$value);
}

class messagesMqttdHub
{
    public $client = null;
    private $config;
    private $prefix;
    private $about = array();   // topic of a description => [entity]
    private $values = array();  // topic => payload
    private $wanted = array();  // topics of the entities
    private $asked = array();   // those that are subscribed to
    private $texts = array();   // results of the templates: key => [payload, text]
    private $last = array();    // entity => the last mode that was not "off"
    private $list = null;       // devices for the page
    private $acts = array();    // id => what to publish
    private $caps = array();    // id => about its history
    private $rooms = array();
    private $roomed = 0;
    private $saved = 0;
    private $changed = false;
    private $recorded = 0;
    private $again = 0;
    private $count = -1;
    private $counted = 0;
    private $since = 0;         // connected at

    public function __construct($config)
    {
        $this->config = $config;
        $this->prefix = messagesMqttdPrefix($config);
        $data = @file_get_contents(ROOT . MESSAGES_MQTTD_FILE);
        $data = $data ? json_decode((string)substr($data, strpos($data, "\n") + 1), true) : null;
        if (is_array($data) && isset($data['sign'], $data['values']) && $data['sign'] === messagesMqttSign($config) && is_array($data['values'])) {
            $this->values = $data['values'];
        }
        $this->recorded = $this->saved = time();
    }

    public function work()
    {
        $now = time();
        if (!$this->client) {
            if ($now >= $this->again) {
                $this->again = $now + 20;
                $this->connect();
            }
        } else {
            $list = $this->client->read(0);
            foreach ($list ?: array() as $packet) {
                $message = $this->client->message($packet);
                if ($message && preg_match('//u', $message[0])) {
                    $this->take($message);
                }
            }
            $this->subscribe();
            if ($list === false || $this->client->error != '') {
                $this->close();
            }
        }
        if ($this->client && $now - $this->counted >= 5 && $now - $this->since > 2) {
            $this->counted = $now;
            $this->count($now);
        }
        if ($now - $this->recorded >= 60) {
            $this->recorded = $now;
            $this->record($now);
        }
        if ($this->changed && $now - $this->saved >= 120) {
            $this->save();
        }
    }

    // The page looks at the number only; the descriptions come in a moment after the connection
    private function count($now)
    {
        $keys = array();
        foreach ($this->about as $entities) {
            foreach ($entities as $e) {
                $keys[$e['device']] = 1;
            }
        }
        if (count($keys) != $this->count && ($keys || $now - $this->since > 20)) {
            $this->count = count($keys);
            setGlobal(MESSAGES_MQTT_CYCLE . 'Devices', $this->count);
        }
    }

    private function connect()
    {
        $broker = messagesMqttBroker($this->config);
        $this->client = new messagesMqttClient();
        $this->asked = array();
        if (!$broker || !$this->client->connect($broker)
            || !$this->client->subscribe(array($this->prefix . '/+/+/config', $this->prefix . '/+/+/+/config'))) {
            $this->client->close();
            $this->client = null;
            return;
        }
        // what is gone meanwhile does not come again
        $this->about = $this->wanted = array();
        $this->list = null;
        $this->since = time();
    }

    public function close()
    {
        if ($this->client) {
            $this->client->close();
            $this->client = null;
            $this->list = null;
        }
        $this->save();
    }

    private function save()
    {
        $this->saved = time();
        if (!$this->changed || !$this->wanted) {
            return;
        }
        $this->changed = false;
        $values = array_intersect_key($this->values, $this->wanted);
        @file_put_contents(ROOT . MESSAGES_MQTTD_FILE, "<?php exit; ?>\n" . json_encode(array('sign' => messagesMqttSign($this->config), 'values' => $values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private function subscribe()
    {
        $new = array_keys(array_diff_key($this->wanted, $this->asked));
        if ($new && $this->client) {
            $this->client->subscribe(array_map('strval', $new));
            $this->asked += array_fill_keys($new, 1);
        }
    }

    private function take($message)
    {
        list($topic, $payload) = $message;
        if (strpos($topic, $this->prefix . '/') === 0 && substr($topic, -7) == '/config') {
            $this->describe($topic, $payload);
            return;
        }
        if (isset($this->wanted[$topic]) && strlen($payload) <= 100000 && preg_match('//u', $payload) && (!isset($this->values[$topic]) || $this->values[$topic] !== $payload)) {
            $this->values[$topic] = $payload;
            $this->changed = true;
            $this->list = null;
        }
    }

    // A description of one entity or of a device with all its entities; an empty one - it is gone
    private function describe($topic, $payload)
    {
        $parts = explode('/', substr($topic, strlen($this->prefix) + 1));
        $config = $payload !== '' && strlen($payload) <= 500000 ? json_decode($payload, true) : null;
        unset($this->about[$topic]);
        $this->list = null;
        if (is_array($config) && count($this->about) < 5000) {
            $config = messagesMqttdLong($config);
            $entities = array();
            if ($parts[0] == 'device') {
                $common = $config;
                unset($common['components']);
                foreach (isset($config['components']) && is_array($config['components']) ? $config['components'] : array() as $key => $part) {
                    $part = is_array($part) ? messagesMqttdLong($part) : array();
                    if (!empty($part['platform'])) {
                        $entities[] = $this->entity($part['platform'], $topic . '#' . $key, $part + $common);
                    }
                }
            } else {
                $entities[] = $this->entity($parts[0], $topic, $config);
            }
            $this->about[$topic] = array_values(array_filter($entities));
        }
        $this->wanted = array();
        foreach ($this->about as $entities) {
            foreach ($entities as $e) {
                $this->wanted += array_fill_keys($e['topics'], 1);
            }
        }
    }

    private function entity($kind, $key, $c)
    {
        $kinds = array('light', 'switch', 'sensor', 'binary_sensor', 'climate', 'water_heater', 'cover', 'valve', 'number', 'select', 'button', 'scene', 'fan', 'lock', 'humidifier', 'siren', 'device_tracker', 'vacuum');
        if (!in_array($kind, $kinds, true) || (isset($c['enabled_by_default']) && !$c['enabled_by_default'])) {
            return null;
        }
        $base = isset($c['~']) && is_string($c['~']) ? $c['~'] : '';
        $topics = array();
        $full = function ($value) use ($base) {
            $value = (string)$value;
            return $base == '' || $value == '' ? $value : ($value[0] == '~' ? $base . substr($value, 1) : (substr($value, -1) == '~' ? substr($value, 0, -1) . $base : $value));
        };
        foreach ($c as $name => $value) {
            if (substr($name, -5) == 'topic' && is_string($value)) {
                $c[$name] = $full($value);
                if (strpos($name, 'command') === false && strpos($name, 'set_position') === false && $name != 'json_attributes_topic') {
                    $topics[] = $c[$name];
                }
            } elseif (is_bool($value) && strpos($name, 'payload_') === 0) {
                $c[$name] = messagesMqttdTemplate::text($value); // as Home Assistant does
            }
        }
        $there = isset($c['availability']) && is_array($c['availability']) ? $c['availability'] : (isset($c['availability_topic']) ? array(array('topic' => $c['availability_topic'],
            'value_template' => isset($c['availability_template']) ? $c['availability_template'] : '') + $c) : array());
        $c['availability'] = array();
        foreach ($there as $a) {
            if (is_array($a) && !empty($a['topic']) && is_string($a['topic'])) {
                $c['availability'][] = array('topic' => $full($a['topic']), 'template' => isset($a['value_template']) ? (string)$a['value_template'] : '',
                    'yes' => isset($a['payload_available']) ? messagesMqttdTemplate::text($a['payload_available']) : 'online');
                $topics[] = $full($a['topic']);
            }
        }
        $device = isset($c['device']) && is_array($c['device']) ? $c['device'] : array();
        $ids = isset($device['identifiers']) ? (array)$device['identifiers'] : array();
        if (!$ids && !empty($device['connections']) && is_array($device['connections'])) {
            $ids = array(json_encode($device['connections'][0]));
        }
        $own = $ids && is_scalar($ids[0]) ? (string)$ids[0] : $key;
        $parts = explode('/', $key);
        return array('kind' => $kind, 'c' => $c, 'topics' => array_values(array_filter(array_unique($topics), 'messagesMqttTopic')), 'device' => $own, 'about' => $device,
            'key' => isset($c['unique_id']) && is_scalar($c['unique_id']) ? (string)$c['unique_id'] : $key,
            'object' => isset($c['object_id']) && is_scalar($c['object_id']) ? (string)$c['object_id'] : (strpos($key, '#') ? substr($key, strpos($key, '#') + 1) : (string)$parts[count($parts) - 2]));
    }

    // The value of a topic through its template: '' - not known
    private function value($e, $topic, $template = 'value_template', $vars = array())
    {
        $topic = isset($e['c'][$topic]) ? $e['c'][$topic] : '';
        return $topic != '' ? $this->read($topic, isset($e['c'][$template]) ? $e['c'][$template] : '', $e['key'] . ' ' . $template . ' ' . $topic) : '';
    }

    private function read($topic, $template, $key)
    {
        if (!isset($this->values[$topic])) {
            return '';
        }
        $raw = $this->values[$topic];
        if ((string)$template === '') {
            return trim($raw);
        }
        if (!isset($this->texts[$key]) || $this->texts[$key][0] !== $raw) {
            if (count($this->texts) > 20000) {
                $this->texts = array();
            }
            $this->texts[$key] = array($raw, messagesMqttdTemplate::render((string)$template, array('value' => $raw, 'value_json' => json_decode($raw, true), 'this' => null)));
        }
        $text = $this->texts[$key][1];
        return $text === null || in_array($text, array('None', 'unknown', 'unavailable'), true) ? '' : $text;
    }

    private function online($e)
    {
        $c = $e['c'];
        $mode = isset($c['availability_mode']) ? $c['availability_mode'] : 'latest';
        $yes = 0;
        foreach ($c['availability'] as $a) {
            $yes += $this->read($a['topic'], $a['template'], $e['key'] . ' ' . $a['topic']) === $a['yes'] ? 1 : 0;
        }
        return !$c['availability'] || ($mode == 'all' ? $yes == count($c['availability']) : $yes > 0);
    }

    // To publish: the topic and the payload through the command template
    private function command($e, $topic, $value, $template = 'command_template', $vars = array())
    {
        $c = $e['c'];
        if (empty($c[$topic]) || messagesMqttTopic($c[$topic]) == '') {
            return null;
        }
        $payload = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : messagesMqttdTemplate::text($value);
        if (!empty($c[$template])) {
            $payload = messagesMqttdTemplate::render((string)$c[$template], array('value' => is_numeric($payload) ? $payload + 0 : $payload, 'position' => is_numeric($payload) ? $payload + 0 : $payload) + $vars);
            if ($payload === null) {
                return null;
            }
        }
        return array($c[$topic], $payload, !empty($c['retain']) ? 1 : 0);
    }

    private function get($e, $name, $default = '')
    {
        return isset($e['c'][$name]) && is_scalar($e['c'][$name]) ? (is_bool($e['c'][$name]) ? $e['c'][$name] : $e['c'][$name]) : $default;
    }

    private function words($e, $name)
    {
        return isset($e['c'][$name]) && is_array($e['c'][$name]) ? array_values(array_map('messagesMqttdTemplate::text', array_filter($e['c'][$name], 'is_scalar'))) : array();
    }

    private function name($e, $title)
    {
        $name = isset($e['c']['name']) && is_scalar($e['c']['name']) ? trim((string)$e['c']['name']) : '';
        $class = (string)$this->get($e, 'device_class');
        if (array_key_exists('name', $e['c']) && $e['c']['name'] === null && $class == '') {
            return $title; // the main thing of the device
        }
        if ($name != '' && $title != '' && stripos($name, $title) === 0 && trim(substr($name, strlen($title)), " -_:.") != '') {
            $name = trim(substr($name, strlen($title)), " -_:.");
        }
        $known = messagesMqttdClass($e['kind'] == 'binary_sensor' || $name == '' ? $class : '');
        $plain = str_replace(' ', '_', strtolower($name));
        if ($name == '' || $plain == $class || $name == $title) {
            $found = $e['kind'] == 'binary_sensor' ? $known[1] : ($class != '' ? messagesMqttdClass($class)[0] : '');
            return $found != '' ? messagesYandexName($found) : ($name != '' ? $name : ucfirst(str_replace('_', ' ', $class != '' ? $class : $e['object'])));
        }
        $found = messagesMqttdClass($plain);
        $found = $e['kind'] == 'binary_sensor' ? $found[1] : ($e['kind'] == 'sensor' ? $found[0] : '');
        if ($found != '') {
            return messagesYandexName($found);
        }
        $words = messagesYandexWords('MESSAGES_MQTTD_VALUES');
        return isset($words[$plain]) ? mb_strtoupper(mb_substr($words[$plain][0], 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($words[$plain][0], 1, null, 'UTF-8') : $name;
    }

    private static function unit($unit)
    {
        $words = messagesYandexWords('MESSAGES_TUYA_UNITS');
        $key = strtolower((string)$unit);
        return isset($words[$key]) ? $words[$key][0] : (string)$unit;
    }

    private function rooms()
    {
        if (time() - $this->roomed < 300) {
            return;
        }
        $this->roomed = time();
        $this->rooms = array();
        if (messagesMqttModule() && SQLSelectOne("SHOW TABLES LIKE 'mqtt'")) {
            foreach (SQLSelect("SELECT m.PATH, l.TITLE FROM mqtt m JOIN objects o ON o.TITLE=m.LINKED_OBJECT JOIN locations l ON l.ID=o.LOCATION_ID WHERE m.LINKED_OBJECT!='' ORDER BY m.ID DESC") as $row) {
                $this->rooms[$row['PATH']] = (string)$row['TITLE'];
            }
        }
    }

    public function devices()
    {
        if ($this->list !== null && time() - $this->roomed < 300) {
            return $this->list;
        }
        $this->rooms();
        $this->acts = $this->caps = array();
        $groups = array();
        foreach ($this->about as $entities) {
            foreach ($entities as $e) {
                $groups[$e['device']][] = $e;
            }
        }
        $list = array();
        foreach ($groups as $key => $entities) {
            $list[] = $this->device((string)$key, $entities);
        }
        usort($list, function ($a, $b) {
            return strnatcasecmp($a['title'], $b['title']) ?: $a['id'] - $b['id'];
        });
        return $this->list = $list;
    }

    private function device($key, $entities)
    {
        $order = array_flip(array('light', 'climate', 'water_heater', 'humidifier', 'fan', 'cover', 'valve', 'lock', 'vacuum', 'switch', 'siren', 'select', 'number', 'button', 'scene', 'binary_sensor', 'sensor', 'device_tracker'));
        foreach ($entities as $n => $e) {
            $entities[$n]['rank'] = ($this->get($e, 'entity_category') != '' ? 1000 : 0) + $order[$e['kind']] + $n / 10000;
        }
        usort($entities, function ($a, $b) {
            return $a['rank'] < $b['rank'] ? -1 : 1;
        });
        // one thing described twice, for different versions of Home Assistant
        $heaters = array();
        foreach ($entities as $e) {
            if ($e['kind'] == 'water_heater') {
                $heaters[] = $this->get($e, 'temperature_command_topic');
            }
        }
        $entities = array_values(array_filter($entities, function ($e) use ($heaters) {
            return $e['kind'] != 'climate' || !in_array($this->get($e, 'temperature_command_topic'), $heaters, true);
        }));
        $about = array();
        foreach ($entities as $e) {
            $about += array_filter($e['about'], function ($x) { return is_scalar($x) && $x !== ''; });
        }
        $title = isset($about['name']) ? trim((string)$about['name']) : (isset($entities[0]['c']['name']) && is_scalar($entities[0]['c']['name']) ? (string)$entities[0]['c']['name'] : $entities[0]['object']);
        $d = array('id' => messagesMqttdId($key), 'title' => $title, 'room' => isset($about['suggested_area']) ? (string)$about['suggested_area'] : '', 'house' => '', 'type' => 'other', 'icon' => '⚙️',
            'online' => 0, 'controls' => array(), 'sensors' => array());
        $switches = $buttons = array();
        foreach ($entities as $n => $e) {
            $d['online'] = $d['online'] || $this->online($e) ? 1 : 0;
            if ($d['room'] == '') {
                foreach ($e['topics'] as $topic) {
                    if (isset($this->rooms[$topic])) {
                        $d['room'] = $this->rooms[$topic];
                        break;
                    }
                }
            }
            if (in_array($e['kind'], array('switch', 'siren'), true) && $this->get($e, 'entity_category') == '') {
                $switches[] = $n;
            }
        }
        $kinds = array_column(array_filter($entities, function ($e) { return empty($e['c']['entity_category']); }), 'kind');
        foreach ($entities as $n => $e) {
            $name = $this->name($e, $title);
            $main = empty($e['c']['entity_category']);
            switch ($e['kind']) {
                case 'sensor':
                case 'binary_sensor':
                case 'device_tracker':
                    $this->sensor($d, $e, $name);
                    break;
                case 'light':
                    // the lamp of a kettle is not the kettle
                    $this->light($d, $e, $name, !empty($d['on']) || array_intersect(array('climate', 'water_heater'), $kinds));
                    break;
                case 'switch':
                case 'siren':
                    $control = $this->toggle($e, $name);
                    // the only switch is the device itself, several ones are all at hand
                    if ($main && count($switches) == 1 && empty($d['on']) && !in_array('light', $kinds, true)) {
                        $d['on'] = array('type' => 'on_off') + $control;
                    } else {
                        $d['controls'][] = $control + ($main && count($switches) > 1 ? array('top' => 1) : array());
                    }
                    break;
                case 'climate':
                case 'water_heater':
                case 'humidifier':
                case 'fan':
                    $this->climate($d, $e, $name);
                    break;
                case 'cover':
                case 'valve':
                    $this->cover($d, $e, $name);
                    break;
                case 'lock':
                    $open = $this->value($e, 'state_topic');
                    $control = array('id' => $this->act($e, 'lock', function ($v) use ($e) {
                        return array($this->command($e, 'command_topic', $v ? $this->get($e, 'payload_lock', 'LOCK') : $this->get($e, 'payload_unlock', 'UNLOCK')));
                    }), 'type' => 'toggle', 'key' => 'lock-' . messagesYandexCode($e['key']), 'name' => $name == $title ? messagesYandexName('lock') : $name, 'value' => $open === '' ? '' : ($open === (string)$this->get($e, 'state_locked', 'LOCKED') ? '1' : '0'), 'chart' => 0, 'top' => 1);
                    $d['controls'][] = $control;
                    break;
                case 'vacuum':
                    $items = array();
                    foreach (array('start' => 'start', 'pause' => 'pause', 'stop' => 'stop', 'return_to_base' => 'return_to_base') as $word => $payload) {
                        $id = $this->act($e, $word, function () use ($e, $word, $payload) {
                            return array($this->command($e, 'command_topic', $this->get($e, 'payload_' . $word, $payload)));
                        });
                        $items[] = array('value' => (string)$id, 'title' => messagesMqttdWord($word));
                    }
                    $d['controls'][] = array('id' => $this->act($e, 'keys', null), 'type' => 'buttons', 'key' => 'vacuum', 'command' => 'press', 'name' => '', 'value' => '', 'items' => $items, 'top' => 1, 'chart' => 0);
                    $state = $this->values && isset($e['c']['state_topic'], $this->values[$e['c']['state_topic']]) ? json_decode($this->values[$e['c']['state_topic']], true) : null;
                    if (isset($state['state']) && is_scalar($state['state'])) {
                        $d['sensors'][] = array('key' => 'state', 'name' => messagesLang('MESSAGES_MQTTD_STATE'), 'text' => messagesMqttdWord($state['state']), 'chart' => 0);
                    }
                    break;
                case 'button':
                case 'scene':
                    $id = $this->act($e, 'press', function () use ($e) {
                        return array($this->command($e, 'command_topic', $this->get($e, $e['kind'] == 'scene' ? 'payload_on' : 'payload_press', $e['kind'] == 'scene' ? 'ON' : 'PRESS')));
                    });
                    $buttons[] = array('value' => (string)$id, 'title' => $name);
                    break;
                case 'number':
                    $d['controls'][] = $this->range($e, 'value', 'command_topic', 'command_template', $this->value($e, 'state_topic'), $name, $this->get($e, 'min', 1), $this->get($e, 'max', 100), $this->get($e, 'step', 1),
                        self::unit($this->get($e, 'unit_of_measurement')), messagesYandexCode($e['key']));
                    break;
                case 'select':
                    $d['controls'][] = $this->choice($e, 'value', 'command_topic', 'command_template', $this->value($e, 'state_topic'), $name, $this->words($e, 'options'), messagesYandexCode($e['key']));
                    break;
            }
        }
        if ($buttons) {
            $d['controls'][] = array('id' => messagesMqttdId($key . ' buttons'), 'type' => 'buttons', 'key' => 'buttons', 'command' => 'press', 'name' => '', 'value' => '', 'items' => $buttons, 'chart' => 0);
        }
        $d['controls'] = array_values(array_filter($d['controls']));
        list($d['type'], $d['icon']) = $this->type($d, $kinds, $entities, (isset($about['model']) ? $about['model'] : '') . ' ' . $title);
        foreach ($d['sensors'] as $s) {
            if (!empty($s['chart'])) {
                $this->caps[$s['chart']]['title'] = $title . ' - ' . $s['name'];
            }
        }
        if (!empty($d['on']['chart'])) {
            $this->caps[$d['on']['chart']]['title'] = $title;
        }
        return $d;
    }

    // Group of MESSAGES_YANDEX_TYPES and the icon
    private function type($d, $kinds, $entities, $model)
    {
        $icons = implode(' ', array_map(function ($e) { return isset($e['c']['icon']) && is_string($e['c']['icon']) ? $e['c']['icon'] : ''; }, $entities));
        $keys = array_column($d['sensors'], 'key');
        if (preg_match('/kettle|\bRK-|cooker|\bRMC-|oven|coffee|\bRCM-|washer|dishwasher/i', $model . ' ' . $icons) || in_array('vacuum', $kinds, true)) {
            return array('appliance', in_array('vacuum', $kinds, true) ? '🧹' : '☕');
        }
        $list = array('light' => array('light', '💡'), 'cover' => array('openable', '🪟'), 'valve' => array('openable', '💧'), 'climate' => array('climate', '🌡️'),
            'water_heater' => array('climate', '🌡️'), 'humidifier' => array('climate', '💧'), 'fan' => array('climate', '🌬️'), 'lock' => array('openable', '🚪'));
        foreach ($list as $kind => $type) {
            if (in_array($kind, $kinds, true)) {
                return $type;
            }
        }
        if (in_array('switch', $kinds, true)) {
            return array('socket', preg_match('/plug|socket|outlet|RSP-/i', $model . ' ' . $icons) || in_array('power', $keys, true) ? '🔌' : '🎚️');
        }
        if (count($d['sensors'])) {
            return array('sensor', in_array('open', $keys, true) ? '🚪' : (in_array('electricity_meter', $keys, true) || in_array('water_meter', $keys, true) || in_array('gas_meter', $keys, true) ? '📈' : '📟'));
        }
        return array('other', '⚙️');
    }

    // Gives a number to a command; $run($value) - a list of what to publish, null - a wrong value
    private function act($e, $part, $run)
    {
        $id = messagesMqttdId($e['key'] . ' ' . $part);
        if ($run) {
            $this->acts[$id] = $run;
        }
        return $id;
    }

    private function toggle($e, $name)
    {
        $value = $this->value($e, 'state_topic', isset($e['c']['state_value_template']) ? 'state_value_template' : 'value_template');
        $on = (string)$this->get($e, 'payload_on', 'ON');
        $off = (string)$this->get($e, 'payload_off', 'OFF');
        $value = $value === (string)$this->get($e, 'state_on', $on) ? '1' : ($value === (string)$this->get($e, 'state_off', $off) ? '0' : '');
        $id = $this->act($e, 'on', function ($v) use ($e, $on, $off) {
            return array($this->command($e, 'command_topic', $v ? $on : $off));
        });
        return array('id' => $id, 'type' => 'toggle', 'key' => messagesYandexCode($e['key']), 'name' => $name, 'value' => $value, 'chart' => $this->chart($id, $value, true));
    }

    private function range($e, $part, $topic, $template, $value, $name, $min, $max, $step, $unit, $key, $back = null)
    {
        if (empty($e['c'][$topic]) || !is_numeric($min) || !is_numeric($max) || $min >= $max) {
            return null;
        }
        $step = is_numeric($step) && $step > 0 ? $step + 0 : 1;
        $id = $this->act($e, $part, function ($v) use ($e, $topic, $template, $min, $max, $step, $back) {
            if (!is_numeric($v)) {
                return null;
            }
            $v = max($min, min($max, round(($v - $min) / $step) * $step + $min));
            $v = $back ? $back($v) : round($v, 4);
            return array($this->command($e, $topic, floor($v) == $v ? (int)$v : str_replace(',', '.', (string)$v), $template));
        });
        return array('id' => $id, 'type' => 'range', 'key' => $key, 'name' => $name, 'value' => is_numeric($value) ? (string)round($value, 2) : '', 'chart' => 0, 'min' => $min + 0, 'max' => $max + 0, 'step' => $step, 'unit' => $unit);
    }

    private function choice($e, $part, $topic, $template, $value, $name, $words, $key)
    {
        if (empty($e['c'][$topic]) || !$words) {
            return null;
        }
        $id = $this->act($e, $part, function ($v) use ($e, $topic, $template, $words) {
            return in_array((string)$v, $words, true) ? array($this->command($e, $topic, (string)$v, $template)) : null;
        });
        return array('id' => $id, 'type' => 'list', 'key' => $key, 'name' => $name, 'value' => (string)$value, 'chart' => 0,
            'items' => array_map(function ($word) { return array('value' => $word, 'title' => messagesMqttdWord($word)); }, $words));
    }

    // Registers a value with a history; 0 - it is not for a chart
    private function chart($id, $value, $state, $words = array(), $unit = '', $file = 'state')
    {
        if ($value === '' || !is_numeric($value)) {
            return 0;
        }
        $this->caps[$id] = array('value' => (float)$value, 'state' => $state, 'unit' => $unit, 'file' => $file, 'title' => $file,
            'states' => $state ? ($words ?: array(messagesLang('MESSAGES_YANDEX_OFF'), messagesLang('MESSAGES_YANDEX_ON'))) : array());
        return $id;
    }

    private function sensor(&$d, $e, $name)
    {
        $value = $this->value($e, 'state_topic');
        if ($value === '') {
            return;
        }
        $class = (string)$this->get($e, 'device_class');
        $object = strtolower($e['object'] . ' ' . (isset($e['c']['name']) && is_scalar($e['c']['name']) ? $e['c']['name'] : ''));
        $id = messagesMqttdId($e['key'] . ' state');
        list($known, $state) = messagesMqttdClass($class);
        $s = array('key' => '', 'name' => $name, 'text' => '', 'chart' => 0);
        if ($e['kind'] != 'sensor') {
            $tracker = $e['kind'] == 'device_tracker';
            $yes = $tracker ? (string)$this->get($e, 'payload_home', 'home') : (string)$this->get($e, 'payload_on', 'ON');
            $no = $tracker ? (string)$this->get($e, 'payload_not_home', 'not_home') : (string)$this->get($e, 'payload_off', 'OFF');
            if ($value !== $yes && $value !== $no) {
                return;
            }
            $on = $value === $yes;
            $key = $tracker ? 'presence' : $state;
            $pair = array('open' => array('closed', 'opened'), 'water_leak' => array('dry', 'leak'), 'battery_level' => array('normal', 'low'));
            $words = $tracker ? array(messagesLang('MESSAGES_MQTTD_AWAY'), messagesLang('MESSAGES_MQTTD_HERE'))
                : (isset($pair[$key]) ? array(messagesYandexValue($key, $pair[$key][0]), messagesYandexValue($key, $pair[$key][1])) : array(messagesLang('MESSAGES_TUYA_NO'), messagesLang('MESSAGES_TUYA_YES')));
            $s['key'] = $key;
            $s['text'] = $words[$on ? 1 : 0];
            $s['chart'] = $this->chart($id, $on ? '1' : '0', true, $words, '', $key ?: 'state');
            if ($on && in_array($key, array('open', 'water_leak', 'smoke', 'gas'), true)) {
                $s['alert'] = 'state';
            } elseif ($on && ($key == 'battery_level' || $class == 'problem')) {
                $s['alert'] = 'level';
            }
        } elseif (is_numeric($value) && $class != 'timestamp' && $class != 'enum') {
            $unit = self::unit($this->get($e, 'unit_of_measurement'));
            $known = $known ?: messagesMqttdClass(str_replace(' ', '_', $object == '' ? '' : explode(' ', $object)[0]))[0];
            $digits = $this->get($e, 'suggested_display_precision', '');
            $number = round($value, is_numeric($digits) ? max(0, min(6, (int)$digits)) : 2);
            $s['key'] = $known;
            $s['text'] = str_replace(',', '.', (string)$number) . ($unit != '' ? ' ' . $unit : '');
            // versions and addresses are numbers too, but a chart is for measurements
            $s['chart'] = $unit != '' || isset($e['c']['state_class']) || $class != '' ? $this->chart($id, $value, false, array(), $unit, $known ?: messagesYandexCode($e['key'])) : 0;
            if (($known == 'temperature' && $unit == '°C') || $known == 'humidity') {
                $s['number'] = round($value, 1);
                $s['kind'] = $known;
            } elseif ($known == 'battery_level' && $unit == '%' && $value <= MESSAGES_YANDEX_BATTERY) {
                $s['alert'] = 'level';
            }
        } else {
            $time = $class == 'timestamp' || $class == 'date' ? strtotime($value) : 0;
            $s['text'] = $time ? date($class == 'date' ? 'd.m.Y' : 'd.m.Y H:i', $time) : mb_substr(messagesMqttdWord($value), 0, 100, 'UTF-8');
        }
        $s['key'] = $s['key'] ?: messagesYandexCode($e['key']);
        $used = array_column($d['sensors'], 'key');
        for ($n = 2, $key = $s['key']; in_array($s['key'], $used, true); $n++) {
            $s['key'] = $key . '-' . $n;
        }
        if (!empty($e['c']['entity_category']) && empty($s['alert']) && $s['key'] != 'battery_level') {
            unset($s['number'], $s['kind']); // the temperature of a chip is not of the room
        }
        $d['sensors'][] = $s;
    }

    private function light(&$d, $e, $name, $second)
    {
        $c = $e['c'];
        $json = $this->get($e, 'schema') == 'json';
        $raw = isset($c['state_topic'], $this->values[$c['state_topic']]) ? $this->values[$c['state_topic']] : '';
        $now = $json ? json_decode($raw, true) : array();
        $now = is_array($now) ? $now : array();
        $scale = (float)$this->get($e, 'brightness_scale', 255) ?: 255;
        $modes = $this->words($e, 'supported_color_modes');
        $plain = $this->toggle($e, $name);
        if ($json) {
            $plain['value'] = isset($now['state']) ? ($now['state'] === 'ON' ? '1' : ($now['state'] === 'OFF' ? '0' : '')) : '';
            $plain['chart'] = $this->chart($plain['id'], $plain['value'], true);
            $this->acts[$plain['id']] = function ($v) use ($e) {
                return array($this->command($e, 'command_topic', array('state' => $v ? 'ON' : 'OFF'), 'none'));
            };
        } elseif ($this->get($e, 'schema') == 'template') {
            $plain['value'] = strtolower($this->value($e, 'state_topic', 'state_template'));
            $plain['value'] = $plain['value'] == 'on' ? '1' : ($plain['value'] == 'off' ? '0' : '');
            $this->acts[$plain['id']] = function ($v) use ($e) {
                return array($this->command($e, 'command_topic', $v ? 'on' : 'off', $v ? 'command_on_template' : 'command_off_template', array('state' => $v ? 'on' : 'off')));
            };
        }
        $part = $second ? $name . ': ' : '';
        if ($second) {
            $d['controls'][] = $plain + array('top' => 1);
        } else {
            $d['on'] = array('type' => 'on_off') + $plain;
        }
        $send = function ($more) use ($e) {
            return array($this->command($e, 'command_topic', array('state' => 'ON') + $more, 'none'));
        };
        $level = '';
        if ($json ? !empty($c['brightness']) || $modes && !in_array('onoff', $modes, true) : !empty($c['brightness_command_topic'])) {
            $level = $json ? (isset($now['brightness']) ? $now['brightness'] : '') : $this->value($e, 'brightness_state_topic', 'brightness_value_template');
            $level = is_numeric($level) ? max(0, min(100, round($level / $scale * 100))) : '';
            $id = $this->act($e, 'brightness', function ($v) use ($e, $json, $scale, $send) {
                if (!is_numeric($v)) {
                    return null;
                }
                $v = (int)max(1, round(max(1, min(100, $v)) / 100 * $scale));
                return $json ? $send(array('brightness' => $v)) : array($this->command($e, 'brightness_command_topic', $v, 'brightness_command_template'));
            });
            $d['controls'][] = array('id' => $id, 'type' => 'range', 'key' => $second ? 'brightness-' . $id : 'brightness', 'name' => $part . messagesYandexName('brightness'), 'value' => (string)$level, 'chart' => 0, 'min' => 1, 'max' => 100,
                'step' => 1, 'unit' => '%', 'part' => 'bright', 'top' => 1);
        }
        $mode = isset($now['color_mode']) ? $now['color_mode'] : '';
        if ($json ? !empty($c['color_temp']) || in_array('color_temp', $modes, true) : !empty($c['color_temp_command_topic'])) {
            $kelvin = !empty($c['color_temp_kelvin']);
            $min = is_numeric($this->get($e, 'min_kelvin')) ? $c['min_kelvin'] : round(1000000 / max(1, (float)$this->get($e, 'max_mireds', 500)), -1);
            $max = is_numeric($this->get($e, 'max_kelvin')) ? $c['max_kelvin'] : round(1000000 / max(1, (float)$this->get($e, 'min_mireds', 153)), -1);
            $value = $json ? (isset($now['color_temp']) ? $now['color_temp'] : '') : $this->value($e, 'color_temp_state_topic', 'color_temp_value_template');
            $value = is_numeric($value) && $value > 0 ? (int)round($kelvin ? $value : 1000000 / $value, -1) : '';
            $id = $this->act($e, 'temp', function ($v) use ($e, $json, $kelvin, $min, $max, $send) {
                if (!is_numeric($v) || $v <= 0) {
                    return null;
                }
                $v = max($min, min($max, $v));
                $v = (int)round($kelvin ? $v : 1000000 / $v);
                return $json ? $send(array('color_temp' => $v)) : array($this->command($e, 'color_temp_command_topic', $v, 'color_temp_command_template'));
            });
            if ($min < $max) {
                $d['controls'][] = array('id' => $id, 'type' => 'range', 'key' => $second ? 'temperature_k-' . $id : 'temperature_k', 'name' => $part . messagesYandexName('temperature_k'), 'value' => (string)$value, 'chart' => 0, 'min' => (int)$min,
                    'max' => (int)$max, 'step' => 50, 'unit' => messagesYandexUnit('temperature_k'), 'part' => 'temp');
                if (!$second && $value !== '' && ($mode == 'color_temp' || $mode == '')) {
                    $d['glow'] = array('k' => $value);
                }
            }
        }
        $ways = $json ? array_values(array_intersect(array('xy', 'hs', 'rgb', 'rgbw', 'rgbww'), $modes)) : array();
        $ways = $json ? ($ways ?: array_values(array_filter(array('rgb', 'hs', 'xy'), function ($x) use ($c) { return !empty($c[$x]); })))
            : array_values(array_filter(array('rgb', 'hs'), function ($x) use ($c) { return !empty($c[$x . '_command_topic']); }));
        if ($ways) {
            $way = $ways[0];
            if ($json) {
                $hex = isset($now['color']) && is_array($now['color']) ? self::hex($now['color']) : '';
            } else {
                $text = $this->value($e, $way . '_state_topic', $way . '_value_template');
                $n = array_map('floatval', explode(',', $text));
                $hex = $text === '' || count($n) < ($way == 'rgb' ? 3 : 2) ? '' : self::hex($way == 'rgb' ? array('r' => $n[0], 'g' => $n[1], 'b' => $n[2]) : array('h' => $n[0], 's' => $n[1]));
            }
            $dim = $level === '' ? 1 : max(0.01, $level / 100);
            $shown = $hex == '' ? '' : '#' . implode('', array_map(function ($x) use ($dim) { return sprintf('%02x', round(hexdec($x) * $dim)); }, str_split(substr($hex, 1), 2)));
            $bright = $level !== '' || $json && !empty($c['brightness']) || !empty($c['brightness_command_topic']);
            $id = $this->act($e, 'color', function ($v) use ($e, $json, $way, $bright, $scale, $send) {
                if (!preg_match('/^#?([0-9a-f]{6})$/i', (string)$v, $m)) {
                    return null;
                }
                $rgb = array_map('hexdec', str_split($m[1], 2));
                $top = max($rgb);
                // brightness is a control of its own
                $rgb = $top && $bright ? array_map(function ($x) use ($top) { return (int)round($x * 255 / $top); }, $rgb) : $rgb;
                $light = (int)max(1, round($top / 255 * $scale));
                $color = self::color($rgb, $way);
                if ($json) {
                    return $send(array('color' => $color) + ($bright ? array('brightness' => $light) : array()));
                }
                $list = array($this->command($e, $way . '_command_topic', implode(',', $color), $way . '_command_template', $way == 'rgb' ? array('red' => $rgb[0], 'green' => $rgb[1], 'blue' => $rgb[2]) : array('hue' => $color['h'], 'sat' => $color['s'])));
                if ($bright && !empty($e['c']['brightness_command_topic'])) {
                    $list[] = $this->command($e, 'brightness_command_topic', $light, 'brightness_command_template');
                }
                return $list;
            });
            $d['controls'][] = array('id' => $id, 'type' => 'color', 'key' => $second ? 'color-' . $id : 'color', 'name' => $part . messagesYandexName('color'), 'value' => $shown, 'chart' => 0);
            if (!$second && $hex != '' && $mode != 'color_temp' && ($mode != '' || empty($d['glow']))) {
                $d['glow'] = array('hex' => $hex);
            }
        }
        $effects = $this->words($e, 'effect_list');
        if ($effects && ($json || !empty($c['effect_command_topic']))) {
            $control = $this->choice($e, 'effect', $json ? 'command_topic' : 'effect_command_topic', 'effect_command_template', $json ? (isset($now['effect']) && is_scalar($now['effect']) ? $now['effect'] : '')
                : $this->value($e, 'effect_state_topic', 'effect_value_template'), $part . messagesYandexName('scene'), $effects, 'effect');
            if ($json) {
                $this->acts[$control['id']] = function ($v) use ($effects, $send) {
                    return in_array((string)$v, $effects, true) ? $send(array('effect' => (string)$v)) : null;
                };
            }
            $d['controls'][] = $control;
        }
    }

    // {r, g, b}, {h, s} or {x, y} to a color of full brightness
    private static function hex($c)
    {
        if (isset($c['r'], $c['g'], $c['b'])) {
            $rgb = array((float)$c['r'], (float)$c['g'], (float)$c['b']);
        } elseif (isset($c['x'], $c['y']) && $c['y'] > 0) {
            $x = $c['x'] / $c['y'];
            $z = (1 - $c['x'] - $c['y']) / $c['y'];
            $rgb = array_map(function ($v) { return $v <= 0.0031308 ? max(0, 12.92 * $v) : 1.055 * pow($v, 1 / 2.4) - 0.055; },
                self::full(array(3.2406 * $x - 1.5372 - 0.4986 * $z, -0.9689 * $x + 1.8758 + 0.0415 * $z, 0.0557 * $x - 0.2040 + 1.0570 * $z), 1));
        } elseif (isset($c['h'], $c['s']) || isset($c['hue'], $c['saturation'])) {
            return messagesYandexHsv(isset($c['h']) ? $c['h'] : $c['hue'], isset($c['s']) ? $c['s'] : $c['saturation']);
        } else {
            return '';
        }
        $rgb = self::full($rgb, 255);
        return max($rgb) > 0 ? vsprintf('#%02x%02x%02x', array_map('round', $rgb)) : '';
    }

    private static function full($rgb, $to)
    {
        $top = max($rgb);
        return array_map(function ($v) use ($top, $to) { return $top > 0 ? max(0, $v / $top * $to) : 0; }, $rgb);
    }

    private static function color($rgb, $way)
    {
        if ($way == 'hs') {
            $max = max($rgb);
            $d = $max - min($rgb);
            $h = !$d ? 0 : ($max == $rgb[0] ? fmod(($rgb[1] - $rgb[2]) / $d + 6, 6) : ($max == $rgb[1] ? ($rgb[2] - $rgb[0]) / $d + 2 : ($rgb[0] - $rgb[1]) / $d + 4)) * 60;
            return array('h' => (int)round($h), 's' => $max ? (int)round($d / $max * 100) : 0);
        }
        if ($way == 'xy') {
            list($r, $g, $b) = array_map(function ($v) { $v /= 255; return $v <= 0.04045 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); }, $rgb);
            $x = 0.4124 * $r + 0.3576 * $g + 0.1805 * $b;
            $y = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
            $sum = $x + $y + 0.0193 * $r + 0.1192 * $g + 0.9505 * $b;
            return $sum > 0 ? array('x' => round($x / $sum, 4), 'y' => round($y / $sum, 4)) : array('x' => 0.3127, 'y' => 0.329);
        }
        return array('r' => $rgb[0], 'g' => $rgb[1], 'b' => $rgb[2]);
    }

    // A thermostat, a boiler, a humidifier or a fan: the switch, the target, the modes
    private function climate(&$d, $e, $name)
    {
        $c = $e['c'];
        $modes = $this->words($e, 'modes');
        $mode = $this->value($e, 'mode_state_topic', 'mode_state_template');
        $working = array_values(array_diff($modes, array('off')));
        if ($mode != '' && $mode != 'off') {
            $this->last[$e['key']] = $mode;
        }
        $heater = $e['kind'] == 'climate' || $e['kind'] == 'water_heater';
        $on = null;
        if (!$heater) {
            $on = $this->toggle($e, $name);
        } elseif (in_array('off', $modes, true) && $working && !empty($c['mode_command_topic'])) {
            $value = $mode === '' ? '' : ($mode == 'off' ? '0' : '1');
            $id = $this->act($e, 'power', function ($v) use ($e, $working) {
                $was = isset($this->last[$e['key']]) && in_array($this->last[$e['key']], $working, true) ? $this->last[$e['key']] : $working[0];
                return array($this->command($e, 'mode_command_topic', $v ? $was : 'off', 'mode_command_template'));
            });
            $on = array('id' => $id, 'type' => 'toggle', 'key' => 'power-' . messagesYandexCode($e['key']), 'name' => $name, 'value' => $value, 'chart' => $this->chart($id, $value, true));
        }
        if ($on && empty($d['on'])) {
            $d['on'] = array('type' => 'on_off') + $on;
        } elseif ($on && !$heater) {
            $d['controls'][] = $on;
        }
        $keys = array_column($d['controls'], 'key');
        if ($heater) {
            $unit = $this->get($e, 'temperature_unit') == 'F' ? '°F' : '°C';
            $target = $this->range($e, 'target', 'temperature_command_topic', 'temperature_command_template', $this->value($e, 'temperature_state_topic', 'temperature_state_template'), messagesLang('MESSAGES_MQTTD_TARGET'),
                $this->get($e, 'min_temp', $e['kind'] == 'climate' ? 7 : 43), $this->get($e, 'max_temp', $e['kind'] == 'climate' ? 35 : 60), $this->get($e, 'temp_step', 1), $unit, in_array('temperature', $keys, true) ? 'temperature-' . messagesYandexCode($e['key']) : 'temperature');
            $d['controls'][] = $target ? $target + array('top' => 1) : null;
            $current = $this->value($e, 'current_temperature_topic', 'current_temperature_template');
            if (is_numeric($current) && !in_array('temperature', array_column($d['sensors'], 'key'), true)) {
                $id = messagesMqttdId($e['key'] . ' current');
                $d['sensors'][] = array('key' => 'temperature', 'name' => messagesYandexName('temperature'), 'text' => str_replace(',', '.', (string)round($current, 1)) . ' ' . $unit,
                    'chart' => $this->chart($id, $current, false, array(), $unit, 'temperature')) + ($unit == '°C' ? array('number' => round($current, 1), 'kind' => 'temperature') : array());
            }
        } elseif ($e['kind'] == 'humidifier') {
            $target = $this->range($e, 'target', 'target_humidity_command_topic', 'target_humidity_command_template', $this->value($e, 'target_humidity_state_topic', 'target_humidity_state_template'),
                messagesLang('MESSAGES_MQTTD_TARGET'), $this->get($e, 'min_humidity', 0), $this->get($e, 'max_humidity', 100), 1, '%', 'humidity');
            $d['controls'][] = $target ? $target + array('top' => 1) : null;
        } else {
            $low = max(0, (float)$this->get($e, 'speed_range_min', 1) - 1);
            $high = (float)$this->get($e, 'speed_range_max', 100);
            $speed = $this->value($e, 'percentage_state_topic', 'percentage_value_template');
            if ($high > $low) {
                $d['controls'][] = $this->range($e, 'speed', 'percentage_command_topic', 'percentage_command_template', is_numeric($speed) ? round(($speed - $low) / ($high - $low) * 100) : '', messagesYandexName('fan_speed'), 0, 100,
                    max(1, round(100 / ($high - $low))), '%', 'fan_speed', function ($v) use ($low, $high) { return round($low + $v / 100 * ($high - $low)); });
            }
        }
        foreach (array(array('mode', $modes, 'thermostat'), array('preset_mode', $this->words($e, 'preset_modes'), 'program'), array('fan_mode', $this->words($e, 'fan_modes'), 'fan_speed'),
            array('swing_mode', $this->words($e, 'swing_modes'), 'swing')) as $x) {
            $template = isset($c[$x[0] . '_state_template']) ? $x[0] . '_state_template' : $x[0] . '_value_template';
            $d['controls'][] = $this->choice($e, $x[0], $x[0] . '_command_topic', $x[0] . '_command_template', $this->value($e, $x[0] . '_state_topic', $template), messagesYandexName($x[2]), $x[1], $x[2] . '-' . messagesYandexCode($e['key']));
        }
    }

    private function cover(&$d, $e, $name)
    {
        $c = $e['c'];
        $part = count(array_keys(array_column($d['controls'], 'key'), 'open')) ? $name : '';
        if (!empty($c['command_topic'])) {
            $items = array();
            foreach (array('open' => 'OPEN', 'stop' => 'STOP', 'close' => 'CLOSE') as $word => $payload) {
                if (array_key_exists('payload_' . $word, $c) && $c['payload_' . $word] === null || ($word == 'stop' && $e['kind'] == 'valve' && !isset($c['payload_stop']))) {
                    continue; // it can not
                }
                $id = $this->act($e, $word, function () use ($e, $word, $payload) {
                    return array($this->command($e, 'command_topic', $this->get($e, 'payload_' . $word, $payload)));
                });
                $items[] = array('value' => (string)$id, 'title' => messagesMqttdWord($word));
            }
            $d['controls'][] = array('id' => messagesMqttdId($e['key'] . ' keys'), 'type' => 'buttons', 'key' => 'move-' . messagesYandexCode($e['key']), 'command' => 'press', 'name' => $part, 'value' => '', 'items' => $items, 'top' => 1, 'chart' => 0);
        }
        $closed = (float)$this->get($e, 'position_closed', 0);
        $open = (float)$this->get($e, 'position_open', 100);
        $at = $this->value($e, 'position_topic', isset($c['position_template']) ? 'position_template' : 'value_template');
        $at = is_numeric($at) && $open != $closed ? round(max(0, min(100, ($at - $closed) / ($open - $closed) * 100))) : '';
        $position = $this->range($e, 'position', 'set_position_topic', 'set_position_template', $at, messagesYandexName('open'), 0, 100, 1, '%', $part == '' ? 'open' : 'open-' . messagesYandexCode($e['key']),
            function ($v) use ($closed, $open) { return round($closed + $v / 100 * ($open - $closed)); });
        if ($position) {
            $d['controls'][] = $position + array('top' => 1);
        }
        $state = $this->value($e, 'state_topic');
        if (!$position || $at === '') {
            $words = array((string)$this->get($e, 'state_open', 'open') => 'opened', (string)$this->get($e, 'state_closed', 'closed') => 'closed', (string)$this->get($e, 'state_opening', 'opening') => 'opening',
                (string)$this->get($e, 'state_closing', 'closing') => 'closing');
            if ($at !== '') {
                $d['sensors'][] = array('key' => 'position', 'name' => messagesYandexName('open'), 'text' => $at . ' %', 'chart' => 0);
            } elseif (isset($words[$state])) {
                $d['sensors'][] = array('key' => 'position', 'name' => messagesLang('MESSAGES_MQTTD_STATE'), 'text' => messagesMqttdWord($words[$state]), 'chart' => 0);
            }
        }
    }

    // '' or an error
    public function set($id, $value, $command)
    {
        $this->devices();
        if ($command == 'press') {
            $id = (int)$value;
        }
        if (!isset($this->acts[$id])) {
            return 'not_found';
        }
        $run = $this->acts[$id];
        $list = $run($value);
        if (!is_array($list) || in_array(null, $list, true)) {
            return 'value';
        }
        if (!$this->client) {
            return 'offline';
        }
        foreach ($list as $message) {
            if (!$this->client->publish($message[0], $message[1], 0, $message[2])) {
                return 'offline';
            }
        }
        return '';
    }

    public function cap($id)
    {
        $this->devices();
        return isset($this->caps[$id]) ? $this->caps[$id] : array('title' => '');
    }

    // Once a minute: states when they change, numbers every five minutes, both at least once in an hour
    private function record($now)
    {
        $devices = $this->devices();
        if (!$this->client) {
            return;
        }
        $numbers = (int)date('i', $now) % (MESSAGES_YANDEX_STEP / 60) == 0;
        $last = messagesYandexHistoryLast('messages_mqttd_history');
        $values = array();
        foreach ($devices as $d) {
            if (!$d['online']) {
                continue;
            }
            foreach (array_merge(array_column($d['sensors'], 'chart'), array_column($d['controls'], 'chart'), isset($d['on']) ? array($d['on']['chart']) : array()) as $id) {
                if (!$id || !isset($this->caps[$id]) || (!$numbers && !$this->caps[$id]['state'])) {
                    continue;
                }
                $value = $this->caps[$id]['value'];
                $old = isset($last[$id]) ? $last[$id] : null;
                if (!$old || abs($old['VALUE'] - $value) > 0.0001 * max(1, abs($value)) || $now - $old['ADDED'] >= MESSAGES_YANDEX_BEAT) {
                    $values[] = '(' . (int)$id . ', ' . str_replace(',', '.', (string)$value) . ', ' . $now . ')';
                }
            }
        }
        if ($values) {
            SQLExec("INSERT INTO messages_mqttd_history (CAP_ID, VALUE, ADDED) VALUES " . implode(', ', $values));
        }
    }

    public function answer($ask)
    {
        if ($ask['do'] == 'set') {
            return array('error' => $this->set((int)$ask['id'], isset($ask['value']) ? $ask['value'] : '', isset($ask['command']) ? $ask['command'] : ''));
        }
        if ($ask['do'] == 'cap') {
            return $this->cap((int)$ask['id']);
        }
        return array('devices' => $this->devices(), 'live' => $this->client ? 1 : 0);
    }
}
