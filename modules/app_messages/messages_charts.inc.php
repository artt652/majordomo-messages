<?php
/*
 * Charts on the "Messages" page - from the charts module (sergejey/majordomo-charts).
 * The module is used as it is: its table, its page /module/charts.html and charts::getImageData() for the pictures.
 * No module or no charts - no "Charts" chat. Pictures are always drawn on this server (PHP GD),
 * nothing is sent to the Highcharts export server. A chart gets a picture after it was opened in its editor.
 */

function messagesChartsEnabled()
{
    static $enabled = null;
    if ($enabled === null) {
        $enabled = is_file(DIR_MODULES . 'charts/charts.class.php') && SQLSelectOne("SHOW TABLES LIKE 'charts'") && SQLSelectOne("SELECT ID FROM charts LIMIT 1");
    }
    return $enabled;
}

// Who has the "Charts" chat: '' - everyone, users - users of MajorDoMo, admins, off
function messagesChartsAccess($config)
{
    $access = isset($config['MESSAGES_CHARTS_ACCESS']) ? (string)$config['MESSAGES_CHARTS_ACCESS'] : '';
    return in_array($access, array('users', 'admins', 'off'), true) ? $access : '';
}

function messagesChartsAllowed($config, $user_id, $is_admin)
{
    $access = messagesChartsAccess($config);
    return $access != 'off' && ($access != 'users' || $user_id || $is_admin) && ($access != 'admins' || $is_admin) && messagesChartsEnabled();
}

function messagesChartsList()
{
    $list = array();
    foreach (SQLSelect("SELECT ID, TITLE, SUBTITLE, THEME FROM charts ORDER BY TITLE, ID") as $row) {
        // the colour of the window while the chart is loading: without a theme of its own a chart has the one of MajorDoMo
        $theme = !empty($row['THEME']) ? $row['THEME'] : (defined('SETTINGS_THEME') ? SETTINGS_THEME : '');
        $list[] = array('id' => (int)$row['ID'], 'title' => ((string)$row['TITLE'] !== '') ? (string)$row['TITLE'] : '#' . $row['ID'], 'subtitle' => (string)$row['SUBTITLE'],
            'dark' => preg_match('/dark|^gray$/', $theme) ? 1 : 0);
    }
    return $list;
}

// The module version that draws without the export server, and PHP with GD and FreeType
function messagesChartsCanDraw()
{
    return is_file(DIR_MODULES . 'charts/charts_image.class.php') && function_exists('imagecreatetruecolor') && function_exists('imagettftext');
}

// What is on the screen: period (number and its unit in minutes), zoom of the X axis, hidden series
function messagesChartView($view)
{
    $view = is_array($view) ? $view : array();
    $res = array('period' => '', 'min' => null, 'max' => null, 'hidden' => array());
    if (!empty($view['hd']) && !empty($view['ht']) && (int)$view['hd'] > 0 && (int)$view['ht'] > 0) {
        $res['period'] = '&p_hd=' . (int)$view['hd'] . '&p_ht=' . (int)$view['ht'];
    }
    if (isset($view['min'], $view['max']) && is_numeric($view['min']) && is_numeric($view['max']) && $view['min'] < $view['max']) {
        $res['min'] = (float)$view['min'];
        $res['max'] = (float)$view['max'];
    }
    if (isset($view['hidden']) && (string)$view['hidden'] !== '') {
        $res['hidden'] = array_map('intval', explode(',', (string)$view['hidden']));
    }
    return $res;
}

// The charts module that draws only here and as the chart is shown
function messagesChartsModule($view)
{
    include_once(DIR_MODULES . 'charts/charts.class.php');
    if (!class_exists('messagesChartsLocal', false)) {
        class messagesChartsLocal extends charts
        {
            public $messagesView = array();

            function imageFromServer($chart_config)
            {
                return false;
            }

            function imageSeriesData($chart, $properties, $chart_config)
            {
                $view = $this->messagesView;
                if ($view['period'] != '' && $chart['HISTORY_DEPTH'] > 0) {
                    $chart['ID'] .= $view['period']; // the ID goes into the address of the data
                }
                $chart_config = parent::imageSeriesData($chart, $properties, $chart_config);
                if ($view['min'] !== null) {
                    if (isset($chart_config->xAxis) && is_array($chart_config->xAxis) && isset($chart_config->xAxis[0]) && is_object($chart_config->xAxis[0])) {
                        $axis = $chart_config->xAxis[0];
                    } else {
                        if (!isset($chart_config->xAxis) || !is_object($chart_config->xAxis)) {
                            $chart_config->xAxis = new stdClass();
                        }
                        $axis = $chart_config->xAxis;
                    }
                    $axis->min = $view['min'];
                    $axis->max = $view['max'];
                }
                foreach ($view['hidden'] as $i) {
                    if (isset($chart_config->series[$i]) && is_object($chart_config->series[$i])) {
                        $chart_config->series[$i]->visible = false;
                    }
                }
                return $chart_config;
            }
        }
    }
    $module = new messagesChartsLocal();
    $module->messagesView = messagesChartView($view);
    return $module;
}

// PNG of the chart or ''
function messagesChartPicture($id, $view = array(), $width = 1000, $height = 560)
{
    if (!messagesChartsEnabled() || !messagesChartsCanDraw()) {
        return '';
    }
    $png = messagesChartsModule($view)->getImageData((int)$id, $height, $width);
    return is_string($png) ? $png : '';
}

// The picture as an attachment: path from the web root or ''
function messagesChartFile($id, $view = array())
{
    $png = messagesChartPicture($id, $view);
    if ($png == '') {
        return '';
    }
    $path = 'cms/cached/terminals/' . md5(uniqid('', true) . mt_rand()) . '.png';
    if (!is_dir(ROOT . 'cms/cached/terminals')) {
        @mkdir(ROOT . 'cms/cached/terminals', 0777, true);
    }
    return @file_put_contents(ROOT . $path, $png) ? $path : '';
}
