/* PATADOCS reader: renders a purchased PDF with PDF.js — pages are drawn only when they scroll into view. */
(function () {
    'use strict';
    var box = document.getElementById('readerDoc');
    if (!box || !window.pdfjsLib) { return; }
    var lib = window.pdfjsLib;
    lib.GlobalWorkerOptions.workerSrc = box.getAttribute('data-worker');
    var count = document.getElementById('rdCount'), zoomEl = document.getElementById('rdZoom'), loading = document.getElementById('rdLoading');
    var pdf = null, scale = 0, pages = [], current = 1, ratio = Math.min(window.devicePixelRatio || 1, 2);

    function fitScale(page) {
        var w = Math.max(280, box.clientWidth - 16);
        return w / page.getViewport({ scale: 1 }).width;
    }
    function render(p) {
        if (p.done || p.busy) { return; }
        p.busy = true;
        pdf.getPage(p.n).then(function (page) {
            var vp = page.getViewport({ scale: scale }), c = p.canvas;
            c.width = Math.floor(vp.width * ratio); c.height = Math.floor(vp.height * ratio);
            c.style.width = Math.floor(vp.width) + 'px'; c.style.height = Math.floor(vp.height) + 'px';
            return page.render({ canvasContext: c.getContext('2d'), viewport: vp, transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null }).promise;
        }).then(function () { p.done = true; p.busy = false; }, function () { p.busy = false; });
    }
    var io = 'IntersectionObserver' in window ? new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            var p = pages[+en.target.getAttribute('data-n') - 1];
            if (en.isIntersecting) { render(p); }
        });
    }, { rootMargin: '600px 0px' }) : null;
    // The current page = the last page whose top has passed the middle of the screen
    var st; window.addEventListener('scroll', function () {
        if (st || !pdf) { return; }
        st = setTimeout(function () {
            st = null; var mid = window.innerHeight / 2, n = 1;
            for (var i = 0; i < pages.length; i++) { if (pages[i].canvas.getBoundingClientRect().top <= mid) { n = pages[i].n; } else { break; } }
            current = n; count.textContent = n + ' / ' + pdf.numPages;
        }, 120);
    }, { passive: true });

    function layout(keepPage) {
        pdf.getPage(1).then(function (first) {
            var base = first.getViewport({ scale: 1 });
            pages.forEach(function (p) {
                p.done = false;
                var w = Math.floor(base.width * scale), h = Math.floor(base.height * scale);
                p.canvas.style.width = w + 'px'; p.canvas.style.height = h + 'px'; p.canvas.width = 1; p.canvas.height = 1;
            });
            zoomEl.textContent = Math.round(scale / fitScale(first) * 100) + '%';
            if (keepPage) { goTo(keepPage); }
            pages.forEach(function (p) { var r = p.canvas.getBoundingClientRect(); if (r.bottom > -600 && r.top < window.innerHeight + 600) { render(p); } });
        });
    }
    function goTo(n) {
        n = Math.max(1, Math.min(pdf.numPages, n));
        pages[n - 1].canvas.scrollIntoView({ behavior: 'smooth', block: 'start' });
        current = n; count.textContent = n + ' / ' + pdf.numPages;
    }

    lib.getDocument({ url: box.getAttribute('data-src'), withCredentials: true, disableRange: true, disableStream: true, disableAutoFetch: true }).promise.then(function (doc) {
        pdf = doc;
        if (loading) { loading.remove(); }
        count.textContent = '1 / ' + doc.numPages;
        return doc.getPage(1).then(function (first) {
            scale = fitScale(first);
            for (var i = 1; i <= doc.numPages; i++) {
                var c = document.createElement('canvas'); c.className = 'reader-page'; c.setAttribute('data-n', i); c.setAttribute('aria-label', 'Page ' + i);
                box.appendChild(c); pages.push({ n: i, canvas: c, done: false, busy: false });
                if (io) { io.observe(c); }
            }
            layout(0);
            if (!io) { pages.forEach(render); }
        });
    }).catch(function (err) {
        box.innerHTML = '<div class="alert alert-error">We could not open this document in the reader (' + String(err && err.message || err).replace(/</g, '&lt;') + '). Please use <strong>Download</strong> instead — it works as many times as you need.</div>';
    });

    document.getElementById('rdPrev').addEventListener('click', function () { if (pdf) { goTo(current - 1); } });
    document.getElementById('rdNext').addEventListener('click', function () { if (pdf) { goTo(current + 1); } });
    document.getElementById('rdIn').addEventListener('click', function () { if (pdf) { scale = Math.min(scale * 1.25, 6); layout(current); } });
    document.getElementById('rdOut').addEventListener('click', function () { if (pdf) { scale = Math.max(scale / 1.25, 0.3); layout(current); } });
    document.addEventListener('keydown', function (e) {
        if (!pdf || e.target.closest('input,textarea')) { return; }
        if (e.key === 'ArrowRight' || e.key === 'PageDown') { goTo(current + 1); e.preventDefault(); }
        if (e.key === 'ArrowLeft' || e.key === 'PageUp') { goTo(current - 1); e.preventDefault(); }
    });
    var rt; window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { if (pdf && pages.length) { pdf.getPage(1).then(function (f) { scale = fitScale(f); layout(current); }); } }, 200); });
})();
