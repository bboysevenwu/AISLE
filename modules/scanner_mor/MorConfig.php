<?php
/**
 * 讀取 config/scanner_mor.ini（MOR 降速 Analyzer）
 *
 *   ScannerMorConfig::get()            全部設定（每次請求只讀一次）
 *   ScannerMorConfig::modelOf($tool)   機台代號 → 機型代號（含 PAN → PAN ...），都不含回傳 ''
 *
 * 設定錯誤丟 ScannerMorConfigException，頁面會顯示訊息
 */
class ScannerMorConfigException extends RuntimeException
{
}

class ScannerMorConfig
{
    const FILE = '/config/scanner_mor.ini';

    private static $cfg = null;

    /**
     * @return array array(
     *   'models' => array(代號 => 顯示名稱),
     *   'files'  => array(代號 => 路徑),
     *   'wafer'  => array('diameter','grid','margin'),
     *   'match'  => array('center_tol','area_tol','cover_eps','max_rows'),
     *   'sample' => bool)
     */
    public static function get()
    {
        if (self::$cfg !== null) {
            return self::$cfg;
        }
        $file = AISLE_ROOT . self::FILE;
        $label = 'config/scanner_mor.ini';
        if (!is_file($file)) {
            throw new ScannerMorConfigException('找不到設定檔 ' . $label);
        }
        $ini = @parse_ini_file($file, true);
        if ($ini === false) {
            throw new ScannerMorConfigException('INI 解析失敗：' . $label . '（字串請加雙引號）');
        }

        $models = array();
        foreach (array_get($ini, 'models', array()) as $k => $v) {
            $k = strtoupper(trim($k));
            if (!preg_match('/^[A-Z0-9_]{1,16}$/', $k)) {
                throw new ScannerMorConfigException($label . ' [models] 的代號只能是英數字（目前是「' . $k . '」）');
            }
            $models[$k] = trim((string) $v) !== '' ? (string) $v : $k;
        }
        if (!$models) {
            throw new ScannerMorConfigException($label . ' 的 [models] 沒有任何機型');
        }

        $files = array();
        foreach ($models as $m => $name) {
            $sec = array_get($ini, 'file.' . $m, array());
            $path = trim((string) array_get($sec, 'path', ''));
            if ($path !== '' && $path[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)) {
                throw new ScannerMorConfigException($label . ' [file.' . $m . '] path 必須是絕對路徑');
            }
            $files[$m] = $path;
        }

        $w = array_get($ini, 'wafer', array());
        $wafer = array(
            'diameter' => self::number($w, 'diameter', 300, 1, 1000, '[wafer] diameter'),
            'grid'     => self::number($w, 'grid', 50, 0, 1000, '[wafer] grid'),
            'margin'   => self::number($w, 'margin', 20, 0, 500, '[wafer] margin'),
        );

        $mt = array_get($ini, 'match', array());
        $match = array(
            'center_tol' => self::number($mt, 'center_tol', 5, 0, 50, '[match] center_tol'),
            'area_tol'   => self::number($mt, 'area_tol', 10, 0, 100, '[match] area_tol'),
            'cover_eps'  => self::number($mt, 'cover_eps', 0.01, 0, 5, '[match] cover_eps'),
            'max_rows'   => (int) self::number($mt, 'max_rows', 100, 1, 1000, '[match] max_rows'),
        );

        $view = array_get($ini, 'view', array());
        $sample = self::bool(array_get($view, 'sample', ''));

        self::$cfg = array(
            'models' => $models,
            'files'  => $files,
            'wafer'  => $wafer,
            'match'  => $match,
            'sample' => $sample,
        );
        return self::$cfg;
    }

    /** 機台代號 → 機型：代號包含 [models] 的代號就屬於該機型（依 [models] 順序，先符合先用） */
    public static function modelOf($tool)
    {
        $cfg = self::get();
        $t = strtoupper($tool);
        foreach ($cfg['models'] as $m => $name) {
            if (strpos($t, $m) !== false) {
                return $m;
            }
        }
        return '';
    }

    // ------------------------------------------------------------------

    private static function number($sec, $key, $default, $min, $max, $where)
    {
        $v = trim((string) array_get($sec, $key, ''));
        if ($v === '') {
            return $default;
        }
        if (!is_numeric($v)) {
            throw new ScannerMorConfigException('config/scanner_mor.ini ' . $where . ' 必須是數字（目前是「' . $v . '」）');
        }
        $v = (float) $v;
        if ($v < $min || $v > $max) {
            throw new ScannerMorConfigException('config/scanner_mor.ini ' . $where . ' 必須介於 ' . $min . ' ~ ' . $max);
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
