<?php
/**
 * Scanner Monitor Control Board
 * 可用變數：$error（設定錯誤）、$config（給 JS 的設定）
 */
?>
<?php if ($error !== ''): ?>
<div class="alert alert-error">&gt; 設定錯誤：<?php echo e($error); ?></div>
<?php else: ?>

<!-- smon-root：全螢幕時放大這一整塊 -->
<div class="smon-root" id="smon-root">
<div class="panel smon-panel">
    <div class="panel-head">&gt; SCANNER MONITOR // CONTROL BOARD
        <span class="ts-head-right">
            <span class="dim" id="smon-clock"></span>
            <button type="button" class="btn btn-sm" id="smon-refresh" title="重新讀取所有 monitor 的 JSON 檔">[ ⟳ 重新整理 ]</button>
            <button type="button" class="btn btn-sm" id="smon-fs" title="全螢幕（快捷鍵 F）">[ ⛶ 全螢幕 ]</button>
        </span>
    </div>
    <div class="panel-body">
        <div class="alert pi-warn" id="smon-msg" style="display:none"></div>
        <div class="alert alert-error" id="smon-error" style="display:none"></div>

        <!-- 總表 -->
        <div class="smon-sum-head">
            <span class="smon-h">&gt; 總表 // SUMMARY</span>
            <span class="mor-seg smon-seg" id="smon-view">
                <button type="button" class="btn btn-sm" data-view="list">列表</button>
                <button type="button" class="btn btn-sm" data-view="matrix">機台 × Monitor</button>
            </span>
        </div>
        <div class="smon-sum" id="smon-sum"><div class="dim">&gt; LOADING...</div></div>

        <!-- 各 monitor 頁籤 -->
        <div class="pi-tabs smon-tabs" id="smon-tabs" role="tablist"></div>
        <div class="smon-toolbar" id="smon-toolbar" style="display:none">
            <span class="smon-field">機型
                <select id="smon-model"><option value="">全部</option></select>
            </span>
            <label class="ts-check"><input type="checkbox" id="smon-f-bad"> 只看超規</label>
            <label class="ts-check"><input type="checkbox" id="smon-f-pend"> 只看待量測</label>
            <label class="ts-check"><input type="checkbox" id="smon-f-due"> 只看即將到期 / 逾期</label>
            <span class="dim smon-info" id="smon-info"></span>
        </div>
        <div class="alert alert-error" id="smon-sheet-error" style="display:none"></div>
        <div class="smon-wrap" id="smon-sheet"></div>
        <div class="dim smon-hint">待量測 = 控片過了機台（In_tool）但還沒量出來；數值欄顯示上一筆 In_db 的結果（標「上次」）。
            數值格：橘底 = OOC、紅底 = OOS，滑鼠移上去看該台 spec；有對應 chart 時點數值開新分頁看趨勢。
            過機期限從 In_tool 時間起算。</div>
        <noscript><p class="text-red">&gt; 此頁面需要啟用 JavaScript</p></noscript>
    </div>
</div>
</div><!-- /smon-root -->

<script>
window.SCANNER_MONITOR = <?php echo js($config); ?>;
</script>
<script src="<?php echo e(asset('js/scanner_monitor.js')); ?>"></script>
<?php endif; ?>
