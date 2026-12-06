<?php
/**
 * 讀取 config/scanner_monitor.ini（Scanner Monitor Control Board）
 *
 *   ScannerMonitorConfig::get()   全部設定（每次請求只讀一次）
 *
 * spec 一律交給 modules/charts/ChartConfig.php 解析（與 charts 完全相同的規則）：
 *   有對應 chart → new ChartConfig('<chart>')
 *   沒有 chart   → 把本檔的 [monitor.<代號>.plot.<key>] 組成 ini 陣列交給 new ChartConfig(名稱, 陣列)
 *
 * 設定錯誤丟 ScannerMonitorConfigException，頁面會顯示訊息；
 * 單一 monitor 的 chart / spec 錯誤只記在該 monitor 的 'error'，不影響其他 monitor
 */
require_once AISLE_ROOT . '/modules/charts/ChartConfig.php';

class ScannerMonitorConfigException extends RuntimeException
{
}

class ScannerMonitorConfig
{
    const FILE = '/config/scanner_monitor.ini';
    const LABEL = 'config/scanner_monitor.ini';
    const MIN_REFRESH = 30;

    private static $cfg = null;

    /**
     * @return array array(
     *   'refresh_sec' => int（0 = 不自動更新）, 'pending_warn_hours' => float|null, 'stale_hours' => float|null,
     *   'due_warn_hours' => float, 'sample' => bool, 'models' => array(機型 => 比對字),
     *   'monitors' => array(代號 => array(
     *       'key', 'label', 'json_path', 'chart' => chart 名稱|'', 'max_days' => int|null,
     *       'max_days_tool' => array(機台小寫 => int), 'view' => null|array(身份),
     *       'plots' => array(plot 代號小寫 => ChartConfig 的 plot 陣列), 'plot_order' => array(代號),
     *       'models' => array(機型 => 比對字), 'spec_source' => 說明文字, 'error' => ''))
     */
    public static function get()
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $file = AISLE_ROOT . self::FILE;
        if (!is_file($file)) {
            throw new ScannerMonitorConfigException('找不到設定檔 ' . self::LABEL);
        }
        $ini = @parse_ini_file($file, true);
        if ($ini === false) {
            throw new ScannerMonitorConfigException('INI 解析失敗：' . self::LABEL . '（字串請加雙引號）');
        }

        $page = array_get($ini, 'page', array());
        $refresh = (int) self::number($page, 'refresh_sec', 0, 0, 86400, '[page] refresh_sec');
        if ($refresh > 0 && $refresh < self::MIN_REFRESH) {
            $refresh = self::MIN_REFRESH;
        }
        $models = array();
        foreach ($page as $k => $v) {
            if (strpos($k, 'model.') === 0 && substr($k, 6) !== '' && trim((string) $v) !== '') {
                $models[substr($k, 6)] = trim((string) $v);
            }
        }

        // 先把 [monitor.<代號>] 與 [monitor.<代號>.plot.<key>] 分開
        $sections = array();
        $plotSecs = array();
        foreach ($ini as $section => $conf) {
            if ($section === 'page') {
                continue;
            }
            if (preg_match('/^monitor\.([a-z0-9_]{1,32})$/', $section, $m)) {
                $sections[$m[1]] = $conf;
                continue;
            }
            if (preg_match('/^monitor\.([a-z0-9_]{1,32})\.plot\.([a-z][a-z0-9_]{0,63})$/', $section, $m)) {
                $plotSecs[$m[1]]['plot.' . $m[2]] = $conf;
                continue;
            }
            throw new ScannerMonitorConfigException(self::LABEL . ' 區段名稱錯誤：[' . $section .
                ']，應為 [page]、[monitor.<小寫代號>] 或 [monitor.<代號>.plot.<小寫代號>]');
        }
        foreach ($plotSecs as $key => $unused) {
            if (!isset($sections[$key])) {
                throw new ScannerMonitorConfigException(self::LABEL . ' 有 [monitor.' . $key . '.plot.…] 但沒有 [monitor.' . $key . ']');
            }
        }

        $monitors = array();
        foreach ($sections as $key => $conf) {
            $monitors[$key] = self::monitor($key, $conf, isset($plotSecs[$key]) ? $plotSecs[$key] : array(), $models);
        }

        self::$cfg = array(
            'refresh_sec'        => $refresh,
            'pending_warn_hours' => self::number($page, 'pending_warn_hours', null, 0, 100000, '[page] pending_warn_hours'),
            'stale_hours'        => self::number($page, 'stale_hours', null, 0, 100000, '[page] stale_hours'),
            'due_warn_hours'     => self::number($page, 'due_warn_hours', 24, 0, 100000, '[page] due_warn_hours'),
            'sample'             => self::bool(array_get($page, 'sample', '')),
            'models'             => $models,
            'monitors'           => $monitors,
        );
        return self::$cfg;
    }

    /** 這個身份看得到這個 monitor 嗎（view 沒寫 = 都看得到；ADMIN 一律看得到） */
    public static function canView($monitor, $role)
    {
        if ($role === 'ADMIN' || $monitor['view'] === null) {
            return true;
        }
        return in_array($role, $monitor['view'], true);
    }

    // ------------------------------------------------------------------

    private static function monitor($key, $conf, $plotSecs, $pageModels)
    {
        $where = self::LABEL . ' [monitor.' . $key . '] ';
        $label = trim((string) array_get($conf, 'label', ''));
        $path = trim((string) array_get($conf, 'json_path', ''));
        if ($path !== '' && $path[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
            throw new ScannerMonitorConfigException($where . 'json_path 必須是絕對路徑');
        }

        // max_days / max_days.<機台>
        $maxDays = null;
        $maxTool = array();
        foreach ($conf as $k => $v) {
            $k = (string) $k;
            if ($k !== 'max_days' && strpos($k, 'max_days.') !== 0) {
                continue;
            }
            $raw = trim((string) $v);
            if ($raw === '') {
                continue;
            }
            if (!ctype_digit($raw) || (int) $raw < 1) {
                throw new ScannerMonitorConfigException($where . $k . ' 必須是正整數（天）：' . $raw);
            }
            if ($k === 'max_days') {
                $maxDays = (int) $raw;
            } else {
                $tool = strtolower(trim(substr($k, 9)));
                if ($tool === '') {
                    throw new ScannerMonitorConfigException($where . $k . ' 格式錯誤，應為 max_days.<機台>');
                }
                $maxTool[$tool] = (int) $raw;
            }
        }

        // view
        $view = null;
        if (array_key_exists('view', $conf)) {
            $view = array();
            foreach (explode(',', (string) $conf['view']) as $r) {
                $r = strtoupper(trim($r));
                if ($r !== '') {
                    $view[] = $r;
                }
            }
        }

        $out = array(
            'key'           => $key,
            'label'         => $label !== '' ? $label : strtoupper($key),
            'json_path'     => $path,
            'chart'         => '',
            'max_days'      => $maxDays,
            'max_days_tool' => $maxTool,
            'view'          => $view,
            'plots'         => array(),
            'plot_order'    => array(),
            'models'        => $pageModels,
            'spec_source'   => '',
            'error'         => '',
        );

        // spec：chart 或本檔
        $chart = array_key_exists('chart', $conf) ? trim((string) $conf['chart']) : null;
        if ($chart === null) {
            $auto = ChartConfig::nameForPage($key);
            $chart = $auto !== null ? $auto : '';
        }
        try {
            $cc = null;
            if ($chart !== '') {
                $name = ChartConfig::nameForPage($chart);
                if ($name === null) {
                    throw new RuntimeException('找不到 charts/' . $chart . '.ini（' . $where . 'chart）');
                }
                $cc = new ChartConfig($name);
                $out['chart'] = $name;
                $out['spec_source'] = 'charts/' . $name . '.ini';
                $out['models'] = $cc->models();
            } elseif ($plotSecs) {
                $pageIni = array();
                foreach ($pageModels as $m => $needle) {
                    $pageIni['model.' . $m] = $needle;
                }
                $cc = new ChartConfig('mon_' . substr($key, 0, 27), array_merge(array('page' => $pageIni), $plotSecs), self::LABEL . ' [monitor.' . $key . '.plot.*]');
                $out['spec_source'] = self::LABEL;
            }
            if ($cc !== null) {
                foreach ($cc->plots() as $p) {
                    $out['plots'][strtolower($p['id'])] = $p;
                    $out['plot_order'][] = strtolower($p['id']);
                }
            }
        } catch (RuntimeException $e) {
            $out['error'] = $e->getMessage();
        }
        return $out;
    }

    private static function number($sec, $key, $default, $min, $max, $where)
    {
        $v = trim((string) array_get($sec, $key, ''));
        if ($v === '') {
            return $default;
        }
        if (!is_numeric($v)) {
            throw new ScannerMonitorConfigException(self::LABEL . ' ' . $where . ' 必須是數字（目前是「' . $v . '」）');
        }
        $v = (float) $v;
        if ($v < $min || $v > $max) {
            throw new ScannerMonitorConfigException(self::LABEL . ' ' . $where . ' 必須介於 ' . $min . ' ~ ' . $max);
        }
        return $v;
    }

    /** parse_ini_file 會把 On 轉成 "1"、Off 轉成 "" */
    private static function bool($v)
    {
        $v = strtolower(trim((string) $v));
        return $v === '1' || $v === 'on' || $v === 'yes' || $v === 'true';
    }
}
