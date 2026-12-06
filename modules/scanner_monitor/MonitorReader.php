<?php
/**
 * 讀取一個 monitor 的 JSON 檔（config/scanner_monitor.ini [monitor.<代號>] json_path）
 *
 *   ScannerMonitorReader::load($monitor, $sample, $now)
 *
 * JSON 格式（機台 → In_tool / In_db）：
 *   {"updated": "2026-12-06 08:00:00",
 *    "data": {"APAN01": {"In_tool": {"d": "2026-12-05 01:00:00", "lot_id": "UXA012345.00"},
 *                        "In_db":   {"d": "2026-12-02 11:00:00", "lot_id": "UXB012345.00",
 *                                    "v": {"m1bf_z": [32.1, 32.4], "m1bf_ry": [0.2, 0.1]}}}}}
 *   "updated" 可省略；"data" 這層也可以省略。In_tool / In_db 的 key 不分大小寫（in_tool、IN_DB 都可以）
 *
 * 回傳 array(
 *   'status'  => ok | off（沒設定路徑）| missing | error,
 *   'message' => 錯誤 / 提示訊息,
 *   'updated' => 資料時間字串（JSON 的 updated，沒有則為檔案修改時間）,
 *   'mtime'   => 檔案修改時間（unix 秒，範例資料 = 現在）,
 *   'tools'   => array(機台大寫 => array(
 *                  'in_tool' => array('t' => unix 秒, 'd' => 原字串, 'lot' => lot_id)|null,
 *                  'in_db'   => array('t', 'd', 'lot', 'v' => array(key 小寫 => array(值|null...)))|null,
 *                  'warn'    => array(提示訊息))))
 */
class ScannerMonitorReader
{
    /** JSON 檔大小上限（避免誤設成超大檔把 PHP 記憶體吃光） */
    const MAX_BYTES = 20971520;

    public static function load($monitor, $sample, $now)
    {
        if ($sample) {
            return self::sample($monitor, $now);
        }
        $base = array('status' => 'ok', 'message' => '', 'updated' => '', 'mtime' => null, 'tools' => array());
        $path = $monitor['json_path'];
        if ($path === '') {
            $base['status'] = 'off';
            $base['message'] = '尚未設定 JSON 檔（[monitor.' . $monitor['key'] . '] json_path）';
            return $base;
        }
        clearstatcache(true, $path);
        if (!is_file($path)) {
            $base['status'] = 'missing';
            $base['message'] = '找不到 JSON 檔：' . $path;
            return $base;
        }
        if (!is_readable($path)) {
            $base['status'] = 'error';
            $base['message'] = 'JSON 檔無法讀取（權限）：' . $path;
            return $base;
        }
        if (filesize($path) > self::MAX_BYTES) {
            $base['status'] = 'error';
            $base['message'] = 'JSON 檔超過 20MB，不讀取：' . $path;
            return $base;
        }
        $base['mtime'] = filemtime($path);
        $text = (string) @file_get_contents($path);
        if (substr($text, 0, 3) === "\xEF\xBB\xBF") {
            $text = substr($text, 3);   // 去掉 UTF-8 BOM
        }
        $json = json_decode($text, true);
        if (!is_array($json)) {
            $base['status'] = 'error';
            $base['message'] = 'JSON 格式錯誤（' . self::jsonError() . '）：' . $path .
                (strpos($text, "'") !== false && strpos($text, '"') === false ? '。看起來是單引號格式，請產生端改用 Python json.dump 輸出' : '');
            return $base;
        }

        $base['updated'] = isset($json['updated']) && is_string($json['updated']) ? $json['updated'] : date('Y-m-d H:i:s', $base['mtime']);
        $data = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
        foreach ($data as $tool => $row) {
            if ($tool === 'updated' || !is_array($row)) {
                continue;
            }
            $base['tools'][strtoupper(trim((string) $tool))] = self::tool($row);
        }
        ksort($base['tools']);
        return $base;
    }

    // ------------------------------------------------------------------

    /** 一台機台的資料 → 正規化 */
    private static function tool($row)
    {
        $out = array('in_tool' => null, 'in_db' => null, 'warn' => array());
        $lower = array();
        foreach ($row as $k => $v) {
            $lower[strtolower((string) $k)] = $v;
        }
        foreach (array('in_tool', 'in_db') as $k) {
            if (!isset($lower[$k]) || !is_array($lower[$k])) {
                continue;
            }
            $src = array();
            foreach ($lower[$k] as $kk => $vv) {
                $src[strtolower((string) $kk)] = $vv;
            }
            $d = isset($src['d']) ? trim((string) $src['d']) : '';
            $t = $d !== '' ? strtotime($d) : false;
            if ($t === false) {
                $out['warn'][] = ($k === 'in_tool' ? 'In_tool' : 'In_db') . ' 的時間 d 無法解析：「' . $d . '」';
                continue;
            }
            $item = array('t' => $t, 'd' => date('Y-m-d H:i:s', $t), 'lot' => isset($src['lot_id']) ? (string) $src['lot_id'] : '');
            if ($k === 'in_db') {
                $item['v'] = array();
                if (isset($src['v']) && is_array($src['v'])) {
                    foreach ($src['v'] as $key => $vals) {
                        if (!is_array($vals)) {
                            $vals = array($vals);   // 單一值也接受
                        }
                        $list = array();
                        foreach ($vals as $x) {
                            $list[] = is_numeric($x) ? (float) $x : null;
                        }
                        $item['v'][strtolower((string) $key)] = $list;
                    }
                }
            }
            $out[$k] = $item;
        }
        return $out;
    }

    private static function jsonError()
    {
        if (!function_exists('json_last_error')) {
            return '無法解析';
        }
        switch (json_last_error()) {
            case JSON_ERROR_SYNTAX:
                return '語法錯誤';
            case JSON_ERROR_UTF8:
                return '編碼不是 UTF-8';
            case JSON_ERROR_DEPTH:
                return '層數太深';
            default:
                return '無法解析';
        }
    }

    /**
     * 範例資料（[page] sample = On）：時間以現在往前推，值依 spec 產生；固定幾台做成超規 / 待量測 / 快到期
     * 讓各種狀態在畫面上都看得到
     */
    private static function sample($monitor, $now)
    {
        $tools = array('APAN01', 'APAN02', 'APAN03', 'APAN04', 'APAP01', 'APAP02', 'APAP03', 'APAP04');
        $plots = $monitor['plots'];
        if (!$plots) {
            $plots = array('value' => array('id' => 'value', 'params' => array('VALUE_1', 'VALUE_2'), 'spec' => array(), 'offset' => false));
        }
        $seed = abs(crc32($monitor['key']));
        $days = $monitor['max_days'] ? $monitor['max_days'] : 4;
        $out = array();
        foreach ($tools as $i => $tool) {
            $r = ($seed + $i * 7919) % 1000 / 1000;   // 0 ~ 1，每個 monitor、每台不同
            // 過機時間：大多在期限內，第 (seed % 8) 台快到期，第 ((seed+3) % 8) 台逾期
            $ageH = ($days * 24) * (0.15 + 0.6 * $r);
            if ($i === $seed % 8) {
                $ageH = $days * 24 - 9;
            } elseif ($i === ($seed + 3) % 8) {
                $ageH = $days * 24 + 7;
            }
            $toolT = $now - (int) ($ageH * 3600);
            $pending = ($i % 3 === 1);
            $dbT = $pending ? $toolT - (int) ((10 + 60 * $r) * 3600) : $toolT + (int) ((2 + 10 * $r) * 3600);
            if ($dbT > $now) {
                $dbT = $now - 600;
            }
            $lotA = sprintf('UX%s%06d.00', chr(65 + $i), 12345 + $i * 11);
            $lotB = $pending ? sprintf('UX%s%06d.00', chr(65 + $i), 12000 + $i * 7) : $lotA;

            $v = array();
            foreach ($plots as $pid => $p) {
                $vals = array();
                foreach ($p['params'] as $j => $param) {
                    $level = 0;
                    if ($i === ($seed + 2) % 8 && $j === 0) {
                        $level = 2;    // OOS
                    } elseif ($i === ($seed + 5) % 8 && $j === count($p['params']) - 1) {
                        $level = 1;    // OOC
                    }
                    $vals[] = self::sampleValue($p, $tool, $param, $level, ($r + $j * 0.37) - floor($r + $j * 0.37), $monitor['models']);
                }
                $v[$pid] = $vals;
            }
            $out[$tool] = array(
                'in_tool' => array('t' => $toolT, 'd' => date('Y-m-d H:i:s', $toolT), 'lot' => $lotA),
                'in_db'   => array('t' => $dbT, 'd' => date('Y-m-d H:i:s', $dbT), 'lot' => $lotB, 'v' => $v),
                'warn'    => array(),
            );
        }
        return array(
            'status'  => 'ok',
            'message' => '目前使用範例資料（config/scanner_monitor.ini [page] sample = On）。準備好 JSON 檔後填 json_path 並把 sample 改成 Off。',
            'updated' => date('Y-m-d H:i:s', $now),
            'mtime'   => $now,
            'tools'   => $out,
        );
    }

    /** 依 spec 產生一個範例值：level 0 = 正常、1 = OOC、2 = OOS；$r 0 ~ 1 */
    private static function sampleValue($p, $tool, $param, $level, $r, $models)
    {
        $lim = ScannerMonitorJudge::limits($p, $tool, $param, $models);
        $uo = $lim['upper_ooc'];
        $us = $lim['upper_oos'];
        $lo = $lim['lower_ooc'];
        $center = isset($lim['target']) ? $lim['target'] : null;
        if ($center === null) {
            if ($uo !== null && $lo !== null) {
                $center = ($uo + $lo) / 2;
            } elseif ($uo !== null) {
                $center = $uo * 0.6;
            } elseif ($lo !== null) {
                $center = $lo * 1.4;
            } else {
                $center = 30;
            }
        }
        $half = $uo !== null ? abs($uo - $center) : ($lo !== null ? abs($center - $lo) : 2);
        if ($half == 0) {
            $half = 1;
        }
        if ($level === 2 && $us !== null) {
            return round($us + $half * 0.2, 2);
        }
        if ($level === 2 && $uo !== null) {
            return round($uo + $half * 0.3, 2);
        }
        if ($level === 1 && $uo !== null) {
            return round($us !== null ? ($uo + $us) / 2 : $uo + $half * 0.1, 2);
        }
        return round($center + ($r - 0.5) * $half * 1.2, 2);
    }
}
