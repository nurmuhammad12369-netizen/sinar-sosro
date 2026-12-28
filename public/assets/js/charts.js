/* SINAR SOSRO WMS — grafik SVG lokal (tanpa dependensi, aman offline, tanpa inline script/CSP).
 * Tampilan: garis halus dengan area gradien, batang membulat, donat dengan total di tengah, grid tipis.
 * Garis : <div class="chart" data-chart='{"unit":"°C","series":[{"name":"G2-01","color":"#d2181e","points":[[epochDetik,nilai],...]}],"lines":[{"label":"Maks 30","value":30,"color":"#b91c1c"}]}'></div>
 * Batang: {"type":"bar","unit","stacked"?,"categories":[...],"series":[{"name","color","values":[...]}]}
 * Donat : {"type":"donut","unit","slices":[{"label","value","color"}]}
 * Setiap alat = satu seri terpisah (pengukuran berbeda tidak disatukan). Tanpa data -> pesan "belum ada data", tidak ada data buatan. */
(function () {
  'use strict';
  var NS = 'http://www.w3.org/2000/svg', MON = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'], uid = 0;
  function mk(tag, attrs, parent) {
    var e = document.createElementNS(NS, tag), k;
    for (k in attrs) { if (Object.prototype.hasOwnProperty.call(attrs, k)) { e.setAttribute(k, attrs[k]); } }
    if (parent) { parent.appendChild(e); }
    return e;
  }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  // Waktu ditampilkan dalam WIB (UTC+7), konsisten dengan server pabrik.
  function wib(sec) { return new Date(sec * 1000 + 7 * 3600 * 1000); }
  function fmtDay(sec) { var d = wib(sec); return d.getUTCDate() + ' ' + MON[d.getUTCMonth()]; }
  function fmtFull(sec) { var d = wib(sec); return d.getUTCDate() + ' ' + MON[d.getUTCMonth()] + ' ' + d.getUTCFullYear() + ' ' + pad(d.getUTCHours()) + '.' + pad(d.getUTCMinutes()); }
  function num(v) {   // format Indonesia: 1.234.567,5
    var r = Math.round(v * 100) / 100, neg = r < 0, p = String(Math.abs(r)).split('.');
    return (neg ? '-' : '') + p[0].replace(/\B(?=(\d{3})+(?!\d))/g, '.') + (p[1] ? ',' + p[1] : '');
  }
  function compact(v) {   // 12580000 -> "12,58 jt", 18100 -> "18,1 rb"
    var a = Math.abs(v), t = function (x, d) { return num(Math.round(x * Math.pow(10, d)) / Math.pow(10, d)); };
    if (a >= 1e6) { return t(v / 1e6, 2) + ' jt'; }
    if (a >= 1e3) { return t(v / 1e3, 1) + ' rb'; }
    return num(v);
  }
  function niceStep(range, n) {
    var raw = range / n, p = Math.pow(10, Math.floor(Math.log(raw) / Math.LN10)), f = raw / p;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * p;
  }
  function empty(box, msg) { box.innerHTML = ''; var d = document.createElement('div'); d.className = 'empty'; d.textContent = msg; box.appendChild(d); }
  function gradient(svg, id, color, top, bottom) {
    var g = mk('linearGradient', { id: id, x1: 0, y1: 0, x2: 0, y2: 1 }, svg.querySelector('defs') || mk('defs', {}, svg));
    mk('stop', { offset: '0', 'stop-color': color, 'stop-opacity': top }, g); mk('stop', { offset: '1', 'stop-color': color, 'stop-opacity': bottom }, g);
  }
  /* Kurva halus monoton (Fritsch–Carlson): tidak melewati nilai data (tidak ada "overshoot"). pts = [[x,y],...] */
  function smooth(pts) {
    var n = pts.length, d = 'M' + pts[0][0].toFixed(1) + ' ' + pts[0][1].toFixed(1), i;
    if (n < 3) { for (i = 1; i < n; i++) { d += 'L' + pts[i][0].toFixed(1) + ' ' + pts[i][1].toFixed(1); } return d; }
    var dx = [], m = [], t = [];
    for (i = 0; i < n - 1; i++) { dx[i] = pts[i + 1][0] - pts[i][0]; m[i] = dx[i] ? (pts[i + 1][1] - pts[i][1]) / dx[i] : 0; }
    t[0] = m[0]; t[n - 1] = m[n - 2];
    for (i = 1; i < n - 1; i++) { t[i] = (m[i - 1] * m[i] <= 0) ? 0 : (m[i - 1] + m[i]) / 2; }
    for (i = 0; i < n - 1; i++) {
      if (m[i] === 0) { t[i] = 0; t[i + 1] = 0; continue; }
      var a = t[i] / m[i], b = t[i + 1] / m[i], s = a * a + b * b;
      if (s > 9) { var tau = 3 / Math.sqrt(s); t[i] = tau * a * m[i]; t[i + 1] = tau * b * m[i]; }
    }
    for (i = 0; i < n - 1; i++) {
      d += 'C' + (pts[i][0] + dx[i] / 3).toFixed(1) + ' ' + (pts[i][1] + t[i] * dx[i] / 3).toFixed(1) + ' ' + (pts[i + 1][0] - dx[i] / 3).toFixed(1) + ' ' + (pts[i + 1][1] - t[i + 1] * dx[i] / 3).toFixed(1) + ' ' + pts[i + 1][0].toFixed(1) + ' ' + pts[i + 1][1].toFixed(1);
    }
    return d;
  }
  function legend(box, items, cls) {
    var lg = document.createElement('div'); lg.className = 'chart-legend' + (cls ? ' ' + cls : '');
    items.forEach(function (s) { var it = document.createElement('span'), sw = document.createElement('i'); sw.style.background = s.color; it.appendChild(sw); it.appendChild(document.createTextNode(' ' + s.text)); lg.appendChild(it); });
    return lg;
  }

  function renderLine(box, cfg) {
    var series = (cfg.series || []).filter(function (s) { return s.points && s.points.length; }), unit = cfg.unit || '';
    if (!series.length) { return empty(box, cfg.empty || 'Belum ada data pada rentang ini.'); }
    var W = 860, H = 320, L = 62, R = (cfg.lines && cfg.lines.length) ? 104 : 20, T = 26, B = 34, pw = W - L - R, ph = H - T - B;
    var xs = [], ys = [], i;
    series.forEach(function (s) { s.points.forEach(function (p) { xs.push(p[0]); ys.push(p[1]); }); });
    (cfg.lines || []).forEach(function (l) { ys.push(l.value); });
    var x0 = Math.min.apply(null, xs), x1 = Math.max.apply(null, xs); if (x1 === x0) { x0 -= 1800; x1 += 1800; }
    var y0 = Math.min.apply(null, ys), y1 = Math.max.apply(null, ys), step = niceStep((y1 - y0) || 1, 5);
    y0 = Math.floor(y0 / step) * step - (y0 === y1 ? step : 0); y1 = Math.ceil(y1 / step) * step + (y0 === y1 ? step : 0);
    if (typeof cfg.yMin === 'number') { y0 = Math.min(y0, cfg.yMin); }
    var X = function (t) { return L + (t - x0) / (x1 - x0) * pw; }, Y = function (v) { return T + (1 - (v - y0) / (y1 - y0)) * ph; };
    box.innerHTML = '';
    var svg = mk('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': cfg.title || 'Grafik', 'class': 'chart-svg' }, box);
    for (var v = y0; v <= y1 + step / 2; v += step) {   // sumbu Y + garis bantu tipis
      mk('line', { x1: L, x2: W - R, y1: Y(v), y2: Y(v), stroke: '#eceef2', 'stroke-width': 1 }, svg);
      mk('text', { x: L - 8, y: Y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#4b5563' }, svg).textContent = compact(v);
    }
    if (unit) { mk('text', { x: 4, y: 12, 'font-size': 11, fill: '#6b7280' }, svg).textContent = unit; }
    var nt = Math.min(6, Math.max(2, Math.floor(pw / 120)));   // sumbu X
    for (i = 0; i <= nt; i++) {
      var t = x0 + (x1 - x0) * i / nt, xt = mk('text', { x: X(t), y: H - 12, 'text-anchor': i === 0 ? 'start' : i === nt ? 'end' : 'middle', 'font-size': 11, fill: '#4b5563' }, svg);
      xt.textContent = (x1 - x0) > 2 * 86400 ? fmtDay(t) : fmtFull(t).split(' ').slice(0, 2).join(' ') + ' ' + fmtFull(t).split(' ')[3];
    }
    (cfg.lines || []).forEach(function (l) {   // garis standar (batas waspada / maksimum)
      var y = Y(l.value), c = l.color || '#b91c1c';
      mk('line', { x1: L, x2: W - R, y1: y, y2: y, stroke: c, 'stroke-width': 1.5, 'stroke-dasharray': l.dash === false ? '' : '6 4' }, svg);
      mk('text', { x: W - R + 4, y: y + 4, 'font-size': 11, fill: c, 'font-weight': 600 }, svg).textContent = l.label + ' ' + num(l.value);
    });
    series.forEach(function (s, si) {
      var pts = s.points.slice().sort(function (a, b) { return a[0] - b[0]; }), sp = pts.map(function (p) { return [X(p[0]), Y(p[1])]; });
      var many = pts.length > 80;
      if (series.length === 1 && sp.length > 1) {   // satu seri: area gradien di bawah garis
        var id = 'cg' + (++uid); gradient(svg, id, s.color, 0.30, 0.02);
        mk('path', { d: smooth(sp) + 'L' + sp[sp.length - 1][0].toFixed(1) + ' ' + (T + ph) + 'L' + sp[0][0].toFixed(1) + ' ' + (T + ph) + 'Z', fill: 'url(#' + id + ')', stroke: 'none' }, svg);
      }
      if (sp.length > 1) { mk('path', { d: smooth(sp), fill: 'none', stroke: s.color, 'stroke-width': 2.6, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg); }
      pts.forEach(function (p, k) {
        var c = mk('circle', { cx: sp[k][0].toFixed(1), cy: sp[k][1].toFixed(1), r: many ? 1.8 : 4, fill: s.color, stroke: '#fff', 'stroke-width': many ? 0.8 : 1.8 }, svg);
        mk('title', {}, c).textContent = s.name + ' · ' + fmtFull(p[0]) + ' WIB · ' + num(p[1]) + ' ' + unit;
      });
    });
    box.appendChild(legend(box, series.map(function (s) { return { color: s.color, text: s.name + ' (' + s.points.length + ' titik)' }; })));
  }

  function renderBar(box, cfg) {
    var cats = cfg.categories || [], series = cfg.series || [], stacked = !!cfg.stacked, i, any = false;
    series.forEach(function (s) { (s.values || []).forEach(function (v) { if (v) { any = true; } }); });
    if (!cats.length || !any) { return empty(box, cfg.empty || 'Belum ada data pada rentang ini.'); }
    var W = 860, H = 300, L = 62, R = 14, T = 26, B = 46, pw = W - L - R, ph = H - T - B, max = 0;
    for (i = 0; i < cats.length; i++) {
      var tot = 0;
      series.forEach(function (s) { var v = s.values[i] || 0; tot = stacked ? tot + v : Math.max(tot, v); });
      max = Math.max(max, tot);
    }
    var step = niceStep(max || 1, 5), ints = /^(transaksi|pemeriksaan|alarm|wadah)$/.test(cfg.unit || '');
    if (ints) { step = Math.max(1, Math.ceil(step)); }
    var top = Math.ceil(max / step) * step || step;
    var Y = function (v) { return T + (1 - v / top) * ph; };
    box.innerHTML = '';
    var svg = mk('svg', { viewBox: '0 0 ' + W + ' ' + H, role: 'img', 'aria-label': cfg.title || 'Grafik batang', 'class': 'chart-svg' }, box);
    for (var v = 0; v <= top + step / 2; v += step) {
      mk('line', { x1: L, x2: W - R, y1: Y(v), y2: Y(v), stroke: '#eceef2' }, svg);
      mk('text', { x: L - 8, y: Y(v) + 4, 'text-anchor': 'end', 'font-size': 11, fill: '#4b5563' }, svg).textContent = compact(v);
    }
    if (cfg.unit) { mk('text', { x: 4, y: 12, 'font-size': 11, fill: '#6b7280' }, svg).textContent = cfg.unit; }
    var gid = {};
    series.forEach(function (s, k) { gid[k] = 'bg' + (++uid); gradient(svg, gid[k], s.color, 1, 0.72); });
    var slot = pw / cats.length, gw = Math.min(46, slot * 0.78), bw = stacked ? gw : gw / series.length, every = Math.ceil(cats.length / Math.floor(pw / 56));
    for (i = 0; i < cats.length; i++) {
      var cx = L + slot * i + slot / 2, base = 0;
      series.forEach(function (s, k) {
        var val = s.values[i] || 0; if (!val) { return; }
        var h = val / top * ph, x = stacked ? cx - gw / 2 : cx - gw / 2 + k * bw, y = stacked ? Y(base + val) : Y(val);
        var r = mk('rect', { x: x.toFixed(1), y: y.toFixed(1), width: Math.max(1, bw - (stacked ? 0 : 2)).toFixed(1), height: Math.max(1, h).toFixed(1), rx: stacked ? 2 : Math.min(6, bw / 2.5), fill: 'url(#' + gid[k] + ')' }, svg);
        mk('title', {}, r).textContent = s.name + ' · ' + cats[i] + ' · ' + num(val) + (cfg.unit ? ' ' + cfg.unit : '');
        if (stacked) { base += val; }
      });
      if (i % every === 0) { mk('text', { x: cx, y: H - 26, 'text-anchor': 'middle', 'font-size': 11, fill: '#4b5563' }, svg).textContent = cats[i]; }
    }
    mk('line', { x1: L, x2: W - R, y1: T + ph, y2: T + ph, stroke: '#d5d8de' }, svg);
    box.appendChild(legend(box, series.map(function (s) { return { color: s.color, text: s.name }; })));
  }

  function renderDonut(box, cfg) {
    var sl = (cfg.slices || []).filter(function (s) { return s.value > 0; }), total = 0;
    sl.forEach(function (s) { total += s.value; });
    if (!total) { return empty(box, cfg.empty || 'Belum ada data.'); }
    box.innerHTML = '';
    var wrap = document.createElement('div'); wrap.className = 'donut-wrap'; box.appendChild(wrap);
    var svg = mk('svg', { viewBox: '0 0 220 220', 'class': 'donut-svg', role: 'img', 'aria-label': cfg.title || 'Grafik donat' }, wrap), cx = 110, cy = 110, ro = 102, ri = 66, a = -Math.PI / 2;
    sl.forEach(function (s) {
      var f = s.value / total, b = a + (f >= 0.9999 ? 2 * Math.PI - 0.0001 : f * 2 * Math.PI), large = b - a > Math.PI ? 1 : 0;
      var p = function (r, ang) { return (cx + r * Math.cos(ang)).toFixed(2) + ' ' + (cy + r * Math.sin(ang)).toFixed(2); };
      var path = mk('path', { d: 'M' + p(ro, a) + 'A' + ro + ' ' + ro + ' 0 ' + large + ' 1 ' + p(ro, b) + 'L' + p(ri, b) + 'A' + ri + ' ' + ri + ' 0 ' + large + ' 0 ' + p(ri, a) + 'Z', fill: s.color, stroke: '#fff', 'stroke-width': sl.length > 1 ? 2.5 : 0 }, svg);
      mk('title', {}, path).textContent = s.label + ': ' + num(s.value) + (cfg.unit ? ' ' + cfg.unit : '') + ' (' + num(f * 100) + '%)';
      a = b;
    });
    mk('text', { x: cx, y: cy + 2, 'text-anchor': 'middle', 'font-size': 24, 'font-weight': 800, fill: '#1c1f26' }, svg).textContent = compact(total);
    if (cfg.unit) { mk('text', { x: cx, y: cy + 22, 'text-anchor': 'middle', 'font-size': 12, fill: '#6b7280' }, svg).textContent = cfg.unit; }
    wrap.appendChild(legend(wrap, sl.map(function (s) { return { color: s.color, text: s.label + ' — ' + num(s.value) + ' (' + num(s.value / total * 100) + '%)' }; }), 'donut-legend'));
  }

  function render(box) {
    var cfg;
    try { cfg = JSON.parse(box.getAttribute('data-chart')); } catch (e) { return empty(box, 'Data grafik tidak valid.'); }
    if (cfg.type === 'bar') { return renderBar(box, cfg); }
    if (cfg.type === 'donut') { return renderDonut(box, cfg); }
    return renderLine(box, cfg);
  }

  Array.prototype.forEach.call(document.querySelectorAll('.chart[data-chart]'), render);
})();
