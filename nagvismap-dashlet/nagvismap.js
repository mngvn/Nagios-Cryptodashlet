/*
 * NagVis Map front end: fits the map to the dashlet and keeps it fitted.
 *
 * NagVis has a "fill" zoom of its own, but it is worked out once, when the page
 * loads, and ignores the background image. So the map is loaded at 100%, in a
 * frame large enough for all of it, and the frame is scaled to the dashlet.
 */
(function () {
    'use strict';
    if (window.NagVisMap) return;

    // Size of the map inside the frame; 'fluid' if it adapts by itself; null if not readable.
    function measure(frame) {
        var doc;
        try { doc = frame.contentDocument; } catch (e) { return null; }
        if (!doc || !doc.body) return null;
        var map = doc.getElementById('map');
        // World maps (and NagVis's own messages) use whatever room they get.
        if (!map || /leaflet-container/.test(map.className)) return 'fluid';
        var view = doc.defaultView, right = 0, bottom = 0;
        Array.prototype.forEach.call(map.querySelectorAll('*'), function (n) {
            // Pop-ups come and go and must not change the scale.
            if (n.closest('.hover, .context, [id$="-hover"], [id$="-context"]')) return;
            var r = n.getBoundingClientRect();
            if (!r.width || !r.height) return;
            right = Math.max(right, r.right + view.pageXOffset);
            bottom = Math.max(bottom, r.bottom + view.pageYOffset);
        });
        return right > 20 && bottom > 20 ? { w: Math.ceil(right) + 2, h: Math.ceil(bottom) + 2 } : 'fluid';
    }

    // The nearest ancestor with a height of its own: the box the user drags to resize.
    function resizable(box) {
        for (var n = box.parentElement; n && n !== document.body; n = n.parentElement) {
            if (/px$/.test(n.style.height)) return n;
        }
        return null;
    }

    function mount(id, cfg) {
        var box = document.getElementById(id);
        if (!box) return;
        var stage = box.querySelector('.nv-stage'), frame = stage.querySelector('iframe');
        var pick = box.querySelector('select'), note = box.querySelector('.nv-note');
        var host = resizable(box), size = null, applied = '';

        // height:100% has no effect if XI leaves a box in between without a height.
        function stretch() {
            if (!host) return;
            var h = host.getBoundingClientRect(), css = getComputedStyle(host);
            var room = Math.floor(h.bottom - box.getBoundingClientRect().top
                - parseFloat(css.paddingBottom) - parseFloat(css.borderBottomWidth));
            if (room > 60 && Math.abs(room - box.offsetHeight) > 1) box.style.height = room + 'px';
        }
        function fit() {
            stretch();
            var W = stage.clientWidth, H = stage.clientHeight;
            if (!cfg.fit || !W || !H) return;
            var s = frame.style, key = W + 'x' + H + ':' + (size && size.w ? size.w + 'x' + size.h : '');
            if (key === applied) return;
            applied = key;
            if (!size || !size.w) {
                s.width = '100%'; s.height = '100%'; s.transform = 'none';
                return;
            }
            var scale = Math.min(W / size.w, H / size.h);
            // Cover the whole dashlet, so that NagVis's pop-ups can use the room beside the map.
            s.width = W / scale + 'px'; s.height = H / scale + 'px';
            s.transform = 'scale(' + scale + ')';
        }
        function check() {
            if (cfg.fit) {
                var now = measure(frame);
                if (now !== null) size = now;
            }
            fit();
        }

        frame.addEventListener('load', function () {
            // NagVis on another host cannot be measured: its own one-time fill is the best left.
            if (cfg.fit && measure(frame) === null && frame.src.indexOf('zoom=100') > 0) {
                frame.src = frame.src.replace('zoom=100', 'zoom=fill');
                return;
            }
            check();
        });

        if (pick) {
            var show = function () {
                var url = pick.selectedIndex > 0 ? pick.options[pick.selectedIndex].getAttribute('data-url') : '';
                note.style.display = url ? 'none' : '';
                stage.style.visibility = url ? '' : 'hidden';
                size = null;
                frame.src = url || 'about:blank';
            };
            pick.onchange = function () {
                try { localStorage.setItem(id, pick.value); } catch (e) { /* storage blocked: lasts until reload */ }
                show();
            };
            try { pick.value = localStorage.getItem(id) || ''; } catch (e) { /* storage blocked */ }
            if (pick.selectedIndex < 0) pick.selectedIndex = 0;
            show();
        } else {
            frame.src = cfg.url;
        }

        var watcher = window.ResizeObserver ? new ResizeObserver(fit) : null;
        if (watcher) {
            watcher.observe(stage);
            if (host) watcher.observe(host);
        }
        // NagVis draws the map after its page has loaded, and changes it later too.
        var timer = setInterval(function () {
            if (document.body.contains(frame)) { check(); return; }
            clearInterval(timer);
            if (watcher) watcher.disconnect();
        }, 1000);
        fit();
    }

    window.NagVisMap = { mount: mount };
})();
