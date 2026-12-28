/* SINAR SOSRO WMS — perangkat halaman (eksternal, patuh CSP script-src 'self').
 * Sebelumnya skrip ini inline di halaman sehingga DIBLOKIR browser dan pencarian QR tidak pernah berjalan. */
(function () {
  'use strict';
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function flash(el) { if (!el) { return; } el.style.outline = '2px solid #d2181e'; window.setTimeout(function () { el.style.outline = ''; }, 2200); }

  // 1) Scan berhasil di server: fokus ke kolom jumlah pada baris wadah yang dipindai.
  var picked = $('tr.row-picked input[name$="[qty]"]');
  if (picked) { picked.focus(); try { picked.scrollIntoView({ block: 'center' }); } catch (e) {} }

  // 2) Repacking: saring daftar saldo sumber berdasarkan kode bahan / nama / QR pallet.
  (function () {
    var q = $('#repacking-source-search'), s = $('#repacking-source-balance'), status = $('#repacking-source-search-status');
    if (!q || !s) { return; }
    var placeholder = s.options.length ? s.options[0].text : '— pilih saldo sumber —';
    var opts = Array.prototype.slice.call(s.options).filter(function (o) { return o.value !== ''; }).map(function (o) { return { value: o.value, text: o.text }; });
    function run(auto) {
      var raw = q.value.trim(), term = raw.toLocaleLowerCase(), prev = s.value;
      var matches = opts.filter(function (o) { return o.text.toLocaleLowerCase().indexOf(term) !== -1; });
      var exact = opts.filter(function (o) { return o.text.toLocaleLowerCase().indexOf('qr: ' + term) !== -1; });
      s.innerHTML = '';
      var f = document.createElement('option'); f.value = ''; f.textContent = placeholder; s.appendChild(f);
      matches.forEach(function (o) { var n = document.createElement('option'); n.value = o.value; n.textContent = o.text; s.appendChild(n); });
      if (auto && raw && exact.length === 1) { s.value = exact[0].value; }
      else if (auto && raw && matches.length === 1) { s.value = matches[0].value; }
      else if (matches.some(function (o) { return o.value === prev; })) { s.value = prev; }
      if (status) { status.textContent = raw ? (matches.length + ' saldo cocok. ' + (s.value ? 'Sumber terpilih.' : 'Pilih sumber yang benar dari daftar.')) : 'Ketik kode bahan, nama, supplier, gudang, atau QR/pallet untuk mencari.'; }
    }
    q.addEventListener('input', function () { run(true); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); if (s.options.length === 2) { s.selectedIndex = 1; } s.focus(); } });
    run(false);
  })();

  // 5) Label wadah: ukuran label + kertas. Banyak label per halaman, lanjut ke halaman berikutnya bila tidak muat.
  (function () {
    var size = $('#labelSize'), paper = $('#labelPaper'), rule = $('#labelPrintRule'), sheet = $('#labelSheet'), fit = $('#labelFit');
    if (!size || !paper || !rule || !sheet) { return; }
    var PAPERS = {
      A4: [210, 297, 'A4 portrait'], A4L: [297, 210, 'A4 landscape'],
      A3: [297, 420, 'A3 portrait'], A3L: [420, 297, 'A3 landscape'],
      A5: [148, 210, 'A5 portrait'], A5L: [210, 148, 'A5 landscape'],
      F4: [215, 330, '215mm 330mm'], Letter: [216, 279, 'Letter portrait'], Legal: [216, 356, 'Legal portrait']
    };
    var MARGIN = 8, GAP = 3;
    function apply() {
      var d = size.value.split('x'), w = +d[0], h = +d[1], p = paper.value;
      sheet.style.setProperty('--lw', w + 'mm'); sheet.style.setProperty('--lh', h + 'mm');
      sheet.classList.toggle('mode-roll', p === 'roll');
      var n = $$('.unit-label', sheet).length;
      if (p === 'roll') {
        rule.textContent = '@page{size:' + w + 'mm ' + h + 'mm;margin:0}';
        if (fit) { fit.textContent = n + ' label = ' + n + ' halaman (1 label per halaman).'; }
        return;
      }
      var pp = PAPERS[p] || PAPERS.A4;
      rule.textContent = '@page{size:' + pp[2] + ';margin:' + MARGIN + 'mm}';
      var cols = Math.max(1, Math.floor((pp[0] - 2 * MARGIN + GAP) / (w + GAP))), rows = Math.max(1, Math.floor((pp[1] - 2 * MARGIN + GAP) / (h + GAP)));
      var per = cols * rows;
      if (fit) { fit.textContent = per + ' label per halaman (' + cols + ' × ' + rows + '); ' + n + ' label = ' + Math.ceil(n / per) + ' halaman.'; }
    }
    size.addEventListener('change', apply); paper.addEventListener('change', apply); apply();
  })();

  // 7) Laporan: pilihan ukuran kertas & orientasi untuk cetak/PDF (A3, A4, A5, F4, Letter, Legal). Diingat di browser.
  (function () {
    var sheet = $('.rpt-sheet, .rpt-paper'), btn = $('[data-print]');
    if (!sheet || !btn || $('#labelSheet')) { return; }
    var PAPERS = { A4: ['A4', 'A4'], A3: ['A3', 'A3'], A5: ['A5', 'A5'], F4: ['F4 / Folio (215 × 330 mm)', '215mm 330mm'], Letter: ['Letter', 'Letter'], Legal: ['Legal', 'Legal'] };
    var ORI = { auto: 'Otomatis (sesuai laporan)', portrait: 'Tegak (portrait)', landscape: 'Mendatar (landscape)' };
    var co = $('.rpt-company strong'), company = co ? co.textContent : 'PT. SINAR SOSRO GUNUNG SLAMAT';
    var st = document.createElement('style'); st.id = 'rptPageRule'; document.head.appendChild(st);
    function opts(o, cur) { return Object.keys(o).map(function (k) { var v = o[k]; return '<option value="' + k + '"' + (k === cur ? ' selected' : '') + '>' + (Array.isArray(v) ? v[0] : v) + '</option>'; }).join(''); }
    var saved = {}; try { saved = JSON.parse(localStorage.getItem('rptPaper') || '{}'); } catch (e) {}
    var cur = { paper: PAPERS[saved.paper] ? saved.paper : 'A4', ori: ORI[saved.ori] ? saved.ori : 'auto' };
    var wrap = document.createElement('span'); wrap.className = 'rpt-paper-picker no-print';
    wrap.style.cssText = 'display:inline-flex;gap:8px;align-items:center;flex-wrap:wrap;margin-right:8px';
    wrap.innerHTML = '<label style="display:inline-flex;gap:4px;align-items:center;font-weight:600;font-size:.85rem">Kertas <select id="rptPaper" style="width:auto">' + opts(PAPERS, cur.paper) + '</select></label>'
      + '<label style="display:inline-flex;gap:4px;align-items:center;font-weight:600;font-size:.85rem">Orientasi <select id="rptOri" style="width:auto">' + opts(ORI, cur.ori) + '</select></label>';
    btn.parentNode.insertBefore(wrap, btn);
    function rule(name, size, ori, margin) {
      var f = 'font:7.5pt "Segoe UI",Arial,sans-serif;color:#555';
      return '@page ' + name + '{size:' + size + ' ' + ori + ';margin:' + margin + ';@bottom-left{content:"' + company + ' · Sinar Sosro WMS — dokumen dihasilkan sistem";' + f + '}@bottom-right{content:"Halaman " counter(page) " / " counter(pages);' + f + '}}';
    }
    function apply() {
      var size = PAPERS[cur.paper][1];
      var op = cur.ori === 'auto' ? 'portrait' : cur.ori, ol = cur.ori === 'auto' ? 'landscape' : cur.ori;
      st.textContent = rule('rpt-portrait', size, op, '12mm 11mm 15mm') + rule('rpt-landscape', size, ol, '10mm 10mm 14mm');
      try { localStorage.setItem('rptPaper', JSON.stringify(cur)); } catch (e) {}
    }
    $('#rptPaper').addEventListener('change', function () { cur.paper = this.value; apply(); });
    $('#rptOri').addEventListener('change', function () { cur.ori = this.value; apply(); });
    apply();
  })();

  // 6) Login: indikator loading pada tombol.
  var lc = $('.login-card'), lb = $('#loginBtn');
  if (lc && lb) { lc.addEventListener('submit', function () { lb.classList.add('loading'); lb.textContent = 'Memproses'; }); }
})();
