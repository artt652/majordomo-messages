<?php
/*
 * piper_tts (golnet1/majordomo-piper_tts) for the "Reader" chat. The module gives a phrase only to all the browsers at once,
 * so its method of the synthesis is called from inside of the class.
 */
return array(
    'title' => 'Piper',
    'tables' => array('piper_dict'),
    'voices' => function ($module) {
        $voices = array();
        $files = glob(rtrim($module->config['MODELS_DIR'], '/') . '/*/*.onnx') ?: glob(rtrim($module->config['MODELS_DIR'], '/') . '/*.onnx');
        foreach ((array)$files as $file) {
            $name = basename($file, '.onnx');
            $voices[$name] = array('id' => $name, 'title' => $name, 'lang' => strtolower(substr($name, 0, 2)), 'default' => basename($module->config['MODEL'], '.onnx') == $name);
        }
        // Piper on another computer
        $name = basename($module->config['MODEL'], '.onnx');
        if (!$voices && strpos($module->config['PIPER_BIN'], '/') === false) {
            $voices[$name] = array('id' => $name, 'title' => $name, 'lang' => strtolower(substr($name, 0, 2)), 'default' => true);
        }
        return array_values($voices);
    },
    'render' => function ($module, $text, $voice, $lead, $dir) {
        $module->config['LEAD_SILENCE'] = (string)$lead;
        if (basename($module->config['MODEL'], '.onnx') != $voice) {
            $files = array_merge((array)glob(rtrim($module->config['MODELS_DIR'], '/') . '/*/*.onnx'), (array)glob(rtrim($module->config['MODELS_DIR'], '/') . '/*.onnx'));
            foreach ($files as $file) {
                if (basename($file, '.onnx') == $voice) {
                    $module->config['MODEL'] = $file;
                }
            }
        }
        $path = $dir . '/' . md5(uniqid('', true)) . '.wav';
        $render = Closure::bind(function ($text, $path) {
            $this->synthesizeToFile($text, $path);
        }, $module, get_class($module));
        $render($text, $path);
        return is_file($path) ? $path : '';
    },
);
