/* =====================================================================
   AISLE :: Scanner Monitor Control Board（modules/scanner_monitor）
   - 總表：列表（每個 monitor 一列）/ 機台 × Monitor 矩陣
   - 每個 monitor 一個頁籤：機台、量測狀態、In_tool / In_db、過機期限、各參數值與判定
   - 重新整理按鈕 + 自動更新（config/scanner_monitor.ini [page] refresh_sec；分頁在背景時暫停）
   - 全螢幕（Esc 離開，快捷鍵 F）
   jQuery 1.12，不使用 ES6 語法
   ===================================================================== */
(function ($) {
    'use strict';

    var CFG = window.SCANNER_MONITOR || {};
    var state = {
        data: null,
        sheet: CFG.sheet || '',
        view: 'list',
        loading: false,
        nextAt: 0,
        flash: ''
    };
    try {
        var v = window.localStorage && localStorage.getItem('smon.view');
        if (v === 'list' || v === 'matrix') {
            state.view = v;
        }
    } catch (e) { /* 不支援 localStorage 就用預設 */ }

    // ------------------------------------------------------------------
    // 小工具

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** 時間長度：滿一天 → 天數到小數點第一位（無條件捨去）；不到一天 → 整數小時；不到一小時 → <1h */
    function fmtDur(sec) {
        sec = Math.abs(sec);
        if (sec >= 86400) {
            return (Math.floor(sec / 8640) / 10).toFixed(1) + 'd';
        }
        if (sec >= 3600) {
            return Math.floor(sec / 3600) + 'h';
        }
        return '<1h';
    }

    /** "2026-12-05 01:00:00" → "12-05 01:00" */
    function shortTime(s) {
        return s && s.length >= 16 ? s.substr(5, 11) : (s || '');
    }

    function fmtNum(v) {
        if (v === null || v === undefined) {
            return '-';
        }
        return String(parseFloat(Number(v).toPrecision(10)));
    }

    function monitorByKey(key) {
        var list = state.data ? state.data.monitors : [];
        for (var i = 0; i < list.length; i++) {
            if (list[i].key === key) {
                return list[i];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // 讀資料

    function load() {
        if (state.loading) {
            return;
        }
        state.loading = true;
        $('#smon-refresh').prop('disabled', true).text('[ ⟳ 讀取中… ]');
        $.ajax({ url: CFG.urls.data, dataType: 'json', cache: false })
            .done(function (res) {
                if (!res || !res.ok) {
                    showError(res && res.error ? res.error : '讀取失敗');
                    return;
                }
                $('#smon-error').hide();
                state.data = res;
                if (!monitorByKey(state.sheet)) {
                    state.sheet = res.monitors.length ? res.monitors[0].key : '';
                }
                render();
            })
            .fail(function (xhr) {
                var msg = '讀取失敗（HTTP ' + xhr.status + '）';
                if (xhr.responseJSON && xhr.responseJSON.error) {
                    msg = xhr.responseJSON.error;
                }
                showError(msg);
            })
            .always(function () {
                state.loading = false;
                $('#smon-refresh').prop('disabled', false).text('[ ⟳ 重新整理 ]');
                schedule();
            });
    }

    function showError(msg) {
        $('#smon-error').text('> ' + msg).show();
    }

    // ------------------------------------------------------------------
    // 自動更新：分頁在背景時不更新，切回來時若已超過間隔就立即更新

    function schedule() {
        state.nextAt = CFG.refresh > 0 ? new Date().getTime() + CFG.refresh * 1000 : 0;
        tick();
    }

    function tick() {
        var txt = '';
        if (state.data) {
            txt = '資料讀取 ' + state.data.now.substr(5, 14);
        }
        if (state.nextAt) {
            var left = Math.max(0, Math.round((state.nextAt - new Date().getTime()) / 1000));
            var mm = Math.floor(left / 60), ss = left % 60;
            txt += (txt ? ' ・ ' : '') + (document.hidden ? '自動更新暫停（背景）' :
                '下次更新 ' + (mm < 10 ? '0' : '') + mm + ':' + (ss < 10 ? '0' : '') + ss);
            if (left === 0 && !document.hidden && !state.loading) {
                load();
            }
        } else if (state.data) {
            txt += ' ・ 自動更新關閉';
        }
        $('#smon-clock').text(txt);
    }

    setInterval(tick, 1000);
    $(document).on('visibilitychange', function () {
        if (!document.hidden) {
            tick();
        }
    });

    // ------------------------------------------------------------------
    // 畫面

    function render() {
        var d = state.data;
        var msgs = [];
        if (d.sample) {
            msgs.push('目前使用範例資料（config/scanner_monitor.ini [page] sample = On）。準備好 JSON 檔後填 json_path 並把 sample 改成 Off。');
        }
        if (!d.monitors.length) {
            msgs.push('config/scanner_monitor.ini 沒有任何你能看的 monitor（[monitor.<代號>]）。');
        }
        $('#smon-msg').text(msgs.join(' ')).toggle(msgs.length > 0);
        $('#smon-view .btn').each(function () {
            $(this).toggleClass('is-on', $(this).data('view') === state.view);
        });
        renderSummary();
        renderTabs();
        renderSheet();
        if (isFull()) {
            setTimeout(fitWrap, 0);
        }
    }

    // ---------- 總表 ----------

    function renderSummary() {
        if (state.view === 'matrix') {
            renderMatrix();
        } else {
            renderList();
        }
    }

    function fileCell(m) {
        var f = m.file;
        if (m.error) {
            return '<span class="smon-bad" title="' + esc(m.error) + '">spec 設定錯誤</span>';
        }
        if (f.status !== 'ok') {
            return '<span class="smon-bad" title="' + esc(f.message) + '">' + (f.status === 'off' ? '未設定 JSON' : '讀檔失敗') + '</span>';
        }
        var h = esc(shortTime(f.updated));
        if (f.stale) {
            h += ' <span class="smon-stale" title="檔案已 ' + esc(fmtDur(f.age)) + ' 沒有更新">⚠ 資料過舊</span>';
        }
        return h;
    }

    function chip(a) {
        var tool = '<a href="#" class="smon-go" data-tool="' + esc(a.tool) + '">';
        if (a.kind === 'oos') {
            return tool + '<span class="smon-chip smon-c-oos">' + esc(a.tool) + ' OOS</span></a>';
        }
        if (a.kind === 'ooc') {
            return tool + '<span class="smon-chip smon-c-ooc">' + esc(a.tool) + ' OOC</span></a>';
        }
        if (a.kind === 'due') {
            return tool + '<span class="smon-chip smon-c-due">' + esc(a.tool) + ' 剩 ' + fmtDur(a.remain) + '</span></a>';
        }
        // 逾期：只顯示文字，不加顏色標籤
        return tool + '<span class="smon-chip smon-c-over">' + esc(a.tool) + ' 逾期 ' +
            (a.remain === null || a.remain === undefined ? '（無紀錄）' : fmtDur(a.remain)) + '</span></a>';
    }

    function num(n) {
        return n ? n : '<span class="dim">-</span>';
    }

    function renderList() {
        var d = state.data;
        if (!d.monitors.length) {
            $('#smon-sum').html('<div class="dim">&gt; 沒有 monitor</div>');
            return;
        }
        var h = '<table class="smon-table smon-sum-table"><thead><tr>' +
            '<th>Monitor</th><th>機台</th><th>OOS</th><th>OOC</th><th>待量測</th><th>即將到期</th><th>已逾期</th><th>資料時間</th><th class="smon-left">需注意機台</th>' +
            '</tr></thead><tbody>';
        $.each(d.monitors, function (i, m) {
            var s = m.summary;
            var cls = s.oos ? 'smon-r-oos' : (s.ooc ? 'smon-r-ooc' : '');
            var chips = $.map(s.attention, chip).join('');
            if (!chips) {
                chips = (m.file.status === 'ok' && !m.error && s.tools) ? '<span class="smon-ok">✔ 全部正常</span>' : '<span class="dim">-</span>';
            }
            h += '<tr class="smon-sum-row ' + cls + '" data-key="' + esc(m.key) + '">' +
                '<td class="smon-left"><a href="#" class="smon-go">' + esc(m.label) + '</a>' +
                (m.maxDays ? ' <span class="dim smon-small">(' + m.maxDays + ' 天)</span>' : '') + '</td>' +
                '<td>' + num(s.tools) + '</td><td>' + num(s.oos) + '</td><td>' + num(s.ooc) + '</td>' +
                '<td>' + num(s.pending) + '</td><td>' + num(s.due) + '</td><td>' + num(s.over) + '</td>' +
                '<td>' + fileCell(m) + '</td><td class="smon-left smon-chips">' + chips + '</td></tr>';
        });
        $('#smon-sum').html(h + '</tbody></table>');
    }

    /** 矩陣：列 = 機台、欄 = monitor，格子列出該台在該 monitor 的狀態 */
    function renderMatrix() {
        var d = state.data;
        var tools = [], seen = {};
        $.each(d.monitors, function (i, m) {
            $.each(m.rows, function (j, r) {
                if (!seen[r.tool]) {
                    seen[r.tool] = true;
                    tools.push(r.tool);
                }
            });
        });
        tools.sort();
        if (!tools.length) {
            $('#smon-sum').html('<div class="dim">&gt; 沒有機台資料</div>');
            return;
        }
        var maps = $.map(d.monitors, function (m) {
            var o = {};
            $.each(m.rows, function (j, r) { o[r.tool] = r; });
            return [o];
        });
        var h = '<table class="smon-table smon-matrix"><thead><tr><th>機台</th>';
        $.each(d.monitors, function (i, m) {
            h += '<th><a href="#" class="smon-mx-head" data-key="' + esc(m.key) + '">' + esc(m.label) + '</a></th>';
        });
        h += '</tr></thead><tbody>';
        $.each(tools, function (i, tool) {
            h += '<tr><td class="smon-left"><b>' + esc(tool) + '</b></td>';
            $.each(d.monitors, function (j, m) {
                var r = maps[j][tool];
                if (!r) {
                    h += '<td class="dim">-</td>';
                    return;
                }
                var tags = [], cls = '';
                if (r.worst === 2) {
                    tags.push('<span class="smon-chip smon-c-oos">OOS</span>');
                    cls = 'smon-mx-oos';
                } else if (r.worst === 1) {
                    tags.push('<span class="smon-chip smon-c-ooc">OOC</span>');
                    cls = 'smon-mx-ooc';
                }
                if (r.due.state === 'over') {
                    tags.push('<span class="smon-chip smon-c-over">逾期</span>');
                } else if (r.due.state === 'due') {
                    tags.push('<span class="smon-chip smon-c-due">剩 ' + fmtDur(r.due.remain) + '</span>');
                }
                if (r.state === 'pending') {
                    tags.push('<span class="smon-chip smon-c-pend' + (r.waitWarn ? ' smon-c-pwarn' : '') + '">待量測</span>');
                }
                if (!tags.length) {
                    tags.push('<span class="smon-ok">OK</span>');
                }
                h += '<td class="smon-mx-cell ' + cls + '"><a href="#" class="smon-mx-go" data-key="' + esc(m.key) + '" data-tool="' + esc(tool) + '">' +
                    tags.join(' ') + '</a></td>';
            });
            h += '</tr>';
        });
        $('#smon-sum').html(h + '</tbody></table>');
    }

    // ---------- 頁籤 ----------

    function renderTabs() {
        var h = '';
        $.each(state.data.monitors, function (i, m) {
            var s = m.summary, dot = '';
            if (s.oos) {
                dot = '<span class="smon-dot smon-dot-oos" title="有 OOS"></span>';
            } else if (s.ooc) {
                dot = '<span class="smon-dot smon-dot-ooc" title="有 OOC"></span>';
            } else if (s.due) {
                dot = '<span class="smon-dot smon-dot-due" title="有機台即將到期"></span>';
            }
            var warn = (m.error || m.file.status !== 'ok') ? ' ⚠' : '';
            h += '<a href="#" class="pi-tab' + (m.key === state.sheet ? ' active' : '') + '" data-key="' + esc(m.key) + '">' +
                esc(m.label) + warn + dot + '</a>';
        });
        $('#smon-tabs').html(h);
    }

    // ---------- Sheet ----------

    function specTitle(cell, col) {
        var l = cell.lim;
        if (!l) {
            return '';
        }
        var parts = [col.param];
        if (l.target !== null && l.target !== undefined) {
            parts.push('target ' + fmtNum(l.target));
        }
        $.each([['upper_oos', 'OOS 上限'], ['upper_ooc', 'OOC 上限'], ['lower_ooc', 'OOC 下限'], ['lower_oos', 'OOS 下限']], function (i, k) {
            if (l[k[0]] !== null && l[k[0]] !== undefined) {
                parts.push(k[1] + ' ' + fmtNum(l[k[0]]));
            }
        });
        if (parts.length === 1) {
            parts.push('沒有 spec，不判斷');
        }
        return parts.join('\n');
    }

    function stateCell(r) {
        if (r.state === 'measured') {
            return '<span class="smon-chip smon-c-done">已量測</span>';
        }
        if (r.state === 'pending') {
            return '<span class="smon-chip smon-c-pend' + (r.waitWarn ? ' smon-c-pwarn' : '') + '" title="控片已過機台，還沒量測出來">待量測' +
                (r.wait !== null ? ' ' + fmtDur(r.wait) : '') + '</span>';
        }
        return '<span class="dim">無資料</span>';
    }

    function dueCell(r) {
        var d = r.due;
        if (d.state === 'none') {
            return '<span class="dim">-</span>';
        }
        var title = ' title="期限 ' + d.days + ' 天' + (d.deadline ? '，到 ' + esc(d.deadline) : '') + '"';
        if (d.state === 'over') {
            return '<span class="smon-over"' + title + '>逾期 ' + (d.remain === null ? '（無紀錄）' : fmtDur(d.remain)) + '</span>';
        }
        if (d.state === 'due') {
            return '<span class="smon-chip smon-c-due"' + title + '>剩 ' + fmtDur(d.remain) + '</span>';
        }
        return '<span class="dim"' + title + '>剩 ' + fmtDur(d.remain) + '</span>';
    }

    function timeCell(x) {
        if (!x) {
            return '<span class="dim">-</span>';
        }
        return esc(shortTime(x.d)) + (x.lot ? ' <span class="dim smon-lot">' + esc(x.lot) + '</span>' : '');
    }

    function renderSheet() {
        var m = monitorByKey(state.sheet);
        var $sheet = $('#smon-sheet');
        $('#smon-sheet-error').hide();
        if (!m) {
            $('#smon-toolbar').hide();
            $sheet.html('');
            return;
        }
        $('#smon-toolbar').show();

        // 機型下拉
        var $sel = $('#smon-model'), cur = $sel.val() || '';
        var opts = '<option value="">全部</option>';
        $.each(m.models, function (i, md) {
            opts += '<option value="' + esc(md) + '"' + (md === cur ? ' selected' : '') + '>' + esc(md) + '</option>';
        });
        $sel.html(opts);
        if ($.inArray(cur, m.models) < 0) {
            $sel.val('');
        }

        var info = [];
        if (m.maxDays) {
            info.push('過機期限 ' + m.maxDays + ' 天');
        }
        info.push('spec：' + (m.specSource || '未設定（只顯示數值）'));
        if (m.file.name) {
            info.push(m.file.name + (m.file.updated ? '（' + shortTime(m.file.updated) + '）' : ''));
        }
        $('#smon-info').text(info.join(' ・ '));

        var errs = [];
        if (m.error) {
            errs.push('spec 設定錯誤：' + m.error);
        }
        if (m.file.status !== 'ok') {
            errs.push(m.file.message);
        }
        if (errs.length) {
            $('#smon-sheet-error').text('> ' + errs.join('；')).show();
        }
        if (!m.rows.length) {
            $sheet.html(m.file.status === 'ok' ? '<div class="dim smon-empty">&gt; JSON 裡沒有任何機台</div>' : '');
            return;
        }

        var fModel = $sel.val(), fBad = $('#smon-f-bad').prop('checked'),
            fPend = $('#smon-f-pend').prop('checked'), fDue = $('#smon-f-due').prop('checked');
        var hasDue = !!m.maxDays;
        $.each(m.rows, function (i, r) { if (r.due.state !== 'none') { hasDue = true; } });

        var h = '<table class="smon-table smon-sheet-table"><thead><tr><th>機台</th><th>狀態</th><th>In_tool 時間 / lot</th><th>In_db 時間 / lot</th>';
        if (hasDue) {
            h += '<th>過機期限</th>';
        }
        $.each(m.columns, function (i, c) {
            h += '<th class="smon-vcol' + (c.judged ? '' : ' smon-nojudge') + '" title="' + esc(c.plot) + (c.judged ? '' : '（spec 沒有這組，不判斷）') + '">' + esc(c.param) + '</th>';
        });
        h += '<th>判定</th></tr></thead><tbody>';

        var shown = 0;
        $.each(m.rows, function (i, r) {
            if (fModel && r.model !== fModel) { return; }
            if (fBad && !r.worst) { return; }
            if (fPend && r.state !== 'pending') { return; }
            if (fDue && r.due.state !== 'due' && r.due.state !== 'over') { return; }
            shown++;
            h += '<tr data-tool="' + esc(r.tool) + '"' + (r.last ? ' class="smon-last"' : '') + '><td class="smon-left"><b>' + esc(r.tool) + '</b>' +
                (r.warn.length ? ' <span class="smon-warn" title="' + esc(r.warn.join('\n')) + '">⚠</span>' : '') + '</td>' +
                '<td>' + stateCell(r) + '</td><td>' + timeCell(r.inTool) + '</td><td>' + timeCell(r.inDb) + '</td>';
            if (hasDue) {
                h += '<td>' + dueCell(r) + '</td>';
            }
            $.each(m.columns, function (j, c) {
                var cell = r.values[j];
                var cls = cell.level === 2 ? ' smon-oos' : (cell.level === 1 ? ' smon-ooc' : '');
                var txt = esc(fmtNum(cell.v));
                if (cell.v !== null && m.chartPage) {
                    txt = '<a href="' + esc(CFG.urls.base + '?m=' + encodeURIComponent(m.chartPage) + '&tool=' + encodeURIComponent(r.tool)) +
                        '" target="_blank" rel="noopener">' + txt + '</a>';
                }
                h += '<td class="smon-v' + cls + (cell.v === null ? ' dim' : '') + (c.judged ? '' : ' smon-nojudge') + '" title="' + esc(specTitle(cell, c)) + '">' + txt + '</td>';
            });
            var j = '<span class="smon-ok">OK</span>';
            if (r.worst === 2) {
                j = '<span class="smon-chip smon-c-oos">OOS</span>';
            } else if (r.worst === 1) {
                j = '<span class="smon-chip smon-c-ooc">OOC</span>';
            } else if (!r.inDb) {
                j = '<span class="dim">-</span>';
            }
            h += '<td>' + j + (r.last ? ' <span class="dim smon-small">(上次)</span>' : '') + '</td></tr>';
        });
        if (!shown) {
            h += '<tr><td class="smon-left dim" colspan="' + (5 + (hasDue ? 1 : 0) + m.columns.length) + '">&gt; 沒有符合篩選的機台</td></tr>';
        }
        $sheet.html(h + '</tbody></table>');

        if (state.flash) {
            var $row = $sheet.find('tr[data-tool="' + state.flash + '"]');
            state.flash = '';
            if ($row.length) {
                var $wrap = $sheet;
                $wrap.scrollTop($wrap.scrollTop() + $row.position().top - 40);
                if (!isFull()) {
                    $('html, body').animate({ scrollTop: $row.offset().top - 120 }, 200);
                }
                $row.addClass('smon-flash');
                setTimeout(function () { $row.removeClass('smon-flash'); }, 1600);
            }
        }
    }

    function goSheet(key, tool) {
        if (!monitorByKey(key)) {
            return;
        }
        state.sheet = key;
        state.flash = tool || '';
        if (tool) {
            // 要看的機台可能被篩選掉：清掉篩選
            $('#smon-model').val('');
            $('#smon-f-bad, #smon-f-pend, #smon-f-due').prop('checked', false);
        }
        renderTabs();
        renderSheet();
        if (!tool && !isFull()) {
            $('html, body').animate({ scrollTop: $('#smon-tabs').offset().top - 20 }, 200);
        }
    }

    // ------------------------------------------------------------------
    // 事件

    $('#smon-refresh').on('click', function () { load(); });
    $('#smon-view').on('click', '.btn', function () {
        state.view = $(this).data('view');
        try { localStorage.setItem('smon.view', state.view); } catch (e) { /* ignore */ }
        if (state.data) {
            render();
        }
    });
    $('#smon-tabs').on('click', '.pi-tab', function (e) {
        e.preventDefault();
        goSheet($(this).data('key'));
    });
    $('#smon-sum').on('click', '.smon-go', function (e) {
        e.preventDefault();
        goSheet($(this).closest('tr').data('key'), $(this).data('tool') || '');
    });
    $('#smon-sum').on('click', '.smon-mx-go, .smon-mx-head', function (e) {
        e.preventDefault();
        goSheet($(this).data('key'), $(this).data('tool') || '');
    });
    $('#smon-model, #smon-f-bad, #smon-f-pend, #smon-f-due').on('change', function () {
        renderSheet();
    });

    // ------------------------------------------------------------------
    // 全螢幕（做法同選機表）：優先瀏覽器全螢幕 API，不允許時改成頁面內最大化

    var FS_TEXT = { off: '[ ⛶ 全螢幕 ]', on: '[ 🗗 恢復 ]' };
    function rootEl() { return document.getElementById('smon-root'); }
    function fsElement() {
        return document.fullscreenElement || document.webkitFullscreenElement || document.msFullscreenElement || null;
    }
    function isFull() { return $('#smon-root').hasClass('smon-full'); }
    function fitWrap() {
        var $wrap = $('#smon-sheet');
        if (isFull() && $wrap.length) {
            var top = $wrap.offset().top - $(window).scrollTop();
            $wrap.css('max-height', Math.max(200, $(window).height() - top - 40) + 'px');
        } else {
            $wrap.css('max-height', '');
        }
    }
    function setFull(on, nativeFs) {
        $('#smon-root').toggleClass('smon-full', on).toggleClass('smon-full-native', on && !!nativeFs);
        $('body').toggleClass('ts-body-full', on);
        $('#smon-fs').text(on ? FS_TEXT.on : FS_TEXT.off).attr('title', on ? '恢復正常大小（Esc）' : '全螢幕（快捷鍵 F）');
        setTimeout(fitWrap, 0);
    }
    function enterFull() {
        var el = rootEl();
        var req = el.requestFullscreen || el.webkitRequestFullscreen || el.msRequestFullscreen;
        if (!req) {
            setFull(true, false);
            return;
        }
        try {
            var p = req.call(el);
            if (p && p.then) {
                p.then(null, function () { setFull(true, false); });
            }
        } catch (err) {
            setFull(true, false);
        }
    }
    function exitFull() {
        if (fsElement()) {
            var ex = document.exitFullscreen || document.webkitExitFullscreen || document.msExitFullscreen;
            if (ex) {
                ex.call(document);
                return;
            }
        }
        setFull(false);
    }
    $('#smon-fs').on('click', function () {
        if (isFull()) {
            exitFull();
        } else {
            enterFull();
        }
    });
    $(document).on('fullscreenchange webkitfullscreenchange MSFullscreenChange', function () {
        var el = fsElement();
        if (el && el === rootEl()) {
            setFull(true, true);
        } else if (!el && $('#smon-root').hasClass('smon-full-native')) {
            setFull(false);
        }
    });
    $(document).on('keydown', function (e) {
        if (e.ctrlKey || e.altKey || e.metaKey) {
            return;
        }
        var tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'select' || tag === 'textarea') {
            return;
        }
        if (e.which === 27 && isFull()) {
            exitFull();
        } else if (e.which === 70) {   // F
            if (isFull()) {
                exitFull();
            } else {
                enterFull();
            }
        }
    });
    $(window).on('resize', function () {
        if (isFull()) {
            fitWrap();
        }
    });

    load();
})(jQuery);
