/*
 * AISLE MOR 降速 Analyzer（jQuery 1.12，ES5 寫法）
 *   - 兩個分頁：功能1 By tool / 功能2 反查相似 MOR，使用者自己切換（記住上次的分頁；網址 &sheet=tool|match 優先）
 *   - 晶圓圖用內嵌 SVG：單位 mm，原點 (0,0) = 晶圓中心，X 向右、Y 向上為正，notch 在下方；
 *     Length = X 方向、Width = Y 方向；降速區可超出晶圓，畫布自動放大
 *   - 晶圓圖區塊與表格列雙向高亮；點一下固定（同時只固定一個），再點一次或 Esc 取消
 *   - 反查在伺服器端比對（不分機型）；每台預設只列最像的一筆
 * 設定由 view 放在 window.SCANNER_MOR
 */
(function ($) {
    if (!$ || !window.SCANNER_MOR) {
        return;
    }
    var CFG = window.SCANNER_MOR;
    var K = {
        sheet: 'aisle.scanner_mor.sheet',
        model: 'aisle.scanner_mor.model',
        tool: 'aisle.scanner_mor.tool.',
        form: 'aisle.scanner_mor.form',
        zoom: 'aisle.scanner_mor.zoom'
    };
    var SVGNS = 'http://www.w3.org/2000/svg';
    var PALETTE_DARK = ['#00ff41', '#00d0ff', '#ff7ac0', '#c080ff', '#ffd400', '#ff8c3b', '#7dffb0', '#5a9bff', '#ff5c5c', '#b6ff3b'];
    var PALETTE_LIGHT = ['#00801a', '#0077b3', '#c2185b', '#7b1fa2', '#9a7400', '#d35400', '#2e7d32', '#1a4fd6', '#c62828', '#5d7a00'];
    var TYPE_TEXT = { both: '兩者', cover: '涵蓋', near: '相近' };

    var state = {
        sheet: '',
        model: '',
        tool: '',
        cache: {},          // 機型 => data 回應
        request: null,
        sort: { key: 'slot', dir: 1 },
        match: null,        // 最後一次反查結果
        matchReq: null
    };
    var views = {};         // tool / match 兩個晶圓圖 + 表格的連動

    // ==================================================================
    // 小工具
    // ==================================================================
    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function store(key, value) {
        try {
            if (value === undefined) {
                return window.localStorage.getItem(key);
            }
            window.localStorage.setItem(key, value);
        } catch (e) { /* 私密模式等：不記憶 */ }
        return null;
    }
    function isLight() { return $('body').hasClass('theme-light'); }
    function fmt(v, d) {
        if (v === null || v === undefined || isNaN(v)) {
            return '-';
        }
        return Number(v).toFixed(d);
    }
    function signed(v, d) {
        var s = fmt(v, d);
        return v > 0 ? '+' + s : s;
    }
    function hasModel(m) {
        for (var i = 0; i < CFG.models.length; i++) {
            if (CFG.models[i].key === m) { return true; }
        }
        return false;
    }
    /** 網址參數：保留 base path，只改 sheet / model / tool（方便分享連結） */
    function syncUrl() {
        if (!window.history || !window.history.replaceState) {
            return;
        }
        var url = window.location.href.split('#')[0];
        var parts = url.split('?');
        var params = $.grep((parts[1] || '').split('&'), function (p) {
            return p !== '' && !/^(sheet|model|tool)=/.test(p);
        });
        params.push('sheet=' + state.sheet);
        if (state.sheet === 'tool' && state.model) {
            params.push('model=' + encodeURIComponent(state.model));
            if (state.tool) { params.push('tool=' + encodeURIComponent(state.tool)); }
        }
        try {
            window.history.replaceState(null, '', parts[0] + '?' + params.join('&'));
        } catch (e) { /* 忽略 */ }
    }
    function ajaxError(xhr, status) {
        if (status === 'abort') { return ''; }
        var msg = '讀取失敗';
        try {
            var r = $.parseJSON(xhr.responseText);
            if (r && r.error) { msg = r.error; }
        } catch (e) {
            if (xhr.status === 403) { msg = '沒有權限'; }
            else if (xhr.status === 401 || xhr.status === 302) { msg = '登入已逾時，請重新整理頁面'; }
        }
        return msg;
    }

    // ==================================================================
    // 晶圓圖（SVG）
    // ==================================================================
    function svgEl(name, attrs) {
        var el = document.createElementNS(SVGNS, name);
        $.each(attrs || {}, function (k, v) { el.setAttribute(k, v); });
        return el;
    }

    /**
     * 畫晶圓與降速區
     * rects: [{id, x, y, l, w, label, color}]；need: {x, y, l, w} 或 null（功能2 的輸入範圍）
     */
    function WaferView($wrap, $table, opts) {
        this.$wrap = $wrap;
        this.$table = $table;
        this.opts = opts;
        this.rows = {};
        this.pinned = '';
        this.hover = '';
        var self = this;

        $wrap.on('mouseenter', '.mor-rect', function () { self.setHover($(this).attr('data-id')); })
            .on('mousemove', '.mor-rect', function (e) { self.moveTip(e); })
            .on('mouseleave', '.mor-rect', function () { self.setHover(''); })
            .on('click', '.mor-rect', function () { self.togglePin($(this).attr('data-id')); });
        $table.on('mouseenter', 'tr[data-id]', function () { self.setHover($(this).attr('data-id'), true); })
            .on('mouseleave', 'tr[data-id]', function () { self.setHover('', true); })
            .on('click', 'tr[data-id]', function (e) {
                if ($(e.target).closest('a').length) { return; }
                self.togglePin($(this).attr('data-id'));
            });
    }
    /**
     * zoom = true：畫面只框住降速區與輸入範圍（功能2 用，區域通常集中在一小塊）；
     * 否則顯示整片晶圓（降速區超出時自動放大）
     */
    WaferView.prototype.draw = function (rects, need, zoom) {
        var w = CFG.wafer, R = w.diameter / 2, ext = R + w.margin;
        var self = this;
        this.rows = {};
        this.last = [rects, need, zoom];
        var x1 = Infinity, x2 = -Infinity, y1 = Infinity, y2 = -Infinity;
        function grow(r) {
            x1 = Math.min(x1, r.x - r.l / 2); x2 = Math.max(x2, r.x + r.l / 2);
            y1 = Math.min(y1, r.y - r.w / 2); y2 = Math.max(y2, r.y + r.w / 2);
            ext = Math.max(ext, Math.abs(r.x) + r.l / 2 + 5, Math.abs(r.y) + r.w / 2 + 5);
        }
        $.each(rects, function (i, r) {
            self.rows[r.id] = r;
            grow(r);
        });
        if (need) {
            grow(need);
        }
        // 可視範圍（mm，SVG 座標 y 向下 = -Y）
        var vx, vy, vs;
        if (zoom && x1 < Infinity) {
            vs = Math.max(x2 - x1, y2 - y1) * 1.6;
            vs = Math.max(vs, 30);
            vx = (x1 + x2) / 2 - vs / 2;
            vy = -(y1 + y2) / 2 - vs / 2;
        } else {
            ext = Math.ceil(ext / 10) * 10;
            vs = ext * 2;
            vx = -ext;
            vy = -ext;
        }
        var fs = vs / 52;   // 字體大小（mm）
        this.fs = fs;

        var svg = svgEl('svg', {
            'class': 'mor-svg', viewBox: vx + ' ' + vy + ' ' + vs + ' ' + vs,
            preserveAspectRatio: 'xMidYMid meet'
        });
        // 格線與刻度（整片晶圓用 [wafer] grid；放大時自動挑間距；X / Y = 0 加亮）
        var g = svgEl('g', { 'class': 'mor-grid' });
        var ticks = svgEl('g', { 'class': 'mor-ticks' });
        var step = w.grid;
        if (zoom) {
            var steps = [1, 2, 5, 10, 20, 25, 50, 100];
            step = steps[steps.length - 1];
            for (var si = 0; si < steps.length; si++) {
                if (vs / steps[si] <= 10) { step = steps[si]; break; }
            }
        }
        if (step > 0) {
            var v;
            for (v = Math.ceil(vx / step) * step; v <= vx + vs; v += step) {
                g.appendChild(svgEl('line', { 'class': Math.abs(v) < 1e-9 ? 'mor-axis' : 'mor-gridline', x1: v, y1: vy, x2: v, y2: vy + vs }));
                var tx = svgEl('text', { 'class': 'mor-tick', x: v + fs * 0.25, y: vy + vs - fs * 0.5, 'font-size': fs * 1.4 });
                tx.appendChild(document.createTextNode(String(Math.round(v * 1000) / 1000)));
                ticks.appendChild(tx);
            }
            for (v = Math.ceil(vy / step) * step; v <= vy + vs; v += step) {
                g.appendChild(svgEl('line', { 'class': Math.abs(v) < 1e-9 ? 'mor-axis' : 'mor-gridline', x1: vx, y1: v, x2: vx + vs, y2: v }));
                if (v < vy + vs - fs * 3) {
                    var ty = svgEl('text', { 'class': 'mor-tick', x: vx + fs * 0.25, y: v - fs * 0.3, 'font-size': fs * 1.4 });
                    ty.appendChild(document.createTextNode(String(Math.round(-v * 1000) / 1000)));
                    ticks.appendChild(ty);
                }
            }
        }
        // 晶圓外框（半透明，格線透得過去）
        svg.appendChild(svgEl('circle', { 'class': 'mor-wafer-fill', cx: 0, cy: 0, r: R }));
        svg.appendChild(g);
        // 晶圓外框 + notch（下方）
        svg.appendChild(svgEl('circle', { 'class': 'mor-wafer-circle', cx: 0, cy: 0, r: R }));
        var n = Math.max(R / 40, 2);
        svg.appendChild(svgEl('path', { 'class': 'mor-notch', d: 'M' + (-n) + ',' + R + ' L0,' + (R - n * 1.4) + ' L' + n + ',' + R + ' Z' }));
        svg.appendChild(ticks);
        var cap = svgEl('text', { 'class': 'mor-tick', x: vx + vs - fs * 0.5, y: vy + fs * 2, 'font-size': fs * 1.4, 'text-anchor': 'end' });
        cap.appendChild(document.createTextNode(zoom ? '放大顯示 · 格線 ' + step + ' mm' : w.diameter + ' mm · (0,0) = 晶圓中心'));
        svg.appendChild(cap);

        // 降速區
        var layer = svgEl('g', { 'class': 'mor-regions' });
        $.each(rects, function (i, r) {
            var attrs = {
                'class': 'mor-rect', 'data-id': r.id,
                x: r.x - r.l / 2, y: -(r.y + r.w / 2), width: r.l, height: r.w
            };
            if (r.color) {
                attrs.style = 'fill:' + r.color + ';stroke:' + r.color;
            }
            layer.appendChild(svgEl('rect', attrs));
        });
        // 標籤（區塊夠大才寫字，太小只靠 hover）
        if (this.opts.labels) {
            $.each(rects, function (i, r) {
                var size = Math.min(fs * 1.4, r.w * 0.85);
                if (size < fs * 0.9 || String(r.label).length * size * 0.62 > r.l) { return; }
                var t = svgEl('text', { 'class': 'mor-label', x: r.x, y: -r.y + size * 0.35, 'font-size': size, 'text-anchor': 'middle' });
                t.appendChild(document.createTextNode(r.label));
                layer.appendChild(t);
            });
        }
        svg.appendChild(layer);
        if (need) {
            svg.appendChild(svgEl('rect', {
                'class': 'mor-need', x: need.x - need.l / 2, y: -(need.y + need.w / 2), width: need.l, height: need.w
            }));
        }
        this.hl = svgEl('g', { 'class': 'mor-hl' });
        svg.appendChild(this.hl);

        this.$wrap.empty().append(svg).append('<div class="mor-tip" style="display:none"></div>');
        this.$tip = this.$wrap.find('.mor-tip');
        if (this.pinned && !this.rows[this.pinned]) {
            this.pinned = '';
        }
        this.hover = '';
        this.paint();
    };
    WaferView.prototype.current = function () { return this.hover || this.pinned; };
    WaferView.prototype.setHover = function (id, fromTable) {
        this.hover = id || '';
        if (!id) { this.$tip.hide(); }
        this.paint(fromTable && id);
    };
    WaferView.prototype.togglePin = function (id) {
        this.pinned = this.pinned === id ? '' : id;
        this.paint();
    };
    WaferView.prototype.unpin = function () {
        if (this.pinned) {
            this.pinned = '';
            this.paint();
        }
    };
    /** 高亮：表格列加 class；晶圓圖在最上層疊一個加粗的複本（不搬動原本的元素，滑鼠事件不會亂跳） */
    WaferView.prototype.paint = function (scrollRow) {
        var id = this.current(), r = this.rows[id];
        var $rows = this.$table.find('tr[data-id]');
        $rows.removeClass('is-hl is-pin');
        while (this.hl && this.hl.firstChild) {
            this.hl.removeChild(this.hl.firstChild);
        }
        if (this.pinned) {
            $rows.filter('[data-id="' + this.pinned + '"]').addClass('is-pin');
        }
        if (!r) {
            return;
        }
        var $tr = $rows.filter('[data-id="' + id + '"]').addClass('is-hl');
        var attrs = { 'class': 'mor-rect-hl', x: r.x - r.l / 2, y: -(r.y + r.w / 2), width: r.l, height: r.w };
        if (r.color) {
            attrs.style = 'fill:' + r.color;
        }
        this.hl.appendChild(svgEl('rect', attrs));
        var t = svgEl('text', { 'class': 'mor-label-hl', x: r.x, y: -(r.y + r.w / 2) - this.fs * 0.6, 'font-size': this.fs * 1.6, 'text-anchor': 'middle' });
        t.appendChild(document.createTextNode(r.label));
        this.hl.appendChild(t);
        // 從晶圓圖 hover 時，把表格捲到看得見那一列
        if (!scrollRow && $tr.length) {
            var $wrap = this.$table.closest('.pi-table-wrap');
            var box = $wrap[0];
            if (box && box.scrollHeight > box.clientHeight) {
                var top = $tr[0].offsetTop;
                if (top < box.scrollTop || top > box.scrollTop + box.clientHeight - 30) {
                    box.scrollTop = top - box.clientHeight / 2;
                }
            }
        }
    };
    WaferView.prototype.moveTip = function (e) {
        var r = this.rows[this.hover];
        if (!r) { return; }
        var off = this.$wrap.offset();
        this.$tip.html(this.opts.tip(r)).show();
        var x = e.pageX - off.left + 14, y = e.pageY - off.top + 14;
        var tw = this.$tip.outerWidth(), th = this.$tip.outerHeight();
        if (x + tw > this.$wrap.width()) { x = e.pageX - off.left - tw - 10; }
        if (y + th > this.$wrap.height()) { y = e.pageY - off.top - th - 10; }
        this.$tip.css({ left: Math.max(0, x), top: Math.max(0, y) });
    };

    function tipBase(r) {
        return '<b>' + esc(r.label) + '</b><br>' +
            '中心 (' + fmt(r.x, 2) + ', ' + fmt(r.y, 2) + ') mm<br>' +
            'L × W ' + fmt(r.l, 2) + ' × ' + fmt(r.w, 2) + ' mm · ' + fmt(r.area, 2) + ' mm²<br>' +
            'Scan ' + fmt(r.scan, 1) + ' · Step ' + fmt(r.step, 1) + ' mm/s';
    }

    // ==================================================================
    // 單選下拉（可搜尋，沿用選機表 .ts-dd 樣式）
    // ==================================================================
    function ToolPicker($root, onPick) {
        var self = this;
        this.$root = $root;
        this.onPick = onPick;
        this.list = [];
        $root.html(
            '<button type="button" class="ts-dd-btn mor-tool-btn"><span class="ts-dd-text">-</span> <span class="ts-dd-caret">▾</span></button>' +
            '<div class="ts-dd-panel" style="display:none">' +
            '<input type="text" class="ts-dd-search" placeholder="搜尋機台" autocomplete="off">' +
            '<div class="ts-dd-list"></div></div>'
        );
        this.$btn = $root.find('.ts-dd-btn');
        this.$panel = $root.find('.ts-dd-panel');
        this.$list = $root.find('.ts-dd-list');
        this.$search = $root.find('.ts-dd-search');
        this.$btn.on('click', function () {
            var open = self.$panel.is(':visible');
            $('.ts-dd-panel').hide();
            if (!open) {
                self.$panel.show();
                self.$search.val('');
                self.filter();
                self.$search.focus();
            }
        });
        this.$search.on('input keyup', function (e) {
            if (e.type === 'keyup' && e.which === 13) {
                var $first = self.$list.find('.ts-dd-item:visible').first();
                if ($first.length) { $first.click(); }
                return;
            }
            self.filter();
        });
        this.$list.on('click', '.ts-dd-item', function () {
            self.$panel.hide();
            self.onPick($(this).attr('data-value'));
        });
    }
    ToolPicker.prototype.set = function (list, value) {
        this.list = list;
        var html = '';
        $.each(list, function (i, o) {
            html += '<a href="javascript:void(0)" class="ts-dd-item' + (o.value === value ? ' is-current' : '') + '" data-value="' + esc(o.value) +
                '" data-text="' + esc(String(o.label).toLowerCase()) + '">' + esc(o.label) + '</a>';
        });
        this.$list.html(html || '<div class="dim">（沒有機台）</div>');
        var label = '-';
        $.each(list, function (i, o) { if (o.value === value) { label = o.label; } });
        this.$btn.find('.ts-dd-text').text(label);
    };
    ToolPicker.prototype.filter = function () {
        var q = $.trim(this.$search.val()).toLowerCase();
        this.$list.find('.ts-dd-item').each(function () {
            $(this).toggle(q === '' || $(this).attr('data-text').indexOf(q) >= 0);
        });
    };
    $(document).on('mousedown', function (e) {
        if (!$(e.target).closest('.ts-dd').length) {
            $('.ts-dd-panel').hide();
        }
    });

    // ==================================================================
    // 檔案狀態列（兩個分頁共用）
    // ==================================================================
    function filesHtml(files) {
        var html = '', bad = 0, list = '';
        var sample = false;
        $.each(files || [], function (i, f) {
            if (f.status === 'sample') {
                sample = true;
            } else if (f.status !== 'ok') {
                html += '<div class="alert pi-warn">&gt; ' + esc(f.label) + '：' + esc(f.message) + '</div>';
            }
            bad += f.bad;
            if (f.badLines && f.badLines.length) {
                list += '<div class="mor-bad-file">' + esc(f.label) + (f.name ? '（' + esc(f.name) + '）' : '') + '</div>';
                $.each(f.badLines, function (j, b) {
                    list += '<div class="mor-bad-line"><span class="mor-bad-no">第 ' + b.line + ' 行</span> ' + esc(b.reason) +
                        '<br><code>' + esc(b.text) + '</code></div>';
                });
                if (f.bad > f.badLines.length) {
                    list += '<div class="dim">… 另有 ' + (f.bad - f.badLines.length) + ' 行未列出</div>';
                }
            }
        });
        if (sample) {
            html = '<div class="alert pi-warn">&gt; 目前使用範例資料（config/scanner_mor.ini [view] sample = On）。填好各機型 [file.*] path 後把 sample 改成 Off。</div>' + html;
        }
        if (bad > 0) {
            html += '<div class="mor-bad"><span class="mor-bad-count">⚠ 略過 ' + bad + ' 行格式錯誤</span>' +
                (CFG.isAdmin && list ? ' <a href="#" class="mor-bad-toggle">[ 顯示明細 ]</a><div class="mor-bad-list" style="display:none">' + list + '</div>' : '') +
                '</div>';
        }
        return html;
    }
    $(document).on('click', '.mor-bad-toggle', function (e) {
        e.preventDefault();
        var $l = $(this).siblings('.mor-bad-list').toggle();
        $(this).text($l.is(':visible') ? '[ 隱藏明細 ]' : '[ 顯示明細 ]');
    });

    // ==================================================================
    // 分頁
    // ==================================================================
    function selectSheet(sheet) {
        if (sheet !== 'tool' && sheet !== 'match') {
            sheet = 'tool';
        }
        state.sheet = sheet;
        store(K.sheet, sheet);
        $('#mor-sheets .pi-tab').each(function () {
            $(this).toggleClass('active', $(this).attr('data-sheet') === sheet);
        });
        $('#mor-sheet-tool').toggle(sheet === 'tool');
        $('#mor-sheet-match').toggle(sheet === 'match');
        syncUrl();
    }
    $('#mor-sheets').on('click', '.pi-tab', function (e) {
        e.preventDefault();
        selectSheet($(this).attr('data-sheet'));
    });
    $('#mor-export-btn').on('click', function () {
        var $p = $('#mor-export .ts-dd-panel');
        var open = $p.is(':visible');
        $('.ts-dd-panel').hide();
        if (!open) { $p.show(); }
    });
    $('#mor-export').on('click', '.ts-dd-item', function () { $('#mor-export .ts-dd-panel').hide(); });

    // ==================================================================
    // 功能1：By tool
    // ==================================================================
    var picker = new ToolPicker($('#mor-tool'), function (tool) { selectTool(tool); });
    views.tool = new WaferView($('#mor-t-wafer'), $('#mor-t-table'), { labels: true, tip: tipBase });

    function selectModel(model, tool) {
        if (!hasModel(model)) {
            model = CFG.models[0].key;
        }
        state.model = model;
        store(K.model, model);
        $('#mor-model .btn').each(function () {
            $(this).toggleClass('is-on', $(this).attr('data-model') === model);
        });
        if (state.cache[model]) {
            afterData(state.cache[model], tool);
            return;
        }
        if (state.request) {
            state.request.abort();
        }
        $('#mor-t-error').hide();
        $('#mor-t-table').html('<div class="dim">&gt; LOADING...</div>');
        state.request = $.ajax({ url: CFG.urls.data, data: { model: model }, dataType: 'json', cache: false })
            .done(function (res) {
                if (!res || !res.ok) {
                    $('#mor-t-error').text('> ' + ((res && res.error) || '讀取失敗')).show();
                    return;
                }
                state.cache[model] = res;
                if (state.model === model) {
                    afterData(res, tool);
                }
            })
            .fail(function (xhr, status) {
                var msg = ajaxError(xhr, status);
                if (msg) { $('#mor-t-error').text('> ' + msg).show(); }
            })
            .always(function () { state.request = null; });
    }
    $('#mor-model').on('click', '.btn', function () { selectModel($(this).attr('data-model')); });

    function afterData(res, tool) {
        $('#mor-t-files').html(filesHtml(res.files));
        if (!tool || $.inArray(tool, res.tools) < 0) {
            tool = store(K.tool + res.model);
        }
        if (!tool || $.inArray(tool, res.tools) < 0) {
            tool = res.tools.length ? res.tools[0] : '';
        }
        picker.set($.map(res.tools, function (t) { return { value: t, label: t + '（' + res.rows[t].length + '）' }; }), tool);
        selectTool(tool);
    }

    function selectTool(tool) {
        var res = state.cache[state.model];
        if (!res) { return; }
        state.tool = tool;
        if (tool) { store(K.tool + state.model, tool); }
        picker.set(picker.list, tool);
        views.tool.pinned = '';
        renderTool();
        syncUrl();
    }

    function sortRows(list) {
        var k = state.sort.key, d = state.sort.dir;
        var out = list.slice(0);
        out.sort(function (a, b) {
            var c;
            if (k === 'slot') {
                var sa = a.sn === null ? 1e15 : a.sn, sb = b.sn === null ? 1e15 : b.sn;
                c = sa - sb || (a.slot < b.slot ? -1 : (a.slot > b.slot ? 1 : 0)) || (a.file < b.file ? -1 : (a.file > b.file ? 1 : 0)) || a.line - b.line;
            } else {
                var va = a[k] === null ? -1e15 : a[k], vb = b[k] === null ? -1e15 : b[k];
                c = va - vb || a.line - b.line;
            }
            return c * d;
        });
        return out;
    }

    function renderTool() {
        var res = state.cache[state.model];
        var tool = state.tool;
        var list = tool && res.rows[tool] ? res.rows[tool] : [];
        var file = null;
        $.each(res.files, function (i, f) { if (f.model === res.model) { file = f; } });

        var slots = {}, dup = 0;
        $.each(list, function (i, r) {
            slots[r.slot] = (slots[r.slot] || 0) + 1;
            if (slots[r.slot] === 2) { dup++; }
        });
        var info = [];
        if (file && file.updated) { info.push('檔案更新：' + esc(file.updated)); }
        if (tool) {
            info.push(esc(tool) + ' 共 ' + list.length + ' 個降速區' + (dup ? '（' + dup + ' 個 slot 有多筆，皆有效）' : ''));
        }
        $('#mor-t-info').html(info.join(' · '));
        $('#mor-t-title').text(tool ? '// ' + tool + ' · ' + res.label : '');

        var rects = $.map(list, function (r) {
            return $.extend({}, r, { label: r.slot });
        });
        views.tool.draw(rects, null);

        if (!res.tools.length) {
            $('#mor-t-table').html('<div class="dim">&gt; ' + esc(res.label) + ' 沒有任何降速區資料</div>');
            return;
        }
        var cols = [
            ['slot', 'Slot'], ['x', 'X (mm)'], ['y', 'Y (mm)'], ['l', 'Length'], ['w', 'Width'],
            ['area', 'Area (mm²)'], ['scan', 'Scan (mm/s)'], ['step', 'Step (mm/s)']
        ];
        var h = '<table class="table pi-table mor-table"><thead><tr>';
        $.each(cols, function (i, c) {
            var on = state.sort.key === c[0];
            h += '<th data-sort="' + c[0] + '"' + (on ? ' class="is-sorted" data-dir="' + (state.sort.dir > 0 ? 'asc' : 'desc') + '"' : '') + '>' + c[1] + '</th>';
        });
        h += '</tr></thead><tbody>';
        $.each(sortRows(list), function (i, r) {
            var warn = [];
            if ($.inArray('area', r.warn) >= 0) { warn.push('檔案的 Area 與 L × W（' + fmt(r.l * r.w, 2) + '）不一致'); }
            if ($.inArray('file', r.warn) >= 0) { warn.push('這一行放在 ' + r.file + ' 的檔案（第 ' + r.line + ' 行），依機台代號歸到 ' + res.label); }
            h += '<tr data-id="' + esc(r.id) + '">' +
                '<td>' + esc(r.slot) + (warn.length ? ' <span class="mor-warn" title="' + esc(warn.join('\n')) + '">⚠</span>' : '') + '</td>' +
                '<td>' + fmt(r.x, 2) + '</td><td>' + fmt(r.y, 2) + '</td>' +
                '<td>' + fmt(r.l, 2) + '</td><td>' + fmt(r.w, 2) + '</td>' +
                '<td>' + fmt(r.area, 2) + (r.areaCalc ? '<span class="dim" title="檔案沒有 Area，用 L × W 計算">*</span>' : '') + '</td>' +
                '<td>' + fmt(r.scan, 1) + '</td><td>' + fmt(r.step, 1) + '</td></tr>';
        });
        h += '</tbody></table>';
        $('#mor-t-table').html(h);
        views.tool.paint(true);
    }
    $('#mor-t-table').on('click', 'th[data-sort]', function () {
        var k = $(this).attr('data-sort');
        state.sort = { key: k, dir: state.sort.key === k ? -state.sort.dir : 1 };
        renderTool();
    });

    // ==================================================================
    // 功能2：反查相似 MOR
    // ==================================================================
    views.match = new WaferView($('#mor-m-wafer'), $('#mor-m-table'), {
        labels: false,
        tip: function (r) {
            return tipBase(r) + '<br>符合方式：' + TYPE_TEXT[r.type] + ' · ΔX ' + signed(r.dx, 2) + ' · ΔY ' + signed(r.dy, 2) + ' · 面積 ' + signed(r.darea, 1) + '%';
        }
    });

    var FORM = ['x', 'y', 'l', 'w', 'ct', 'at'];
    function loadForm() {
        var saved = null;
        try { saved = $.parseJSON(store(K.form) || 'null'); } catch (e) { saved = null; }
        saved = saved || {};
        $('#mor-ct').val(saved.ct !== undefined ? saved.ct : CFG.match.center_tol);
        $('#mor-at').val(saved.at !== undefined ? saved.at : CFG.match.area_tol);
        $.each(['x', 'y', 'l', 'w'], function (i, k) { $('#mor-' + k).val(saved[k] !== undefined ? saved[k] : ''); });
        if (saved.near !== undefined) { $('#mor-near').prop('checked', !!saved.near); }
        if (saved.cover !== undefined) { $('#mor-cover').prop('checked', !!saved.cover); }
        if (saved.all !== undefined) { $('#mor-all').prop('checked', !!saved.all); }
    }
    function saveForm() {
        var o = {};
        $.each(FORM, function (i, k) { o[k] = $.trim($('#mor-' + k).val()); });
        o.near = $('#mor-near').prop('checked');
        o.cover = $('#mor-cover').prop('checked');
        o.all = $('#mor-all').prop('checked');
        store(K.form, JSON.stringify(o));
    }

    function toolColors(rows) {
        var pal = isLight() ? PALETTE_LIGHT : PALETTE_DARK, map = {}, n = 0;
        $.each(rows, function (i, r) {
            if (!map.hasOwnProperty(r.tool)) { map[r.tool] = pal[n++ % pal.length]; }
        });
        return map;
    }

    function runMatch() {
        var p = {
            x: $.trim($('#mor-x').val()), y: $.trim($('#mor-y').val()),
            l: $.trim($('#mor-l').val()), w: $.trim($('#mor-w').val()),
            center_tol: $.trim($('#mor-ct').val()), area_tol: $.trim($('#mor-at').val()),
            near: $('#mor-near').prop('checked') ? 1 : 0,
            cover: $('#mor-cover').prop('checked') ? 1 : 0,
            all_slots: $('#mor-all').prop('checked') ? 1 : 0
        };
        var miss = [];
        $.each([['x', '中心 X'], ['y', '中心 Y'], ['l', 'Length'], ['w', 'Width']], function (i, f) {
            if (p[f[0]] === '' || isNaN(Number(p[f[0]]))) { miss.push(f[1]); }
        });
        if (miss.length) {
            $('#mor-m-error').text('> 請輸入數字：' + miss.join('、')).show();
            return;
        }
        if (!p.near && !p.cover) {
            $('#mor-m-error').text('> 請至少勾選一種比對方式（相近 / 涵蓋）').show();
            return;
        }
        saveForm();
        $('#mor-m-error').hide();
        if (state.matchReq) { state.matchReq.abort(); }
        $('#mor-go').prop('disabled', true);
        state.matchReq = $.ajax({ url: CFG.urls.match, data: p, dataType: 'json', cache: false })
            .done(function (res) {
                if (!res || !res.ok) {
                    $('#mor-m-error').text('> ' + ((res && res.error) || '查詢失敗')).show();
                    return;
                }
                state.match = res;
                views.match.pinned = '';
                renderMatch();
            })
            .fail(function (xhr, status) {
                var msg = ajaxError(xhr, status);
                if (msg) { $('#mor-m-error').text('> ' + msg).show(); }
            })
            .always(function () {
                state.matchReq = null;
                $('#mor-go').prop('disabled', false);
            });
    }
    $('#mor-form').on('submit', function (e) {
        e.preventDefault();
        runMatch();
    });
    // 只切換「每台列全部 slot」時直接重查
    $('#mor-all').on('change', function () {
        if (state.match) { runMatch(); }
    });

    function renderMatch() {
        var res = state.match;
        if (!res) {
            views.match.draw([], null);
            return;
        }
        $('#mor-m-files').html(filesHtml(res.files));
        var colors = toolColors(res.rows);
        var rects = $.map(res.rows, function (r) {
            return $.extend({}, r, { label: r.tool + ' · ' + r.slot, color: colors[r.tool] });
        });
        // 先畫面積大的，讓小的在上層比較好點
        rects.sort(function (a, b) { return b.l * b.w - a.l * a.w; });
        views.match.draw(rects, res.need, $('#mor-zoom').prop('checked') && rects.length > 0);

        var s;
        if (!res.total) {
            s = '&gt; 沒有符合的 MOR，可放寬容差或勾選另一種比對方式';
        } else {
            s = '&gt; ' + res.tools + ' 台機台符合（共 ' + res.total + ' 筆降速區）' +
                (res.opt.all_slots ? '' : '，每台只列最像的一筆') +
                (res.shown >= res.limit ? '；只列前 ' + res.limit + ' 筆' : '');
        }
        $('#mor-m-summary').html(s);
        if (!res.rows.length) {
            $('#mor-m-table').html('');
            return;
        }
        var h = '<table class="table pi-table mor-table"><thead><tr>' +
            '<th>機台</th><th>機型</th><th>Slot</th><th>X</th><th>Y</th><th>L</th><th>W</th>' +
            '<th>ΔX</th><th>ΔY</th><th>Area</th><th>Δ面積</th><th>符合方式</th><th>Scan</th><th>Step</th>' +
            '</tr></thead><tbody>';
        $.each(res.rows, function (i, r) {
            var more = !res.opt.all_slots && r.count > 1 ? ' <span class="dim" title="這台共有 ' + r.count + ' 筆符合；勾「每台列全部 slot」可全部列出">(+' + (r.count - 1) + ')</span>' : '';
            h += '<tr data-id="' + esc(r.id) + '">' +
                '<td><span class="mor-swatch" style="background:' + colors[r.tool] + '"></span> ' +
                '<a href="#" class="mor-goto" data-model="' + esc(r.model) + '" data-tool="' + esc(r.tool) + '" title="切到功能1 看這台">' + esc(r.tool) + '</a>' + more + '</td>' +
                '<td>' + esc(r.model) + '</td><td>' + esc(r.slot) + '</td>' +
                '<td>' + fmt(r.x, 2) + '</td><td>' + fmt(r.y, 2) + '</td><td>' + fmt(r.l, 2) + '</td><td>' + fmt(r.w, 2) + '</td>' +
                '<td>' + signed(r.dx, 2) + '</td><td>' + signed(r.dy, 2) + '</td>' +
                '<td>' + fmt(r.area, 2) + '</td><td>' + signed(r.darea, 1) + '%</td>' +
                '<td class="mor-type mor-type-' + r.type + '">' + TYPE_TEXT[r.type] + '</td>' +
                '<td>' + fmt(r.scan, 1) + '</td><td>' + fmt(r.step, 1) + '</td></tr>';
        });
        h += '</tbody></table>';
        $('#mor-m-table').html(h);
        views.match.paint(true);
    }
    $('#mor-m-table').on('click', '.mor-goto', function (e) {
        e.preventDefault();
        var model = $(this).attr('data-model'), tool = $(this).attr('data-tool');
        selectSheet('tool');
        if (state.model === model && state.cache[model]) {
            selectTool(tool);
        } else {
            selectModel(model, tool);
        }
    });

    // ==================================================================
    // 全域：Esc 取消固定、主題切換重畫
    // ==================================================================
    $(document).on('keydown', function (e) {
        if (e.which !== 27) { return; }
        if ($('.ts-dd-panel:visible').length) {
            $('.ts-dd-panel').hide();
            return;
        }
        views.tool.unpin();
        views.match.unpin();
    });
    $('#mor-zoom').on('change', function () {
        store(K.zoom, this.checked ? '1' : '0');
        if (state.match) { renderMatch(); }
    });
    $(document).on('aisle:theme', function () {
        if (state.match) { renderMatch(); }
    });

    // ==================================================================
    // 啟動
    // ==================================================================
    loadForm();
    $('#mor-zoom').prop('checked', store(K.zoom) !== '0');
    selectSheet(CFG.sheet || store(K.sheet) || 'tool');
    selectModel(hasModel(CFG.model) ? CFG.model : (store(K.model) || ''), CFG.tool || '');
    views.match.draw([], null);
}(window.jQuery));
