/* Loaded only while Settings > General > "Allow inspect" is off. A deterrent for casual users, not a security boundary. */
(function () {
    'use strict';
    var stop = function (e) { e.preventDefault(); e.stopPropagation(); return false; };

    document.addEventListener('contextmenu', stop, true);
    document.addEventListener('keydown', function (e) {
        var k = (e.key || '').toLowerCase();
        var mod = e.ctrlKey || e.metaKey;
        if (e.key === 'F12'
            || (mod && e.shiftKey && (k === 'i' || k === 'j' || k === 'c' || k === 'k'))
            || (mod && (k === 'u' || k === 's'))
            || (e.metaKey && e.altKey && (k === 'i' || k === 'j' || k === 'c' || k === 'u'))) {
            stop(e);
        }
    }, true);

    // DevTools open: hide the whole page behind a shield and empty the app so no data stays in the DOM.
    var blocked = false, shield = null, saved = null;
    function root() { return document.getElementById('app'); }
    function show() {
        if (blocked) return;
        blocked = true;
        var r = root();
        if (r) { saved = r.innerHTML; r.style.display = 'none'; }
        shield = document.createElement('div');
        shield.setAttribute('style', 'position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;background:#0f172a;color:#e2e8f0;font:600 16px system-ui,sans-serif;text-align:center;padding:2rem');
        shield.textContent = 'Developer tools are disabled. Close them to continue.';
        (document.body || document.documentElement).appendChild(shield);
    }
    function hide() {
        if (!blocked) return;
        // The app was hidden, not emptied (Vue owns its DOM), so a reload is the clean way back.
        location.reload();
    }

    // 1) docked DevTools shrinks the viewport; 2) a console that is open formats logged objects (getter runs);
    // 3) the debugger statement pauses only while DevTools is open.
    var consoleOpen = false;
    var probe = new Image();
    Object.defineProperty(probe, 'id', { get: function () { consoleOpen = true; return ''; } });
    function check() {
        consoleOpen = false;
        try { console.debug(probe); } catch (e) { /* console may be missing */ }
        var gap = Math.max(window.outerWidth - window.innerWidth, window.outerHeight - window.innerHeight) > 160;
        var t = performance.now();
        (function () { debugger; })();
        var paused = performance.now() - t > 100;
        if (gap || consoleOpen || paused) show(); else hide();
    }
    setInterval(check, 700);
    window.addEventListener('resize', check);
    check();
})();
