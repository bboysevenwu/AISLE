<?php
/**
 * 功能2：輸入中心 X/Y、Length/Width，反查所有機型中相似的 MOR 降速區
 *
 * 需求矩形 = 以 (x, y) 為中心、Length（X 方向）× Width（Y 方向）
 *   相近：|ΔX| ≤ 中心容差、|ΔY| ≤ 中心容差、|Δ面積| ÷ 需求面積 ≤ 面積容差 %、長邊方向相同（正方形兩種都算）
 *   涵蓋：既有降速區把需求矩形整個包住（四邊允許 cover_eps 誤差）
 * 兩種都勾時符合任一種就列出，type = both | cover | near
 *
 * 排序（最像的在前）：兩者 → 涵蓋 → 相近；同類再依 位置差 / 中心容差 + |面積差%| / 面積容差 由小到大
 * 預設每台機台只留最像的一筆（$allSlots = true 時全部列出）
 */
class ScannerMorMatcher
{
    const EPS = 1e-9;

    /**
     * @param array $need array('x','y','l','w')
     * @param array $opt  array('center_tol','area_tol','cover_eps','near','cover','all_slots','max_rows')
     * @return array array('total' => 符合的區域數, 'tools' => 符合的機台數, 'shown' => 列出幾筆, 'rows' => array(...))
     */
    public static function match($rows, $need, $opt)
    {
        $needArea = $need['l'] * $need['w'];
        $nx1 = $need['x'] - $need['l'] / 2;
        $nx2 = $need['x'] + $need['l'] / 2;
        $ny1 = $need['y'] - $need['w'] / 2;
        $ny2 = $need['y'] + $need['w'] / 2;
        $ct = $opt['center_tol'];
        $at = $opt['area_tol'];
        $eps = $opt['cover_eps'];

        $hits = array();
        foreach ($rows as $r) {
            $dx = $r['x'] - $need['x'];
            $dy = $r['y'] - $need['y'];
            $area = $r['l'] * $r['w'];
            $dareaPct = ($area - $needArea) / $needArea * 100;

            $near = false;
            if ($opt['near']) {
                $near = abs($dx) <= $ct + self::EPS
                    && abs($dy) <= $ct + self::EPS
                    && abs($dareaPct) <= $at + self::EPS
                    && self::sameOrientation($need['l'], $need['w'], $r['l'], $r['w']);
            }
            $cover = false;
            if ($opt['cover']) {
                $cover = ($r['x'] - $r['l'] / 2) <= $nx1 + $eps
                    && ($r['x'] + $r['l'] / 2) >= $nx2 - $eps
                    && ($r['y'] - $r['w'] / 2) <= $ny1 + $eps
                    && ($r['y'] + $r['w'] / 2) >= $ny2 - $eps;
            }
            if (!$near && !$cover) {
                continue;
            }
            $dist = sqrt($dx * $dx + $dy * $dy);
            $score = ($ct > 0 ? $dist / $ct : $dist) + ($at > 0 ? abs($dareaPct) / $at : abs($dareaPct));
            $hits[] = array(
                'id'    => $r['id'],
                'tool'  => $r['tool'],
                'model' => $r['model'],
                'slot'  => $r['slot'],
                'x'     => $r['x'],
                'y'     => $r['y'],
                'l'     => $r['l'],
                'w'     => $r['w'],
                'area'  => $r['area'],
                'scan'  => $r['scan'],
                'step'  => $r['step'],
                'dx'    => round($dx, 4),
                'dy'    => round($dy, 4),
                'dist'  => round($dist, 4),
                'darea' => round($dareaPct, 2),
                'type'  => $near && $cover ? 'both' : ($cover ? 'cover' : 'near'),
                'rank'  => $near && $cover ? 0 : ($cover ? 1 : 2),
                'score' => $score,
            );
        }
        usort($hits, array('ScannerMorMatcher', 'byRank'));

        $total = count($hits);
        $tools = array();
        $out = array();
        foreach ($hits as $h) {
            $first = !isset($tools[$h['tool']]);
            $tools[$h['tool']] = isset($tools[$h['tool']]) ? $tools[$h['tool']] + 1 : 1;
            if (!$first && !$opt['all_slots']) {
                continue;
            }
            if (count($out) < $opt['max_rows']) {
                $out[] = $h;
            }
        }
        foreach ($out as $i => $h) {
            $out[$i]['count'] = $tools[$h['tool']];   // 這台總共有幾筆符合
            unset($out[$i]['rank'], $out[$i]['score']);
        }
        return array('total' => $total, 'tools' => count($tools), 'shown' => count($out), 'rows' => $out);
    }

    /** 長邊方向相同；任一邊是正方形就算符合 */
    public static function sameOrientation($l1, $w1, $l2, $w2)
    {
        if (abs($l1 - $w1) < self::EPS || abs($l2 - $w2) < self::EPS) {
            return true;
        }
        return ($l1 > $w1) === ($l2 > $w2);
    }

    public static function byRank($a, $b)
    {
        if ($a['rank'] !== $b['rank']) {
            return $a['rank'] - $b['rank'];
        }
        if (abs($a['score'] - $b['score']) > self::EPS) {
            return $a['score'] < $b['score'] ? -1 : 1;
        }
        if (abs(abs($a['darea']) - abs($b['darea'])) > self::EPS) {
            return abs($a['darea']) < abs($b['darea']) ? -1 : 1;
        }
        $c = strcmp($a['tool'], $b['tool']);
        return $c !== 0 ? $c : strcmp($a['id'], $b['id']);
    }
}
