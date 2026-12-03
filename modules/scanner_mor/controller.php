<?php
/**
 * MOR 降速 Analyzer（Scanner MOR 降速區）
 *
 * 設定 config/scanner_mor.ini：機型、各機型文字檔路徑、晶圓底圖、反查預設容差
 * 頁面唯讀；能進頁面的身份（EE、ADMIN）都能匯出原始檔；壞行原文只給 ADMIN
 *
 *   index    頁面（兩個分頁：功能1 By tool / 功能2 反查相似 MOR，由 scanner_mor.js 處理）
 *   data     GET  ?model=PAN       該機型的機台與各台降速區、檔案狀態、壞行數
 *   match    GET  ?x=&y=&l=&w=&center_tol=&area_tol=&near=1&cover=1&all_slots=0   反查（不分機型）
 *   export   GET  ?model=PAP       下載 ini 指定的原始文字檔（原封不動）
 */
require_once dirname(__FILE__) . '/MorConfig.php';
require_once dirname(__FILE__) . '/MorReader.php';
require_once dirname(__FILE__) . '/MorMatcher.php';

class ScannerMorController extends Controller
{
    public function indexAction()
    {
        $error = '';
        $models = array();
        $cfg = null;
        try {
            $cfg = ScannerMorConfig::get();
            foreach ($cfg['models'] as $k => $label) {
                $models[] = array('key' => $k, 'label' => $label);
            }
        } catch (ScannerMorConfigException $e) {
            $error = $e->getMessage();
        }

        $sheet = $this->query('sheet');
        $this->render('index', array(
            'error'  => $error,
            'models' => $models,
            'config' => array(
                'urls'   => array(
                    'data'   => url($this->module, 'data'),
                    'match'  => url($this->module, 'match'),
                    'export' => url($this->module, 'export'),
                ),
                'models' => $models,
                'wafer'  => $cfg ? $cfg['wafer'] : null,
                'match'  => $cfg ? $cfg['match'] : null,
                'sheet'  => ($sheet === 'tool' || $sheet === 'match') ? $sheet : '',
                'model'  => strtoupper($this->query('model')),
                'tool'   => strtoupper($this->query('tool')),
                'isAdmin' => $this->isAdmin(),
            ),
        ));
    }

    public function dataAction()
    {
        try {
            $cfg = ScannerMorConfig::get();
            $model = strtoupper($this->query('model'));
            if (!isset($cfg['models'][$model])) {
                $this->json(array('ok' => false, 'error' => '沒有這個機型：' . $model), 404);
                return;
            }
            $tools = ScannerMorReader::forModel($model);
            $all = ScannerMorReader::all();
        } catch (ScannerMorConfigException $e) {
            $this->json(array('ok' => false, 'error' => $e->getMessage()), 500);
            return;
        }

        $out = array();
        foreach ($tools as $tool => $list) {
            foreach ($list as $r) {
                $out[$tool][] = self::publicRow($r);
            }
        }
        $this->json(array(
            'ok'     => true,
            'model'  => $model,
            'label'  => $cfg['models'][$model],
            'tools'  => array_keys($tools),
            'rows'   => (object) $out,
            'files'  => $this->fileInfo($all['files'], $cfg),
            'sample' => $cfg['sample'],
        ));
    }

    public function matchAction()
    {
        try {
            $cfg = ScannerMorConfig::get();
        } catch (ScannerMorConfigException $e) {
            $this->json(array('ok' => false, 'error' => $e->getMessage()), 500);
            return;
        }
        $errors = array();
        $need = array(
            'x' => $this->num('x', -1000, 1000, 'X', $errors),
            'y' => $this->num('y', -1000, 1000, 'Y', $errors),
            'l' => $this->num('l', 0.001, 1000, 'Length', $errors),
            'w' => $this->num('w', 0.001, 1000, 'Width', $errors),
        );
        $opt = array(
            'center_tol' => $this->num('center_tol', 0, 50, '中心容差', $errors, $cfg['match']['center_tol']),
            'area_tol'   => $this->num('area_tol', 0, 100, '面積容差', $errors, $cfg['match']['area_tol']),
            'cover_eps'  => $cfg['match']['cover_eps'],
            'near'       => $this->query('near', '1') === '1',
            'cover'      => $this->query('cover', '1') === '1',
            'all_slots'  => $this->query('all_slots') === '1',
            'max_rows'   => $cfg['match']['max_rows'],
        );
        if (!$opt['near'] && !$opt['cover']) {
            $errors[] = '請至少勾選一種比對方式（相近 / 涵蓋）';
        }
        if ($errors) {
            $this->json(array('ok' => false, 'error' => implode('；', $errors)), 400);
            return;
        }

        $all = ScannerMorReader::all();
        $res = ScannerMorMatcher::match($all['rows'], $need, $opt);
        foreach ($res['rows'] as $i => $r) {
            $res['rows'][$i]['label'] = $cfg['models'][$r['model']];
        }
        $this->json(array(
            'ok'     => true,
            'need'   => $need,
            'opt'    => array('center_tol' => $opt['center_tol'], 'area_tol' => $opt['area_tol'], 'near' => $opt['near'], 'cover' => $opt['cover'], 'all_slots' => $opt['all_slots']),
            'total'  => $res['total'],
            'tools'  => $res['tools'],
            'shown'  => $res['shown'],
            'limit'  => $cfg['match']['max_rows'],
            'rows'   => $res['rows'],
            'files'  => $this->fileInfo($all['files'], $cfg),
        ));
    }

    public function exportAction()
    {
        try {
            $cfg = ScannerMorConfig::get();
        } catch (ScannerMorConfigException $e) {
            $this->plain(500, $e->getMessage());
            return;
        }
        $model = strtoupper($this->query('model'));
        if (!isset($cfg['models'][$model])) {
            $this->plain(404, '沒有這個機型：' . $model);
            return;
        }
        $filename = '';
        $text = ScannerMorReader::rawText($model, $filename);
        if ($text === null) {
            $this->plain(404, $cfg['files'][$model] === '' ? '尚未設定 [file.' . $model . '] path' : '找不到或無法讀取文字檔：' . $cfg['files'][$model]);
            return;
        }
        $filename = preg_replace('/[^A-Za-z0-9._\-]/', '_', $filename);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($text));
        header('Cache-Control: private, no-store');
        echo $text;
    }

    // ------------------------------------------------------------------

    private function isAdmin()
    {
        return $this->user && $this->user['role'] === 'ADMIN';
    }

    /** 檔案狀態；壞行原文只給 ADMIN（其他人只有行數） */
    private function fileInfo($files, $cfg)
    {
        $admin = $this->isAdmin();
        $out = array();
        foreach ($files as $fm => $f) {
            $out[] = array(
                'model'    => $fm,
                'label'    => $cfg['models'][$fm],
                'status'   => $f['status'],
                'message'  => $f['message'],
                'updated'  => $f['updated'],
                'name'     => $f['path'] !== '' ? basename($f['path']) : '',
                'count'    => $f['count'],
                'bad'      => $f['bad'],
                'badLines' => $admin ? $f['badLines'] : null,
            );
        }
        return $out;
    }

    private static function publicRow($r)
    {
        return array(
            'id' => $r['id'], 'slot' => $r['slot'], 'sn' => $r['sn'],
            'x' => $r['x'], 'y' => $r['y'], 'l' => $r['l'], 'w' => $r['w'],
            'area' => $r['area'], 'areaCalc' => $r['areaCalc'],
            'scan' => $r['scan'], 'step' => $r['step'],
            'file' => $r['file'], 'line' => $r['line'], 'warn' => $r['warn'],
        );
    }

    /** 查詢參數 → 數字（範圍檢查）；空白時用 $default，沒有 default 就是必填 */
    private function num($key, $min, $max, $label, &$errors, $default = null)
    {
        $v = $this->query($key);
        if ($v === '') {
            if ($default === null) {
                $errors[] = $label . ' 必填';
            }
            return $default;
        }
        if (!is_numeric($v)) {
            $errors[] = $label . ' 必須是數字';
            return 0;
        }
        $v = (float) $v;
        if ($v < $min || $v > $max) {
            $errors[] = $label . ' 必須介於 ' . $min . ' ~ ' . $max;
        }
        return $v;
    }

    private function plain($status, $message)
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
}
