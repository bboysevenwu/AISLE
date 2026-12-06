<?php
/**
 * Scanner Monitor 判定：量測狀態、OOC / OOS、過機期限，並彙總成總表
 *
 * 量測狀態（In_tool vs In_db，lot_id 一起判斷）：
 *   lot 相同                        → measured（已量測）
 *   lot 不同且 In_tool 較晚         → pending（待量測：控片過了機台、還沒量出來）
 *   lot 不同且 In_db 同時或較晚     → measured
 *   只有 In_db → measured；只有 In_tool → pending；都沒有 → nodata
 *   待量測時數值仍顯示上一筆 In_db（標「上次」），超規照樣算進總表
 *
 * OOC / OOS：v 的 key 對應 [plot.<key>]（不分大小寫），陣列第 i 個值 = 那組 params 第 i 個參數
 *   spec 取值規則同 charts（target ± 偏移、upper_ooc.<機台或機型> 覆蓋）
 *   大於 upper / 小於 lower 才算超出，剛好等於界限算正常；留空的界線不判斷
 *
 * 過機期限：In_tool 時間（沒有則 In_db）+ max_days（max_days.<機台> 優先）
 *   剩 <= due_warn_hours → due（即將到期）；<= 0 → over（逾期）；兩個時間都沒有 → over
 */
class ScannerMonitorJudge
{
    const OK = 0;
    const OOC = 1;
    const OOS = 2;

    /**
     * 某台機台、某個參數的實際界限（偏移模式已換算成 target ± 偏移）
     * @return array('upper_oos','upper_ooc','lower_ooc','lower_oos' => 數字|null, 'target' => 數字|null)
     */
    public static function limits($plot, $tool, $param, $models)
    {
        $keys = array('upper_oos', 'upper_ooc', 'lower_ooc', 'lower_oos');
        $toolL = strtolower($tool);
        $model = self::modelOf($tool, $models);
        $spec = isset($plot['spec']) ? $plot['spec'] : array();
        $byTool = isset($plot['specTool'][$toolL]) ? $plot['specTool'][$toolL] : null;
        $byModel = ($model !== '' && isset($plot['specModel'][$model])) ? $plot['specModel'][$model] : null;

        $s = array();
        foreach ($keys as $k) {
            $v = isset($spec[$k]) ? $spec[$k] : null;
            if ($byTool !== null && array_key_exists($k, $byTool)) {
                $v = $byTool[$k];
            } elseif ($byModel !== null && array_key_exists($k, $byModel)) {
                $v = $byModel[$k];
            }
            $s[$k] = $v;
        }
        $s['target'] = null;
        if (!empty($plot['offset'])) {
            $t = isset($plot['target']) ? (float) $plot['target'] : 0.0;
            if (isset($plot['targets'][$toolL][$param])) {
                $t = $plot['targets'][$toolL][$param];
            } elseif (isset($plot['targets'][$toolL]['*'])) {
                $t = $plot['targets'][$toolL]['*'];
            } elseif ($model !== '' && isset($plot['targetModel'][$model])) {
                $t = $plot['targetModel'][$model];
            }
            $s['target'] = $t;
            foreach ($keys as $k) {
                if ($s[$k] !== null) {
                    $s[$k] = self::clean(strpos($k, 'upper') === 0 ? $t + $s[$k] : $t - $s[$k]);
                }
            }
        }
        return $s;
    }

    /** 值的等級：0 正常 / 1 OOC / 2 OOS */
    public static function level($v, $lim)
    {
        if ($v === null) {
            return self::OK;
        }
        if (($lim['upper_oos'] !== null && $v > $lim['upper_oos']) || ($lim['lower_oos'] !== null && $v < $lim['lower_oos'])) {
            return self::OOS;
        }
        if (($lim['upper_ooc'] !== null && $v > $lim['upper_ooc']) || ($lim['lower_ooc'] !== null && $v < $lim['lower_ooc'])) {
            return self::OOC;
        }
        return self::OK;
    }

    /** 機台 → 機型（依 model.<機型> 順序，名稱包含比對字的第一個）；都不符合回傳 '' */
    public static function modelOf($tool, $models)
    {
        foreach ($models as $model => $needle) {
            if ($needle !== '' && stripos($tool, $needle) !== false) {
                return (string) $model;
            }
        }
        return '';
    }

    /**
     * 判定一個 monitor
     * @param array $mon  ScannerMonitorConfig 的 monitor
     * @param array $data ScannerMonitorReader::load() 的結果
     * @param array $cfg  ScannerMonitorConfig::get()
     * @param int   $now  現在（unix 秒）
     */
    public static function monitor($mon, $data, $cfg, $now)
    {
        $columns = self::columns($mon, $data['tools']);
        $rows = array();
        $sum = array('tools' => 0, 'oos' => 0, 'ooc' => 0, 'pending' => 0, 'due' => 0, 'over' => 0, 'attention' => array());

        foreach ($data['tools'] as $tool => $d) {
            $row = self::row($mon, $tool, $d, $columns, $cfg, $now);
            $rows[] = $row;
            $sum['tools']++;
            if ($row['worst'] === self::OOS) {
                $sum['oos']++;
                $sum['attention'][] = array('tool' => $tool, 'kind' => 'oos');
            } elseif ($row['worst'] === self::OOC) {
                $sum['ooc']++;
                $sum['attention'][] = array('tool' => $tool, 'kind' => 'ooc');
            }
            if ($row['state'] === 'pending') {
                $sum['pending']++;
            }
            if ($row['due']['state'] === 'due') {
                $sum['due']++;
                $sum['attention'][] = array('tool' => $tool, 'kind' => 'due', 'remain' => $row['due']['remain']);
            } elseif ($row['due']['state'] === 'over') {
                $sum['over']++;
                $sum['attention'][] = array('tool' => $tool, 'kind' => 'over', 'remain' => $row['due']['remain']);
            }
        }
        // 需注意機台：OOS → OOC → 逾期 → 即將到期
        $order = array('oos' => 0, 'ooc' => 1, 'over' => 2, 'due' => 3);
        usort($sum['attention'], function ($a, $b) use ($order) {
            $c = $order[$a['kind']] - $order[$b['kind']];
            return $c !== 0 ? $c : strcmp($a['tool'], $b['tool']);
        });

        $stale = false;
        if ($cfg['stale_hours'] !== null && $data['mtime'] !== null && !$cfg['sample']) {
            $stale = ($now - $data['mtime']) > $cfg['stale_hours'] * 3600;
        }

        $models = array();
        foreach ($rows as $r) {
            if ($r['model'] !== '' && !in_array($r['model'], $models, true)) {
                $models[] = $r['model'];
            }
        }
        sort($models);

        return array(
            'key'        => $mon['key'],
            'label'      => $mon['label'],
            'chart'      => $mon['chart'],
            'chartPage'  => $mon['chart'] !== '' ? strtolower($mon['chart']) : '',
            'specSource' => $mon['spec_source'],
            'error'      => $mon['error'],
            'maxDays'    => $mon['max_days'],
            'file'       => array(
                'status'  => $data['status'],
                'message' => $data['message'],
                'updated' => $data['updated'],
                'name'    => $mon['json_path'] !== '' ? basename($mon['json_path']) : '',
                'stale'   => $stale,
                'age'     => $data['mtime'] !== null ? $now - $data['mtime'] : null,
            ),
            'models'     => $models,
            'columns'    => $columns,
            'rows'       => $rows,
            'summary'    => $sum,
        );
    }

    // ------------------------------------------------------------------

    /**
     * 表格欄：依 spec 的 [plot] 順序，只列 JSON 裡有出現的 key；spec 沒有的 key 放最後（不判斷，欄名 key#1、key#2…）
     * 每欄 array('plot' => key, 'idx' => 第幾個值, 'param' => 欄名, 'judged' => bool)
     */
    private static function columns($mon, $tools)
    {
        $seen = array();
        $len = array();
        foreach ($tools as $d) {
            if ($d['in_db'] === null) {
                continue;
            }
            foreach ($d['in_db']['v'] as $key => $vals) {
                if (!isset($seen[$key])) {
                    $seen[$key] = count($seen);
                }
                $len[$key] = max(isset($len[$key]) ? $len[$key] : 0, count($vals));
            }
        }
        $cols = array();
        foreach ($mon['plot_order'] as $pid) {
            if (!isset($seen[$pid])) {
                continue;
            }
            foreach ($mon['plots'][$pid]['params'] as $i => $param) {
                $cols[] = array('plot' => $pid, 'idx' => $i, 'param' => $param, 'judged' => true);
            }
            unset($seen[$pid]);
        }
        asort($seen);
        foreach ($seen as $key => $unused) {
            for ($i = 0; $i < $len[$key]; $i++) {
                $cols[] = array('plot' => $key, 'idx' => $i, 'param' => $len[$key] > 1 ? $key . '#' . ($i + 1) : $key, 'judged' => false);
            }
        }
        return $cols;
    }

    private static function row($mon, $tool, $d, $columns, $cfg, $now)
    {
        $it = $d['in_tool'];
        $db = $d['in_db'];
        $warn = $d['warn'];

        // 量測狀態
        if ($it !== null && $db !== null) {
            if ($it['lot'] !== '' && $it['lot'] === $db['lot']) {
                $state = 'measured';
            } else {
                $state = $it['t'] > $db['t'] ? 'pending' : 'measured';
            }
        } elseif ($db !== null) {
            $state = 'measured';
        } elseif ($it !== null) {
            $state = 'pending';
        } else {
            $state = 'nodata';
        }
        $wait = ($state === 'pending' && $it !== null) ? max(0, $now - $it['t']) : null;
        $waitWarn = $wait !== null && $cfg['pending_warn_hours'] !== null && $wait > $cfg['pending_warn_hours'] * 3600;

        // 數值與判定
        $values = array();
        $worst = self::OK;
        if ($db !== null) {
            foreach ($db['v'] as $key => $vals) {
                if (isset($mon['plots'][$key]) && count($vals) !== count($mon['plots'][$key]['params'])) {
                    $warn[] = $key . ' 有 ' . count($vals) . ' 個值，但 spec 的 params 有 ' . count($mon['plots'][$key]['params']) . ' 個（' .
                        implode(', ', $mon['plots'][$key]['params']) . '）';
                }
            }
        }
        foreach ($columns as $c) {
            $v = ($db !== null && isset($db['v'][$c['plot']]) && array_key_exists($c['idx'], $db['v'][$c['plot']])) ? $db['v'][$c['plot']][$c['idx']] : null;
            $cell = array('v' => $v, 'level' => self::OK);
            if ($c['judged']) {
                $lim = self::limits($mon['plots'][$c['plot']], $tool, $c['param'], $mon['models']);
                $cell['lim'] = $lim;
                $cell['level'] = self::level($v, $lim);
                $worst = max($worst, $cell['level']);
            }
            $values[] = $cell;
        }

        // 過機期限
        $days = isset($mon['max_days_tool'][strtolower($tool)]) ? $mon['max_days_tool'][strtolower($tool)] : $mon['max_days'];
        $due = array('state' => 'none', 'days' => $days, 'remain' => null, 'deadline' => '');
        if ($days !== null) {
            $base = $it !== null ? $it['t'] : ($db !== null ? $db['t'] : null);
            if ($base === null) {
                $due['state'] = 'over';
            } else {
                $deadline = $base + $days * 86400;
                $due['remain'] = $deadline - $now;
                $due['deadline'] = date('Y-m-d H:i', $deadline);
                if ($due['remain'] <= 0) {
                    $due['state'] = 'over';
                } elseif ($due['remain'] <= $cfg['due_warn_hours'] * 3600) {
                    $due['state'] = 'due';
                } else {
                    $due['state'] = 'ok';
                }
            }
        }

        return array(
            'tool'     => $tool,
            'model'    => self::modelOf($tool, $mon['models']),
            'inTool'   => $it !== null ? array('d' => $it['d'], 'lot' => $it['lot']) : null,
            'inDb'     => $db !== null ? array('d' => $db['d'], 'lot' => $db['lot']) : null,
            'state'    => $state,
            'wait'     => $wait,
            'waitWarn' => $waitWarn,
            'last'     => $state === 'pending' && $db !== null,
            'values'   => $values,
            'worst'    => $worst,
            'due'      => $due,
            'warn'     => $warn,
        );
    }

    /** 去掉浮點誤差（3 + 1.2 = 4.2 而不是 4.199999） */
    private static function clean($x)
    {
        return (float) sprintf('%.10g', $x);
    }
}
