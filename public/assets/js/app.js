/* SINAR SOSRO WMS — JS lokal tanpa dependensi. Tidak ada inline script (CSP script-src 'self'). */
(function () {
  'use strict';
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };

  // Sidebar (tablet/ponsel)
  var sb = $('#sidebar'), bd = $('#sidebarBackdrop'), tg = $('#menuToggle');
  function toggleSidebar(open) {
    if (!sb) return;
    sb.classList.toggle('open', open);
    if (bd) bd.classList.toggle('show', open);
  }
  if (tg) tg.addEventListener('click', function () { toggleSidebar(!sb.classList.contains('open')); });
  if (bd) bd.addEventListener('click', function () { toggleSidebar(false); });

  // Pilihan yang langsung memproses saat diubah (tanpa inline script karena CSP):
  //  data-autosubmit            -> kirim form pemiliknya
  //  data-nav-param="nama"      -> buka halaman ini dengan ?nama=<nilai pilihan> (+ data-nav-extra='{"k":"v"}')
  $$('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { if (el.form) { el.form.submit(); } });
  });
  $$('[data-nav-param]').forEach(function (el) {
    el.addEventListener('change', function () {
      var u = new URL(window.location.href), extra = {};
      try { extra = JSON.parse(el.getAttribute('data-nav-extra') || '{}'); } catch (e) {}
      Object.keys(extra).forEach(function (k) { u.searchParams.set(k, extra[k]); });
      u.searchParams.set(el.getAttribute('data-nav-param'), el.value);
      window.location.href = u.toString();
    });
  });

  // Dropdown topbar (aksi cepat, notifikasi, profil): klik membuka/menutup; klik di luar atau Esc menutup. Tombol "/" memfokuskan pencarian.
  function closeDd(except) {
    $$('.dd-menu').forEach(function (m) { if (m !== except && !m.hidden) { m.hidden = true; var b = m.parentNode.querySelector('[data-dd]'); if (b) { b.setAttribute('aria-expanded', 'false'); } } });
  }
  $$('[data-dd]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      var menu = btn.parentNode.querySelector('.dd-menu'); if (!menu) { return; }
      var open = menu.hidden; closeDd(menu); menu.hidden = !open; btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  });
  document.addEventListener('click', function (e) { if (!e.target.closest || !e.target.closest('.dd')) { closeDd(null); } });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeDd(null); }
    if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test((document.activeElement || {}).tagName || '') && !e.ctrlKey && !e.metaKey) {
      var q = $('.tb-search input'); if (q) { e.preventDefault(); q.focus(); }
    }
  });

  // Tampilkan/sembunyikan password
  $$('[data-toggle-password]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var inp = document.getElementById(btn.getAttribute('data-toggle-password'));
      if (!inp) return;
      var show = inp.type === 'password';
      inp.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Sembunyi' : 'Lihat';
    });
  });

  // Jam server (berjalan dari timestamp server, zona waktu pabrik Asia/Jakarta)
  var clock = $('[data-clock]');
  if (clock) {
    var base = parseInt(clock.getAttribute('data-server-ts'), 10) * 1000, t0 = Date.now();
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var tick = function () {
      var d = new Date(base + (Date.now() - t0) + 7 * 3600 * 1000); // UTC+7
      clock.textContent = pad(d.getUTCHours()) + '.' + pad(d.getUTCMinutes()) + '.' + pad(d.getUTCSeconds());
    };
    tick(); setInterval(tick, 1000);
  }

  // Konfirmasi: <form data-confirm="Pesan"> atau <button data-confirm="Pesan" form=...>
  var modal = $('#confirmModal'), pending = null, pendingSubmitter = null;
  function closeModal() { if (modal) modal.hidden = true; pending = null; pendingSubmitter = null; }
  if (modal) {
    $('#confirmNo').addEventListener('click', closeModal);
    modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
    $('#confirmYes').addEventListener('click', function () {
      var f = pending, sub = pendingSubmitter; closeModal();
      if (!f) { return; }
      f.setAttribute('data-confirmed', '1');
      if (f.requestSubmit) { f.requestSubmit(sub || undefined); }   // membawa name/value tombol pengirim
      else { showLoading(); f.submit(); }
    });
  }

  // Tombol cetak generik: <button data-print>
  $$('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });

  // Loading + cegah klik ganda pada semua form POST
  function showLoading() { var o = $('#loadingOverlay'); if (o) o.hidden = false; }
  $$('form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      var msg = form.getAttribute('data-confirm');
      if (msg && !form.getAttribute('data-confirmed') && modal) {
        e.preventDefault();
        $('#confirmText').textContent = msg;
        pending = form; pendingSubmitter = e.submitter || null; modal.hidden = false;
        return;
      }
      if (form.method && form.method.toLowerCase() === 'post') {
        if (form.getAttribute('data-submitting')) { e.preventDefault(); return; }
        form.setAttribute('data-submitting', '1');
        showLoading();
        // Tombol yang dinonaktifkan TIDAK ikut terkirim: nonaktifkan setelah data form selesai dibentuk.
        setTimeout(function () { $$('button[type=submit]', form).forEach(function (b) { b.disabled = true; }); }, 0);
      }
    });
  });
  // Tombol Back/BFCache: pulihkan state
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) {
      var o = $('#loadingOverlay'); if (o) o.hidden = true;
      $$('form[data-submitting]').forEach(function (f) { f.removeAttribute('data-submitting'); f.removeAttribute('data-confirmed'); $$('button[type=submit]', f).forEach(function (b) { b.disabled = false; }); });
    }
  });
})();

// Sidebar: ingat posisi gulir menu agar tidak kembali ke atas setiap pindah halaman.
(function () {
  'use strict';
  var nav = document.querySelector('.sidebar .nav'); if (!nav) { return; }
  var KEY = 'sidebarScroll';
  function save() { try { sessionStorage.setItem(KEY, String(nav.scrollTop)); } catch (e) {} }
  var saved = null; try { saved = sessionStorage.getItem(KEY); } catch (e) {}
  if (saved !== null && !isNaN(+saved)) { nav.scrollTop = +saved; }
  else { var a = nav.querySelector('.nav-item.active'); if (a) { nav.scrollTop = Math.max(0, a.offsetTop - nav.clientHeight / 2); } }
  // Pastikan menu aktif terlihat (mis. setelah pindah ke menu yang posisinya di luar area tampak).
  var act = nav.querySelector('.nav-item.active');
  if (act && (act.offsetTop < nav.scrollTop || act.offsetTop + act.offsetHeight > nav.scrollTop + nav.clientHeight)) { nav.scrollTop = Math.max(0, act.offsetTop - nav.clientHeight / 2); }
  nav.addEventListener('scroll', save, { passive: true });
  nav.addEventListener('click', save);
  window.addEventListener('pagehide', save);
})();
