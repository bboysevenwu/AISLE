<?php
/**
 * MOR 降速 Analyzer
 * 可用變數：$error（設定錯誤）、$models（機型）、$config（給 JS 的設定）
 */
?>
<?php if ($error !== ''): ?>
<div class="alert alert-error">&gt; 設定錯誤：<?php echo e($error); ?></div>
<?php else: ?>

<div class="mor-root" id="mor-root">
<div class="pi-tabs mor-sheets" id="mor-sheets" role="tablist">
    <a href="#" class="pi-tab" data-sheet="tool">功能1 // BY TOOL</a>
    <a href="#" class="pi-tab" data-sheet="match">功能2 // 反查相似 MOR</a>
    <span class="mor-export ts-dd" id="mor-export">
        <button type="button" class="btn btn-sm" id="mor-export-btn" title="下載 config/scanner_mor.ini 指定的原始文字檔">[ ⇩ 匯出原始檔 ▾ ]</button>
        <span class="ts-dd-panel mor-export-panel" style="display:none">
<?php foreach ($models as $m): ?>
            <a class="ts-dd-item" href="<?php echo e(url('scanner_mor', 'export', array('model' => $m['key']))); ?>"><?php echo e($m['label']); ?></a>
<?php endforeach; ?>
        </span>
    </span>
</div>

<!-- 功能1：By tool -->
<div class="panel mor-sheet" id="mor-sheet-tool" style="display:none">
    <div class="panel-head">&gt; 功能1 // BY TOOL <span id="mor-t-title"></span></div>
    <div class="panel-body">
        <div class="mor-toolbar">
            <div class="mor-field">
                <label>機型 // MODEL</label>
                <div class="mor-seg" id="mor-model">
<?php foreach ($models as $m): ?>
                    <button type="button" class="btn btn-sm" data-model="<?php echo e($m['key']); ?>"><?php echo e($m['label']); ?></button>
<?php endforeach; ?>
                </div>
            </div>
            <div class="mor-field">
                <label>機台 // TOOL</label>
                <div class="ts-dd" id="mor-tool"></div>
            </div>
            <div class="mor-field mor-info">
                <span class="dim" id="mor-t-info"></span>
            </div>
        </div>
        <div class="mor-files" id="mor-t-files"></div>
        <div class="alert alert-error" id="mor-t-error" style="display:none"></div>
        <div class="mor-body">
            <div class="mor-left"><div class="mor-wafer" id="mor-t-wafer"></div></div>
            <div class="mor-right">
                <div class="pi-table-wrap" id="mor-t-table"><div class="dim">&gt; LOADING...</div></div>
                <div class="dim mor-hint">滑鼠移到晶圓圖上的區塊或表格列，兩邊同時高亮；點一下固定（再點一次或按 Esc 取消）。座標原點 (0,0) = 晶圓中心，X 向右、Y 向上為正，notch 在下方。</div>
            </div>
        </div>
    </div>
</div>

<!-- 功能2：反查相似 MOR（不分機型） -->
<div class="panel mor-sheet" id="mor-sheet-match" style="display:none">
    <div class="panel-head">&gt; 功能2 // 反查相似 MOR（不分機型）</div>
    <div class="panel-body">
        <form class="mor-toolbar mor-form" id="mor-form" autocomplete="off">
            <div class="mor-field"><label for="mor-x">中心 X (mm)</label><input type="text" id="mor-x" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field"><label for="mor-y">中心 Y (mm)</label><input type="text" id="mor-y" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field"><label for="mor-l">Length (X, mm)</label><input type="text" id="mor-l" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field"><label for="mor-w">Width (Y, mm)</label><input type="text" id="mor-w" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field"><label for="mor-ct">中心容差 ± mm</label><input type="text" id="mor-ct" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field"><label for="mor-at">面積容差 ± %</label><input type="text" id="mor-at" class="mor-num" inputmode="decimal"></div>
            <div class="mor-field mor-checks">
                <label class="ts-check" title="中心在容差內、面積在容差內、長邊方向相同"><input type="checkbox" id="mor-near" checked> 相近</label>
                <label class="ts-check" title="既有降速區把輸入的範圍整個包住"><input type="checkbox" id="mor-cover" checked> 涵蓋</label>
                <label class="ts-check" title="不勾 = 每台機台只列最像的一筆"><input type="checkbox" id="mor-all"> 每台列全部 slot</label>
            </div>
            <div class="mor-field mor-field-btns">
                <button type="submit" class="btn btn-sm" id="mor-go">[ 查詢 ]</button>
            </div>
        </form>
        <div class="mor-files" id="mor-m-files"></div>
        <div class="alert alert-error" id="mor-m-error" style="display:none"></div>
        <div class="mor-body">
            <div class="mor-left">
                <div class="mor-wafer-bar"><label class="ts-check"><input type="checkbox" id="mor-zoom" checked> 放大到查詢結果（不勾 = 顯示整片晶圓）</label></div>
                <div class="mor-wafer" id="mor-m-wafer"></div>
            </div>
            <div class="mor-right">
                <div class="dim mor-summary" id="mor-m-summary">&gt; 輸入中心 X / Y、Length / Width 後按「查詢」</div>
                <div class="pi-table-wrap" id="mor-m-table"></div>
                <div class="dim mor-hint">橘色虛線框 = 輸入的範圍。相近 = 中心 X、Y 各在容差內、面積在容差內、長邊方向相同；涵蓋 = 既有降速區把輸入範圍整個包住。排序：兩者 → 涵蓋 → 相近，同類依位置差 + 面積差。點機台名稱可切到功能1 看該台。</div>
            </div>
        </div>
    </div>
</div>
</div><!-- /mor-root -->
<noscript><p class="text-red">&gt; 此頁面需要啟用 JavaScript</p></noscript>

<script>
window.SCANNER_MOR = <?php echo js($config); ?>;
</script>
<script src="<?php echo e(asset('js/scanner_mor.js')); ?>"></script>
<?php endif; ?>
