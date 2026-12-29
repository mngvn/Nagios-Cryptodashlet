/* CryptoDash front end. Plain JavaScript and SVG: nothing is loaded from other sites. */
(function () {
    'use strict';
    if (window.CryptoDash) return;

    var RANGES = ['24h', '7d', '30d', '90d'];
    var REFRESH_MS = 60000;
    var SVG = 'http://www.w3.org/2000/svg';

    // Text always goes in as text, never as HTML: plugin output is untrusted.
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function svg(tag, attrs, text) {
        var n = document.createElementNS(SVG, tag);
        Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); });
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function usd(n) {
        var digits = n >= 10000 ? 0 : n >= 1 ? 2 : 4;
        return '$' + n.toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }
    // Axis ticks need enough decimals to tell neighbouring ticks apart.
    function usdTick(n, step) {
        var digits = Math.min(8, Math.max(0, -Math.floor(Math.log(step) / Math.LN10 + 1e-9)));
        return '$' + n.toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }
    function ago(seconds) {
        if (seconds < 60) return 'just now';
        if (seconds < 3600) return Math.floor(seconds / 60) + 'm ago';
        if (seconds < 86400) return Math.floor(seconds / 3600) + 'h ago';
        return Math.floor(seconds / 86400) + 'd ago';
    }
    function when(epoch, range) {
        var d = new Date(epoch * 1000);
        var day = d.toLocaleDateString([], { month: 'short', day: 'numeric' });
        var time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        return range === '24h' ? time : range === '7d' ? day + ' ' + time : day;
    }
    function niceStep(span, count) {
        var raw = span / count, mag = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10)), r = raw / mag;
        return (r <= 1 ? 1 : r <= 2 ? 2 : r <= 5 ? 5 : 10) * mag;
    }

    function getJSON(url) {
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            return r.text().then(function (body) {
                var json;
                try { json = JSON.parse(body); } catch (e) {
                    throw new Error('Unexpected answer from Nagios XI (HTTP ' + r.status + '). Your session may have ended; reload the page.');
                }
                if (json && json.error && !r.ok) throw new Error(json.error);
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return json;
            });
        });
    }

    function mount(id, cfg) {
        var root = document.getElementById(id);
        if (!root) return;
        root.textContent = '';

        var state = {
            coin: cfg.coins[0], range: cfg.range, tab: 'critical',
            history: null, historyError: '', alerts: null, alertsError: '', updated: null
        };
        var requestNo = 0;

        /* skeleton */
        var head = el('div', 'cd-head'), title = el('div', 'cd-title'), ranges = el('div', 'cd-ranges');
        head.appendChild(title); head.appendChild(ranges);
        var coins = el('div', 'cd-coins');
        var chart = el('div', 'cd-chart');
        var tip = el('div', 'cd-tip'); tip.style.display = 'none';
        var tabs = el('div', 'cd-tabs');
        var rows = el('div', 'cd-rows');
        var foot = el('div', 'cd-foot');
        [head, coins, chart, tabs, rows, foot].forEach(function (n) { root.appendChild(n); });

        var rangeButtons = RANGES.map(function (r) {
            var b = el('button', '', r); b.type = 'button';
            b.onclick = function () { state.range = r; pick(); };
            ranges.appendChild(b);
            return b;
        });
        var coinButtons = {};
        cfg.coins.forEach(function (c) {
            var b = el('button'); b.type = 'button';
            var top = el('div', 'cd-coin-top');
            var change = el('span', 'cd-muted'), price = el('div', 'cd-price', '--');
            top.appendChild(el('span', '', c)); top.appendChild(change);
            b.appendChild(top); b.appendChild(price);
            b.onclick = function () { state.coin = c; pick(); };
            coins.appendChild(b);
            coinButtons[c] = { button: b, change: change, price: price };
        });
        var tabButtons = {};
        ['critical', 'warning'].forEach(function (t) {
            var b = el('button'); b.type = 'button';
            var key = el('span', 'cd-key'); key.style.background = 'var(--' + t + ')';
            var label = el('span');
            b.appendChild(key); b.appendChild(label);
            b.onclick = function () { state.tab = t; drawAlerts(); };
            tabs.appendChild(b);
            tabButtons[t] = { button: b, label: label };
        });

        function pressed() {
            rangeButtons.forEach(function (b, i) { b.setAttribute('aria-pressed', RANGES[i] === state.range); });
            cfg.coins.forEach(function (c) { coinButtons[c].button.setAttribute('aria-pressed', c === state.coin); });
        }
        function pick() {
            pressed();
            state.history = null; state.historyError = '';
            drawChart();
            loadHistory();
        }

        /* loading: each part fails on its own, so a price outage never hides alerts */
        function loadQuotes() {
            return getJSON(cfg.ajax + '&mode=quotes&coins=' + cfg.coins.join(',')).then(function (r) {
                cfg.coins.forEach(function (c) { drawQuote(c, r.quotes[c] || { error: 'No data' }); });
            }, function (e) {
                cfg.coins.forEach(function (c) { drawQuote(c, { error: e.message }); });
            });
        }
        function loadHistory() {
            var no = ++requestNo;
            return getJSON(cfg.ajax + '&mode=history&coin=' + state.coin + '&range=' + state.range).then(function (r) {
                if (no !== requestNo) return;   // another coin or range was chosen meanwhile
                state.history = r.error ? null : r;
                state.historyError = r.error || '';
            }, function (e) {
                if (no !== requestNo) return;
                state.history = null; state.historyError = e.message;
            }).then(function () { if (no === requestNo) drawChart(); });
        }
        function loadAlerts() {
            return getJSON(cfg.ajax + '&mode=alerts&unhandled=' + (cfg.alerts === 'unhandled' ? 1 : 0)).then(function (r) {
                state.alerts = r; state.alertsError = '';
            }, function (e) {
                state.alerts = null; state.alertsError = e.message;
            }).then(function () { drawAlerts(); drawChart(); });
        }
        function refresh() {
            return Promise.all([loadQuotes(), loadHistory(), loadAlerts()]).then(function () {
                state.updated = new Date(); drawFoot();
            });
        }

        function drawQuote(c, q) {
            var b = coinButtons[c];
            b.price.textContent = q.error ? '--' : usd(q.price);
            b.price.className = 'cd-price' + (q.error || q.stale ? ' cd-muted' : '');
            if (q.error) {
                b.change.className = 'cd-muted'; b.change.textContent = 'no data';
            } else if (q.stale) {
                b.change.className = 'cd-muted'; b.change.textContent = 'old';
            } else if (q.change === null) {
                b.change.className = 'cd-muted'; b.change.textContent = '';
            } else {
                b.change.className = q.change >= 0 ? 'cd-up' : 'cd-down';
                b.change.textContent = (q.change >= 0 ? '\u25B2 ' : '\u25BC ') + Math.abs(q.change).toFixed(2) + '%';
            }
            b.button.title = q.error ? q.error : c + ', change over 24 hours. ' + q.source + ', ' + new Date(q.at * 1000).toLocaleString();
        }

        /* Two panels on one time axis: price above, open alerts by start time below. */
        function drawChart() {
            title.textContent = state.coin + ' / USD';
            chart.textContent = ''; chart.appendChild(tip); tip.style.display = 'none';
            var W = chart.clientWidth, H = chart.clientHeight;
            if (W < 80 || H < 80) return;
            var s = svg('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': state.coin + ' price and open alerts by start time' });
            chart.insertBefore(s, tip);

            var h = state.history;
            if (!h || !h.points.length) {
                s.appendChild(svg('text', { x: W / 2, y: H / 2, 'text-anchor': 'middle', 'class': 'cd-message' },
                    state.historyError ? 'Prices unavailable: ' + state.historyError : 'Loading\u2026'));
                if (!state.historyError) return;
            }
            var pts = h ? h.points : [];
            var spans = { '24h': 86400, '7d': 604800, '30d': 2592000, '90d': 7776000 };
            var to = h ? h.to : Math.floor(Date.now() / 1000), from = h ? h.from : to - spans[state.range];

            var L = 58, R = 10, barsH = Math.min(60, H * 0.28), axisH = 16, labelH = 16;
            var top = 8, priceBottom = H - axisH - barsH - labelH, barsTop = priceBottom + labelH, barsBottom = H - axisH;
            function X(t) { return L + (t - from) / (to - from) * (W - L - R); }

            /* price */
            var Y = null;
            if (pts.length) {
                var first = pts[0][1], last = pts[pts.length - 1][1], pct = (last - first) / first * 100;
                title.appendChild(el('span', '', (pct >= 0 ? '+' : '\u2212') + Math.abs(pct).toFixed(1) + '% over ' + state.range
                    + (h.stale ? ' \u00B7 price source down, showing ' + when(h.at, '7d') : '')));

                var lo = Infinity, hi = -Infinity;
                pts.forEach(function (p) { lo = Math.min(lo, p[1]); hi = Math.max(hi, p[1]); });
                if (lo === hi) { lo *= 0.99; hi *= 1.01; }
                var step = niceStep(hi - lo, Math.max(2, Math.floor((priceBottom - top) / 40)));
                lo = Math.floor(lo / step) * step; hi = Math.ceil(hi / step) * step;
                Y = function (v) { return priceBottom - (v - lo) / (hi - lo) * (priceBottom - top); };
                for (var i = 0; i <= Math.round((hi - lo) / step); i++) {
                    var v = lo + i * step;
                    s.appendChild(svg('line', { x1: L, x2: W - R, y1: Y(v), y2: Y(v), stroke: 'var(--line)' }));
                    s.appendChild(svg('text', { x: L - 6, y: Y(v) + 3, 'text-anchor': 'end' }, usdTick(v, step)));
                }
                s.appendChild(svg('path', {
                    d: 'M' + pts.map(function (p) { return X(p[0]).toFixed(1) + ',' + Y(p[1]).toFixed(1); }).join('L'),
                    fill: 'none', stroke: 'var(--price)', 'stroke-width': 2, 'stroke-linejoin': 'round'
                }));
            }

            /* time axis */
            var ticks = Math.max(2, Math.min(7, Math.floor((W - L - R) / 90)));
            for (var t = 0; t <= ticks; t++) {
                var at = from + (to - from) * t / ticks;
                s.appendChild(svg('text', {
                    x: X(at), y: H - 3, 'text-anchor': t === 0 ? 'start' : t === ticks ? 'end' : 'middle'
                }, when(at, state.range === '24h' ? '24h' : '30d')));
            }

            /* alerts */
            var N = { '24h': 24, '7d': 28, '30d': 30, '90d': 30 }[state.range];
            var buckets = [];
            for (var b = 0; b < N; b++) buckets.push({ critical: 0, warning: 0 });
            var older = 0;
            if (state.alerts) {
                ['critical', 'warning'].forEach(function (k) {
                    state.alerts[k].starts.forEach(function (st) {
                        if (st < from) { older++; return; }
                        buckets[Math.min(N - 1, Math.floor((st - from) / (to - from) * N))][k]++;
                    });
                });
            }
            var most = Math.max.apply(null, buckets.map(function (x) { return x.critical + x.warning; }));
            s.appendChild(svg('text', { x: L, y: barsTop - 4 }, state.alerts
                ? 'Open alerts by start time' + (older ? ' (' + older + ' started earlier)' : '')
                : state.alertsError ? 'Alerts unavailable' : 'Loading alerts\u2026'));
            s.appendChild(svg('line', { x1: L, x2: W - R, y1: barsBottom, y2: barsBottom, stroke: 'var(--line)' }));
            if (most) {
                s.appendChild(svg('text', { x: L - 6, y: barsTop + 8, 'text-anchor': 'end' }, most));
                var bw = (W - L - R) / N;
                buckets.forEach(function (bk, i) {
                    var y = barsBottom;
                    ['critical', 'warning'].forEach(function (k) {
                        if (!bk[k]) return;
                        var full = bk[k] / most * (barsBottom - barsTop);
                        s.appendChild(svg('rect', {
                            x: L + i * bw + 1, width: Math.max(1, bw - 2),
                            y: y - full, height: Math.max(1, full - 1), rx: 1, fill: 'var(--' + k + ')'
                        }));
                        y -= full;
                    });
                });
            }

            /* hover */
            var cross = svg('line', { y1: top, y2: barsBottom, stroke: 'var(--muted)', visibility: 'hidden' });
            var dot = svg('circle', { r: 4, fill: 'var(--price)', stroke: 'var(--surface)', 'stroke-width': 2, visibility: 'hidden' });
            s.appendChild(cross); s.appendChild(dot);
            s.onpointerleave = function () {
                tip.style.display = 'none';
                cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden');
            };
            s.onpointermove = function (ev) {
                var x = Math.max(L, Math.min(W - R, ev.clientX - s.getBoundingClientRect().left));
                var time = from + (x - L) / (W - L - R) * (to - from);
                tip.textContent = '';
                if (pts.length) {
                    var near = pts.reduce(function (a, p) { return Math.abs(p[0] - time) < Math.abs(a[0] - time) ? p : a; });
                    x = X(near[0]); time = near[0];
                    dot.setAttribute('cx', x); dot.setAttribute('cy', Y(near[1])); dot.setAttribute('visibility', 'visible');
                    tip.appendChild(el('strong', '', usd(near[1])));
                }
                tip.appendChild(el('div', 'cd-muted', when(time, state.range === '90d' ? '30d' : '7d')));
                if (state.alerts) {
                    var bk = buckets[Math.max(0, Math.min(N - 1, Math.floor((time - from) / (to - from) * N)))];
                    ['critical', 'warning'].forEach(function (k) {
                        if (!bk[k]) return;
                        var line = el('div'), key = el('span', 'cd-key');
                        key.style.background = 'var(--' + k + ')';
                        line.appendChild(key); line.appendChild(document.createTextNode(bk[k] + ' ' + k));
                        tip.appendChild(line);
                    });
                }
                cross.setAttribute('x1', x); cross.setAttribute('x2', x); cross.setAttribute('visibility', 'visible');
                tip.style.display = 'block';
                var left = x + 12 + tip.offsetWidth > W ? x - 12 - tip.offsetWidth : x + 12;
                tip.style.left = Math.max(0, left) + 'px'; tip.style.top = top + 'px';
            };
        }

        function drawAlerts() {
            var names = { critical: 'Critical', warning: 'Warning' };
            Object.keys(tabButtons).forEach(function (t) {
                tabButtons[t].button.setAttribute('aria-pressed', t === state.tab);
                tabButtons[t].label.textContent = names[t] + ' ' + (state.alerts ? state.alerts[t].count : '--');
            });
            rows.textContent = '';
            if (!state.alerts) {
                rows.appendChild(el('div', 'cd-note', state.alertsError ? '\u26A0 Alerts unavailable. ' + state.alertsError : 'Loading\u2026'));
                return;
            }
            var data = state.alerts[state.tab];
            var hidden = data.hidden ? ' ' + data.hidden + ' acknowledged or in downtime.' : '';
            if (!data.rows.length) {
                rows.appendChild(el('div', 'cd-note', 'No open ' + state.tab + ' alerts.' + hidden));
                return;
            }
            var table = el('table'), hr = el('tr'), thead = el('thead'), body = el('tbody');
            ['Host', 'Service', 'Since', 'Output'].forEach(function (x) { hr.appendChild(el('th', '', x)); });
            thead.appendChild(hr); table.appendChild(thead); table.appendChild(body);
            var now = Date.now() / 1000;
            data.rows.forEach(function (r) {
                var tr = el('tr');
                tr.appendChild(el('td', '', r.host));
                var svc = el('td'), a = el('a', '', r.service);
                a.href = cfg.detail + '&host=' + encodeURIComponent(r.host) + '&service=' + encodeURIComponent(r.service);
                svc.appendChild(a);
                if (r.handled) svc.appendChild(el('span', 'cd-muted', ' (handled)'));
                tr.appendChild(svc);
                var since = el('td', 'cd-muted', r.since ? ago(now - r.since) : '-');
                if (r.since) since.title = new Date(r.since * 1000).toLocaleString();
                tr.appendChild(since);
                var out = el('td', 'cd-out', r.output); out.title = r.output;
                tr.appendChild(out);
                body.appendChild(tr);
            });
            rows.appendChild(table);
            if (data.count > data.rows.length) {
                rows.appendChild(el('div', 'cd-note cd-muted', 'Newest ' + data.rows.length + ' of ' + data.count + ' shown.'));
            }
        }
        function drawFoot() {
            foot.textContent = 'Checked ' + state.updated.toLocaleTimeString()
                + (state.history ? ' \u00B7 Prices: ' + state.history.source : '');
        }

        pressed(); drawAlerts(); drawChart(); refresh();

        var lastSize = '';
        var watcher = window.ResizeObserver ? new ResizeObserver(function () {
            var size = chart.clientWidth + 'x' + chart.clientHeight;
            if (size !== lastSize) { lastSize = size; drawChart(); }
        }) : null;
        if (watcher) watcher.observe(chart);

        // XI may replace or remove the dashlet; stop when this copy leaves the page.
        var timer = setInterval(function () {
            if (!document.body.contains(foot)) {
                clearInterval(timer);
                if (watcher) watcher.disconnect();
            } else if (!document.hidden) {
                refresh();
            }
        }, REFRESH_MS);
    }

    window.CryptoDash = { mount: mount };
})();
