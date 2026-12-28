/* SINAR SOSRO WMS — pengatur animasi (tanpa pustaka, aman CSP, offline).
 *  1) Angka statistik: hitung naik (count-up) saat pertama tampil + transisi halus saat angka berubah.
 *  2) Grafik inline dashboard (garis saldo, donat, gauge): animasi saat masuk layar.
 *  3) Tombol tema terang/gelap dengan perpindahan warna serempak (kelas .theme-anim di motion.css).
 *  4) Cadangan transisi halaman untuk browser tanpa View Transitions lintas-dokumen.
 * Tidak menyentuh data, API, maupun logika aplikasi: hanya membaca teks yang sudah ada lalu menganimasikannya;
 * teks akhir SELALU dikembalikan persis seperti yang dikirim server.
 * Hormati prefers-reduced-motion. */
(function () {
  'use strict';
  var root = document.documentElement;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var easeOut = function (t) { return 1 - Math.pow(1 - t, 3); };                                      // easeOutCubic
  var easeIO = function (t) { return t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; };    // easeInOutCubic

  function whenVisible(el, cb) {
    if (!('IntersectionObserver' in window)) { cb(el); return; }
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) { if (e.isIntersecting) { io.unobserve(e.target); cb(e.target); } });
    }, { threshold: 0.2 });
    io.observe(el);
  }

  /* ---------- 1) angka: count-up + transisi saat berubah ---------- */
  var NUM = /(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d+))?/;   // format Indonesia: 1.234.567,5
  function parse(text) {
    var m = NUM.exec(text); if (!m) { return null; }
    return { pre: text.slice(0, m.index), post: text.slice(m.index + m[0].length),
             value: parseFloat(m[1].replace(/\./g, '') + (m[2] ? '.' + m[2] : '')), dec: m[2] ? m[2].length : 0 };
  }
  function fmt(v, dec) {
    var p = v.toFixed(dec).split('.');
    p[0] = p[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return p.join(',');
  }
  function textNodeOf(el) {
    for (var i = 0; i < el.childNodes.length; i++) {
      var n = el.childNodes[i];
      if (n.nodeType === 3 && NUM.test(n.data)) { return n; }
    }
    return null;
  }
  var COUNT_SEL = '.kpi-body strong,.stat-value,.dash-donut .dc strong,.gc strong,[data-count]';
  var states = typeof WeakMap === 'function' ? new WeakMap() : null;

  function tween(el, st, from, to, dec, pre, post, dur, delay, finalText) {
    var node = st.node, t0 = null, id;
    el.classList.add('m-counting');
    if (st.raf) { cancelAnimationFrame(st.raf); }
    function step(ts) {
      if (t0 === null) { t0 = ts; }
      var k = Math.min(1, Math.max(0, (ts - t0 - delay) / dur)), v = from + (to - from) * easeOut(k);
      if (k >= 1) { node.data = finalText; st.shown = finalText; st.cur = to; st.raf = 0; el.classList.remove('m-counting'); return; }
      st.cur = v; st.shown = pre + fmt(v, dec) + post; node.data = st.shown;
      st.raf = requestAnimationFrame(step);
    }
    st.raf = requestAnimationFrame(step);
  }
  function initCount(el, idx) {
    var node = textNodeOf(el); if (!node || !states) { return; }
    var p = parse(node.data); if (!p) { return; }
    var st = { node: node, shown: node.data, cur: 0, raf: 0, ready: false };
    states.set(el, st);
    var finalText = node.data;
    if (p.value === 0) { st.ready = true; st.cur = 0; return; }   // nol: tidak ada yang perlu dihitung
    node.data = p.pre + fmt(0, p.dec) + p.post; st.shown = node.data;
    whenVisible(el, function () {
      tween(el, st, 0, p.value, p.dec, p.pre, p.post, 950, 260 + Math.min(idx, 8) * 70, finalText);
      setTimeout(function () { st.ready = true; }, 1400 + Math.min(idx, 8) * 70);
    });
    if (!('IntersectionObserver' in window)) { st.ready = true; }
  }
  // Perubahan angka setelah tampil (mis. pembaruan data): tween dari nilai lama ke baru.
  var mo = 'MutationObserver' in window ? new MutationObserver(function (list) {
    var seen = [];
    list.forEach(function (m) {
      var el = m.target.nodeType === 3 ? m.target.parentNode : m.target;
      while (el && el !== document.body && !(el.matches && el.matches(COUNT_SEL))) { el = el.parentNode; }
      if (el && el !== document.body && seen.indexOf(el) < 0) { seen.push(el); }
    });
    seen.forEach(function (el) {
      var st = states.get(el); if (!st || !st.ready) { return; }
      var node = textNodeOf(el); if (!node) { return; }
      if (node === st.node && node.data === st.shown) { return; }   // tulisan kita sendiri
      var p = parse(node.data); if (!p) { st.node = node; st.shown = node.data; return; }
      var finalText = node.data, from = st.cur;
      st.node = node;
      if (reduce || from === p.value) { st.shown = finalText; st.cur = p.value; return; }
      tween(el, st, from, p.value, p.dec, p.pre, p.post, 650, 0, finalText);
    });
  }) : null;

  /* ---------- 2) grafik inline dashboard ---------- */
  function initInlineCharts() {
    $$('.dash-line').forEach(function (svg) {
      var ln = svg.querySelector('.ln'); if (ln) { ln.setAttribute('pathLength', '1'); }
      $$('.dt', svg).forEach(function (d, i) { d.style.setProperty('--d', i); });
      svg.classList.add('m-wait');
      whenVisible(svg, function () { svg.classList.remove('m-wait'); svg.classList.add('m-go'); });
    });
    $$('.dash-donut').forEach(function (box) {
      $$('circle', box).forEach(function (c, i) { c.style.setProperty('--d', i); });
      box.classList.add('m-wait');
      whenVisible(box, function () { box.classList.remove('m-wait'); box.classList.add('m-go'); });
    });
    $$('.gw').forEach(function (box) {
      var fg = box.querySelector('.gfg'); if (!fg) { return; }
      fg.setAttribute('pathLength', '1');
      box.classList.add('m-wait');
      whenVisible(box, function () { box.classList.remove('m-wait'); box.classList.add('m-go'); });
    });
  }

  if (!reduce) {
    $$(COUNT_SEL).forEach(initCount);
    if (mo) { $$(COUNT_SEL).forEach(function (el) { mo.observe(el, { childList: true, characterData: true, subtree: true }); }); }
    initInlineCharts();
  }

  /* ---------- 3) tema terang / gelap ---------- */
  var KEY = 'ss-theme', btn = document.getElementById('themeToggle'), tmr = null;
  function current() { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }
  function sync() { if (btn) { btn.setAttribute('aria-pressed', current() === 'dark' ? 'true' : 'false'); btn.setAttribute('aria-label', current() === 'dark' ? 'Beralih ke mode terang' : 'Beralih ke mode gelap'); } }
  function setTheme(t) {
    if (!reduce) {   // semua warna berubah serempak dengan durasi + kurva yang sama
      root.classList.add('theme-anim'); clearTimeout(tmr);
      tmr = setTimeout(function () { root.classList.remove('theme-anim'); }, 650);
    }
    if (t === 'dark') { root.setAttribute('data-theme', 'dark'); } else { root.removeAttribute('data-theme'); }
    try { localStorage.setItem(KEY, t); } catch (e) {}
    sync();
  }
  if (btn) { btn.addEventListener('click', function () { setTheme(current() === 'dark' ? 'light' : 'dark'); }); sync(); }

  /* ---------- 4) cadangan transisi halaman (browser tanpa View Transitions lintas-dokumen) ---------- */
  var hasVT = !!window.CSSViewTransitionRule;
  if (!hasVT && !reduce) {
    var skip = /(^|\/)(export|download|print|logout)\b|[?&](download|template|print)=/i;
    document.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
      var a = e.target.closest ? e.target.closest('a[href]') : null; if (!a) { return; }
      var h = a.getAttribute('href') || '';
      if ((a.target && a.target !== '_self') || a.hasAttribute('download') || a.hasAttribute('data-no-loading') || a.hasAttribute('data-download') ||
          h.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(h) || a.origin !== window.location.origin || skip.test(a.href)) { return; }
      if (a.pathname === window.location.pathname && a.search === window.location.search) { return; }
      e.preventDefault();
      var c = document.querySelector('.content');
      if (c) { c.style.transition = 'opacity .16s cubic-bezier(.645,.045,.355,1), transform .16s cubic-bezier(.645,.045,.355,1)'; c.style.opacity = '0'; c.style.transform = 'translate3d(0,-6px,0)'; }
      setTimeout(function () { window.location.href = a.href; }, 150);
    });
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) { var c = document.querySelector('.content'); if (c) { c.style.opacity = ''; c.style.transform = ''; c.style.transition = ''; } }
    });
  }

  window.SSMotion = { easeOut: easeOut, easeInOut: easeIO, whenVisible: whenVisible, reduce: reduce };
})();
