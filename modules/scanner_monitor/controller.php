<?php
/**
 * Scanner Monitor Control Board
 *
 * 設定 config/scanner_monitor.ini：自動更新間隔、警示時數、各 monitor 的 JSON 路徑 / 對應 chart / 過機期限
 * 頁面唯讀，沒有資料庫
 *
 *   index   頁面（總表 + 每個 monitor 一個頁籤，由 scanner_monitor.js 處理）
 *   data    GET  重新讀取所有 monitor 的 JSON，回傳判定結果（重新整理 / 自動更新都呼叫這個）
 */
require_once dirname(__FILE__) . '/MonitorConfig.php';
require_once dirname(__FILE__) . '/MonitorReader.php';
require_once dirname(__FILE__) . '/MonitorJudge.php';

class ScannerMonitorController extends Controller
{
    public function indexAction()
    {
        $error = '';
        $cfg = null;
        try {
            $cfg = ScannerMonitorConfig::get();
        } catch (ScannerMonitorConfigException $e) {
            $error = $e->getMessage();
        }
        $this->render('index', array(
            'error'  => $error,
            'config' => array(
                'urls'    => array(
                    'data' => url($this->module, 'data'),
                    'base' => base_url() . '/index.php',
                ),
                'refresh' => $cfg ? $cfg['refresh_sec'] : 0,
                'sheet'   => strtolower($this->query('sheet')),
            ),
        ));
    }

    public function dataAction()
    {
        try {
            $cfg = ScannerMonitorConfig::get();
        } catch (ScannerMonitorConfigException $e) {
            $this->json(array('ok' => false, 'error' => $e->getMessage()), 500);
            return;
        }
        $now = time();
        $role = $this->user ? $this->user['role'] : '';
        $out = array();
        foreach ($cfg['monitors'] as $mon) {
            if (!ScannerMonitorConfig::canView($mon, $role)) {
                continue;
            }
            $data = ScannerMonitorReader::load($mon, $cfg['sample'], $now);
            $out[] = ScannerMonitorJudge::monitor($mon, $data, $cfg, $now);
        }
        $this->json(array(
            'ok'       => true,
            'now'      => date('Y-m-d H:i:s', $now),
            'sample'   => $cfg['sample'],
            'refresh'  => $cfg['refresh_sec'],
            'pendingWarnHours' => $cfg['pending_warn_hours'],
            'dueWarnHours'     => $cfg['due_warn_hours'],
            'staleHours'       => $cfg['stale_hours'],
            'monitors' => $out,
        ));
    }
}
