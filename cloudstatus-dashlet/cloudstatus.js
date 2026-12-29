/* Cloud Status front end. */
(function () {
    'use strict';
    if (window.CloudStatus) return;

    var REFRESH_MS = 60000;
    var SVG = 'http://www.w3.org/2000/svg';
    var LABEL = { ok: 'Operational', info: 'Notice', degraded: 'Degraded', outage: 'Outage', unknown: 'Unknown' };
    var RANK = { outage: 4, degraded: 3, unknown: 2, info: 1, ok: 0 };
    // Each level has its own shape, so colour is never the only signal.
    var SHAPE = {
        ok: ['circle', { cx: 8, cy: 8, r: 7 }, 'M4.5 8.2l2.4 2.4 4.6-5'],
        info: ['circle', { cx: 8, cy: 8, r: 7 }, 'M8 7v4.5M8 4.2v.6'],
        degraded: ['path', { d: 'M8 1l7.5 14H.5z' }, 'M8 6v4M8 12.2v.6'],
        outage: ['path', { d: 'M5 .8h6L15.2 5v6L11 15.2H5L.8 11V5z' }, 'M5.2 5.2l5.6 5.6M10.8 5.2l-5.6 5.6'],
        unknown: ['circle', { cx: 8, cy: 8, r: 7 }, 'M5.8 6.2a2.2 2.2 0 1 1 3.2 2c-.7.4-1 .8-1 1.5M8 11.8v.6']
    };

    // Text always goes in as text, never as HTML: feed contents are untrusted.
    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function icon(level) {
        var s = document.createElementNS(SVG, 'svg'), d = SHAPE[level];
        s.setAttribute('viewBox', '0 0 16 16'); s.setAttribute('class', 'cs-icon'); s.setAttribute('aria-hidden', 'true');
        var shape = document.createElementNS(SVG, d[0]);
        Object.keys(d[1]).forEach(function (k) { shape.setAttribute(k, d[1][k]); });
        shape.setAttribute('fill', 'var(--' + level + ')');
        var mark = document.createElementNS(SVG, 'path');
        mark.setAttribute('d', d[2]); mark.setAttribute('fill', 'none'); mark.setAttribute('stroke-width', '1.8');
        mark.setAttribute('stroke-linecap', 'round');
        mark.setAttribute('stroke', level === 'degraded' || level === 'unknown' ? '#191919' : '#ffffff');
        s.appendChild(shape); s.appendChild(mark);
        return s;
    }
    function link(url, text) {
        var a = el('a', '', text);
        a.href = /^https?:/i.test(url) ? url : '#';
        a.target = '_blank'; a.rel = 'noopener noreferrer';
        return a;
    }
    function since(epoch) {
        var s = Date.now() / 1000 - epoch;
        var age = s < 3600 ? Math.max(1, Math.floor(s / 60)) + 'm' : s < 172800 ? Math.floor(s / 3600) + 'h' : Math.floor(s / 86400) + 'd';
        return 'started ' + age + ' ago';
    }
    function headline(list, onlyOutages) {
        var count = { outage: 0, degraded: 0, unknown: 0 };
        list.forEach(function (p) { if (count[p.level] !== undefined) count[p.level]++; });
        var parts = [];
        if (count.outage) parts.push(count.outage + (count.outage === 1 ? ' provider' : ' providers') + ' with an outage');
        if (count.degraded && !onlyOutages) parts.push(count.degraded + ' degraded');
        if (!parts.length) parts.push(count.unknown === list.length ? 'No status available'
            : onlyOutages ? 'No major outages' : 'No known problems');
        if (count.unknown && count.unknown < list.length) parts.push(count.unknown + ' unknown');
        return parts.join(', ');
    }

    function mount(id, cfg) {
        var root = document.getElementById(id);
        if (!root) return;
        root.textContent = '';
        var head = el('div', 'cs-head', 'Loading\u2026'), warn = el('div', 'cs-warn'), grid = el('div', 'cs-grid'),
            list = el('div', 'cs-list'), foot = el('div', 'cs-foot');
        warn.style.display = 'none'; warn.setAttribute('role', 'alert');
        [head, warn, grid, list, foot].forEach(function (n) { root.appendChild(n); });
        var onlyOutages = cfg.show === 'outage';

        function draw(providers) {
            head.textContent = headline(providers, onlyOutages);
            grid.textContent = ''; list.textContent = '';
            var open = [];
            providers.forEach(function (p) {
                var tile = link(p.page, '');
                tile.className = 'cs-tile cs-level-' + p.level;
                tile.appendChild(icon(p.level));
                var text = el('div', '', p.name);
                text.appendChild(el('small', '', LABEL[p.level] + (p.stale ? ' (old data)' : '')));
                tile.appendChild(text);
                tile.title = p.name + ': ' + LABEL[p.level] + (p.error ? '. Feed: ' + p.error : '');
                grid.appendChild(tile);
                p.incidents.forEach(function (i) {
                    if (!onlyOutages || i.level === 'outage') open.push({ p: p, i: i });
                });
            });
            open.sort(function (a, b) { return RANK[b.i.level] - RANK[a.i.level] || (b.i.since || 0) - (a.i.since || 0); });
            open.forEach(function (o) {
                var item = el('div', 'cs-item'), body = el('div');
                item.appendChild(icon(o.i.level));
                body.appendChild(link(o.i.url, o.p.name + ': ' + o.i.title));
                var meta = [LABEL[o.i.level], o.i.scope, o.i.since ? since(o.i.since) : ''].filter(Boolean).join(' \u00B7 ');
                body.appendChild(el('div', '', meta));
                if (o.i.update) {
                    var update = el('div', 'cs-muted cs-update', o.i.update);
                    update.title = o.i.update;
                    body.appendChild(update);
                }
                item.appendChild(body); list.appendChild(item);
            });
            if (!open.length) {
                var unread = providers.filter(function (p) { return p.level === 'unknown'; }).length;
                list.appendChild(el('div', 'cs-item cs-muted',
                    (onlyOutages ? 'No major outages reported' : 'No open incidents reported')
                    + (unread ? ' by the feeds that could be read.' : '.')));
            }
        }

        function refresh() {
            return fetch(cfg.ajax, { credentials: 'same-origin' }).then(function (r) {
                return r.text().then(function (body) {
                    var json = null;
                    try { json = JSON.parse(body); } catch (e) { /* reported below */ }
                    if (!json) throw new Error('unexpected answer from Nagios XI (HTTP ' + r.status + '); your session may have ended');
                    if (!r.ok || json.error) throw new Error(json.error || 'HTTP ' + r.status);
                    draw(json.providers);
                    foot.textContent = 'Checked ' + new Date().toLocaleTimeString() + '. As reported by each provider.';
                    warn.style.display = 'none'; grid.classList.remove('cs-old'); list.classList.remove('cs-old');
                });
            }).catch(function (e) {
                // Old tiles must not pass for current ones.
                if (!grid.childNodes.length) head.textContent = 'No status available';
                warn.textContent = '\u26A0 Not updating: ' + e.message;
                warn.style.display = ''; grid.classList.add('cs-old'); list.classList.add('cs-old');
            });
        }
        refresh();

        // XI may replace or remove the dashlet; stop when this copy leaves the page.
        var timer = setInterval(function () {
            if (!document.body.contains(foot)) clearInterval(timer);
            else if (!document.hidden) refresh();
        }, REFRESH_MS);
    }

    window.CloudStatus = { mount: mount };
})();
