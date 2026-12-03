<?php
/**
 * MOR 降速區文字檔：讀檔 + 逐行解析 + 快取
 *
 * 每行格式（找關鍵字解析，不依賴逗號位置；多餘空白、大小寫、CRLF、UTF-8 BOM 都可以）：
 *   APAN01, Slot0, XY-corr: 130.00mm, 60.00mm, Length/Width: 26.00mm, 8.00mm, Area: 208.00 mm^2, Scan speed: 400.0 mm/s, Step speed: 3000.0 mm/s
 *   必要：機台、Slot、XY-corr 兩個數字、Length/Width 兩個數字（> 0）
 *   選用：Area（沒有就用 L × W）、Scan speed、Step speed
 *
 * - 空白行、# 或 ; 開頭的行跳過（不算壞行）
 * - 壞行整行略過，記錄行號、原因、原文前 120 字
 * - 機型依機台代號判斷（ScannerMorConfig::modelOf），代號不含任何機型也算壞行
 * - 檔案修改時間或大小改變才重新解析，結果快取在 storage/cache/
 */
class ScannerMorReader
{
    const CACHE_VERSION = 1;
    const MAX_BAD = 200;     // 每個檔最多記幾筆壞行明細
    const NUM = '([-+]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][-+]?\d+)?)';

    private static $loaded = null;

    /**
     * 讀所有機型的檔案
     * @return array array(
     *   'files' => array(檔案機型 => array('model','path','status' => ok|off|missing|error|sample,'message','updated','bad','badLines')),
     *   'rows'  => array(array('id','tool','model','slot','sn','x','y','l','w','area','areaCalc','scan','step','file','line','warn')))
     */
    public static function all()
    {
        if (self::$loaded !== null) {
            return self::$loaded;
        }
        $cfg = ScannerMorConfig::get();
        $files = array();
        $rows = array();
        foreach ($cfg['files'] as $fm => $path) {
            if ($cfg['sample']) {
                $parsed = self::parseText(self::sampleText($fm));
                $info = array('status' => 'sample', 'path' => '', 'updated' => date('Y-m-d') . ' 08:00',
                    'message' => '目前使用範例資料（config/scanner_mor.ini [view] sample = On）。填好 [file.' . $fm . '] path 後把 sample 改成 Off。');
            } else {
                $parsed = self::load($path, $fm);
                $info = array('status' => $parsed['status'], 'path' => $path, 'updated' => $parsed['updated'], 'message' => $parsed['message']);
            }
            $bad = $parsed['bad'];
            $badLines = $parsed['badLines'];
            foreach ($parsed['rows'] as $r) {
                $m = ScannerMorConfig::modelOf($r['tool']);
                if ($m === '') {
                    $bad++;
                    if (count($badLines) < self::MAX_BAD) {
                        $badLines[] = array('line' => $r['line'], 'reason' => '機台代號不含任何機型（' . implode(' / ', array_keys($cfg['models'])) . '）', 'text' => $r['tool'] . ', ' . $r['slot'] . ', ...');
                    }
                    continue;
                }
                $r['model'] = $m;
                $r['file'] = $fm;
                $r['id'] = $fm . ':' . $r['line'];
                if ($m !== $fm) {
                    $r['warn'][] = 'file';
                }
                $rows[] = $r;
            }
            usort($badLines, array('ScannerMorReader', 'byLine'));
            $files[$fm] = array_merge($info, array(
                'model'    => $fm,
                'bad'      => $bad,
                'badLines' => $badLines,
                'count'    => count($parsed['rows']),
            ));
        }
        self::$loaded = array('files' => $files, 'rows' => $rows);
        return self::$loaded;
    }

    /** 某機型的機台清單與各台的降速區（機型依機台代號判斷，不論放在哪個檔） */
    public static function forModel($model)
    {
        $all = self::all();
        $tools = array();
        foreach ($all['rows'] as $r) {
            if ($r['model'] === $model) {
                $tools[$r['tool']][] = $r;
            }
        }
        ksort($tools, SORT_NATURAL);
        foreach ($tools as $t => $list) {
            usort($list, array('ScannerMorReader', 'bySlot'));
            $tools[$t] = $list;
        }
        return $tools;
    }

    /** 匯出用：原始文字（範例模式時是範例文字），找不到檔案回傳 null */
    public static function rawText($model, &$filename)
    {
        $cfg = ScannerMorConfig::get();
        if ($cfg['sample']) {
            $filename = 'MOR_' . $model . '_sample.txt';
            return self::sampleText($model);
        }
        $path = $cfg['files'][$model];
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $filename = basename($path);
        return file_get_contents($path);
    }

    /**
     * 解析整個文字檔
     * @return array array('rows' => array(...), 'bad' => 壞行數, 'badLines' => array(array('line','reason','text')))
     */
    public static function parseText($text)
    {
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") {
            $text = substr($text, 3);
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $rows = array();
        $bad = 0;
        $badLines = array();
        foreach ($lines as $i => $raw) {
            $line = trim($raw);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            $reason = '';
            $row = self::parseLine($line, $reason);
            if ($row === null) {
                $bad++;
                if (count($badLines) < self::MAX_BAD) {
                    $badLines[] = array('line' => $i + 1, 'reason' => $reason, 'text' => self::cut($line, 120));
                }
                continue;
            }
            $row['line'] = $i + 1;
            $rows[] = $row;
        }
        return array('rows' => $rows, 'bad' => $bad, 'badLines' => $badLines);
    }

    /** 解析一行；失敗回傳 null，$reason 填原因 */
    public static function parseLine($line, &$reason)
    {
        $n = self::NUM;
        if (!preg_match('/^([^,]+),([^,]+),(.*)$/s', $line, $m)) {
            $reason = '缺少「機台, Slot,」欄位';
            return null;
        }
        $tool = strtoupper(trim($m[1]));
        $slot = trim($m[2]);
        $rest = $m[3];
        if (!preg_match('/^[A-Z0-9_\-]{1,32}$/', $tool)) {
            $reason = '機台代號格式錯誤';
            return null;
        }
        if ($slot === '' || strlen($slot) > 32 || preg_match('/[:<>"]/', $slot)) {
            $reason = 'Slot 欄位格式錯誤';
            return null;
        }
        if (!preg_match('/XY-?corr\s*:\s*' . $n . '\s*(?:mm)?\s*,\s*' . $n . '/i', $rest, $xy)) {
            $reason = '找不到 XY-corr 的兩個數字';
            return null;
        }
        if (!preg_match('/Length\s*\/\s*Width\s*:\s*' . $n . '\s*(?:mm)?\s*,\s*' . $n . '/i', $rest, $lw)) {
            $reason = '找不到 Length/Width 的兩個數字';
            return null;
        }
        $x = (float) $xy[1];
        $y = (float) $xy[2];
        $l = (float) $lw[1];
        $w = (float) $lw[2];
        if ($l <= 0 || $w <= 0) {
            $reason = 'Length / Width 必須大於 0';
            return null;
        }
        if (abs($x) > 10000 || abs($y) > 10000 || $l > 10000 || $w > 10000) {
            $reason = '數值超出合理範圍';
            return null;
        }
        $warn = array();
        $calc = $l * $w;
        $area = $calc;
        $areaCalc = true;
        if (preg_match('/Area\s*:\s*' . $n . '/i', $rest, $a)) {
            $area = (float) $a[1];
            $areaCalc = false;
            if (abs($area - $calc) > $calc * 0.01) {
                $warn[] = 'area';
            }
        }
        $scan = preg_match('/Scan\s*speed\s*:\s*' . $n . '/i', $rest, $s) ? (float) $s[1] : null;
        $step = preg_match('/Step\s*speed\s*:\s*' . $n . '/i', $rest, $s) ? (float) $s[1] : null;
        $sn = preg_match('/(\d+)/', $slot, $d) ? (int) $d[1] : null;

        return array(
            'tool' => $tool, 'slot' => $slot, 'sn' => $sn,
            'x' => $x, 'y' => $y, 'l' => $l, 'w' => $w,
            'area' => $area, 'areaCalc' => $areaCalc,
            'scan' => $scan, 'step' => $step, 'warn' => $warn,
        );
    }

    // ------------------------------------------------------------------

    private static function load($path, $fm)
    {
        $base = array('status' => 'ok', 'message' => '', 'updated' => '', 'rows' => array(), 'bad' => 0, 'badLines' => array());
        if ($path === '') {
            $base['status'] = 'off';
            $base['message'] = '尚未設定 [file.' . $fm . '] path';
            return $base;
        }
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $base['status'] = 'missing';
            $base['message'] = '找不到文字檔：' . $path;
            return $base;
        }
        if (!is_readable($path)) {
            $base['status'] = 'error';
            $base['message'] = '文字檔無法讀取（權限）：' . $path;
            return $base;
        }
        $mtime = filemtime($path);
        $sig = $mtime . '-' . filesize($path);
        $base['updated'] = date('Y-m-d H:i:s', $mtime);

        $cacheFile = AISLE_STORAGE . '/cache/scanner_mor_' . md5($path) . '.json';
        if (is_file($cacheFile)) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && array_get($cached, 'v') === self::CACHE_VERSION && array_get($cached, 'sig') === $sig) {
                return array_merge($base, $cached['data']);
            }
        }

        $parsed = self::parseText((string) file_get_contents($path));
        $dir = dirname($cacheFile);
        if (is_dir($dir) && is_writable($dir)) {
            $tmp = $cacheFile . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, json_encode(array('v' => self::CACHE_VERSION, 'sig' => $sig, 'data' => $parsed))) !== false) {
                @rename($tmp, $cacheFile);
            }
        }
        return array_merge($base, $parsed);
    }

    public static function bySlot($a, $b)
    {
        $sa = $a['sn'] === null ? PHP_INT_MAX : $a['sn'];
        $sb = $b['sn'] === null ? PHP_INT_MAX : $b['sn'];
        if ($sa !== $sb) {
            return $sa < $sb ? -1 : 1;
        }
        $c = strcmp($a['slot'], $b['slot']);
        if ($c !== 0) {
            return $c;
        }
        $c = strcmp($a['file'], $b['file']);
        if ($c !== 0) {
            return $c;
        }
        return $a['line'] - $b['line'];
    }

    public static function byLine($a, $b)
    {
        return $a['line'] - $b['line'];
    }

    /** 文字截斷（以 UTF-8 字元為單位，不依賴 mbstring） */
    private static function cut($s, $max)
    {
        if (preg_match('/^.{0,' . $max . '}/us', $s, $m)) {
            return strlen($m[0]) < strlen($s) ? $m[0] . '…' : $m[0];
        }
        return substr($s, 0, $max);
    }

    /** 範例資料：每次相同；含同一 slot 多行、超出晶圓的區域、兩行格式錯誤 */
    private static function sampleText($fm)
    {
        $cfg = ScannerMorConfig::get();
        $models = array_keys($cfg['models']);
        $idx = array_search($fm, $models);
        $lines = array('# MOR 降速區範例資料（' . $fm . '）');
        $presets = array(
            array(130, 60, 26, 8, 400), array(127, 63, 26, 8, 350), array(50, 0, 26, 16, 300),
            array(-60, 70, 26, 8, 400), array(0, -100, 10, 10, 250), array(-110, -40, 20, 12, 350),
            array(90, -95, 26, 8, 380), array(-20, 125, 26, 6, 400), array(128, 62, 30, 12, 300),
            array(-135, 30, 16, 26, 320), array(125, 60, 24, 8, 400), array(20, 40, 8, 26, 360),
        );
        for ($t = 1; $t <= 4; $t++) {
            $tool = 'A' . $fm . sprintf('%02d', $t);
            $h = abs(crc32($tool));
            $n = 3 + $h % 4;
            for ($k = 0; $k < $n; $k++) {
                $p = $presets[($h + $k * 5 + $idx * 3) % count($presets)];
                $dx = (($h >> ($k + 1)) % 5) - 2;
                $dy = (($h >> ($k + 3)) % 5) - 2;
                $lines[] = sprintf('%s, Slot%d, XY-corr: %.2fmm, %.2fmm, Length/Width: %.2fmm, %.2fmm, Area: %.2f mm^2, Scan speed: %.1f mm/s, Step speed: %.1f mm/s',
                    $tool, $k, $p[0] + $dx, $p[1] + $dy, $p[2], $p[3], $p[2] * $p[3], $p[4], 3000);
            }
            if ($t === 1) {
                // 同一個 slot 多行：每一行都有效
                $lines[] = sprintf('%s, Slot1, XY-corr: %.2fmm, %.2fmm, Length/Width: 26.00mm, 8.00mm, Area: 208.00 mm^2, Scan speed: 350.0 mm/s, Step speed: 2500.0 mm/s', $tool, -60, 90);
            }
        }
        if ($idx === 0) {
            $lines[] = 'A' . $fm . '02, Slot9, XY-corr: abc, 10.00mm, Length/Width: 26.00mm, 8.00mm';
            $lines[] = 'A' . $fm . '03 Slot9 broken line';
        }
        return implode("\n", $lines) . "\n";
    }
}
