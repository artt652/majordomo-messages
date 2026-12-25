<?php
/*
 * sanoTTS (artt652/majordomo-sanotts) for the "Reader" chat. The file name is the name of the module.
 * title, tables (what changes the pronunciation), voices, render - see README.md
 */
return array(
    'title' => 'sanoTTS',
    'tables' => array('sanotts_rules'),
    'voices' => function ($module) {
        $voices = array();
        foreach ((array)glob(rtrim($module->config['VOICES_DIR'], '/') . '/*/meta.json') as $file) {
            $name = basename(dirname($file));
            $meta = @json_decode((string)@file_get_contents($file), true);
            $lang = isset($meta['espeak_voice']) ? sanotts::dictOf($meta['espeak_voice']) : '';
            $voices[] = array('id' => $name, 'title' => $name . ($lang != '' ? ' (' . sanotts::languageName($lang) . ')' : ''), 'lang' => $lang,
                'default' => $name == $module->config['VOICE']);
        }
        return $voices;
    },
    // $lead - silence before the text, seconds. Returns the path of a sound file in $dir or ''
    'render' => function ($module, $text, $voice, $lead, $dir) {
        $module->config = array('VOICE' => $voice, 'LEAD_SILENCE' => (string)$lead, 'CACHE_DIR' => $dir, 'USE_CACHE' => '0', 'CACHE_CLEANUP' => '0') + $module->config;
        return (string)$module->renderToCache($text);
    },
);
