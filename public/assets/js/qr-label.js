/* SINAR SOSRO WMS — render QR (SVG, tajam di layar & cetak) dan unduh label PNG. Butuh vendor/qrcode/qrcode.js. */
(function () {
  'use strict';
  if (!window.SSQR) { return; }
  var QUIET = 4;

  function esc(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }

  function svgFor(text) {
    var m = SSQR.matrix(text, 'Q'), n = m.length, t = n + QUIET * 2, d = '', x, y, s;
    for (y = 0; y < n; y++) {
      x = 0;
      while (x < n) {
        if (m[y][x]) {
          s = x;
          while (x < n && m[y][x]) { x++; }
          d += 'M' + (s + QUIET) + ' ' + (y + QUIET) + 'h' + (x - s) + 'v1h-' + (x - s) + 'z';
        } else { x++; }
      }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + t + ' ' + t + '" shape-rendering="crispEdges" role="img" aria-label="QR Code ' + esc(text) + '">' +
           '<rect width="' + t + '" height="' + t + '" fill="#fff"/><path d="' + d + '" fill="#000"/></svg>';
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-qr]'), function (el) {
    if (el.tagName === 'BUTTON') { return; }
    el.innerHTML = svgFor(el.getAttribute('data-qr'));
  });

  function wrap(ctx, text, maxW) {
    var words = String(text).split(/\s+/), lines = [], line = '', i, test;
    for (i = 0; i < words.length; i++) {
      test = line ? line + ' ' + words[i] : words[i];
      if (ctx.measureText(test).width > maxW && line) { lines.push(line); line = words[i]; } else { line = test; }
    }
    if (line) { lines.push(line); }
    return lines;
  }

  function downloadPng(btn) {
    // Pastikan Poppins (lokal) sudah termuat sebelum menggambar ke canvas.
    var ld = (document.fonts && document.fonts.load) ? Promise.all([document.fonts.load('700 56px Poppins'), document.fonts.load('400 34px Inter')]) : Promise.resolve();
    ld.then(function () { drawPng(btn); }, function () { drawPng(btn); });
  }
  function drawPng(btn) {
    var text = btn.getAttribute('data-qr'), code = btn.getAttribute('data-code'),
        name = btn.getAttribute('data-name'), meta = btn.getAttribute('data-meta'),
        m = SSQR.matrix(text, 'Q'), n = m.length, t = n + QUIET * 2,
        scale = Math.max(8, Math.ceil(420 / t)), qs = t * scale,
        W = qs + 560, H = Math.max(qs, 360),
        c = document.createElement('canvas'), ctx, x, y, tx, ty, lines, i, size;
    c.width = W; c.height = H;
    ctx = c.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = '#000';
    for (y = 0; y < n; y++) { for (x = 0; x < n; x++) { if (m[y][x]) { ctx.fillRect((x + QUIET) * scale, (y + QUIET) * scale + (H - qs) / 2, scale, scale); } } }
    tx = qs + 10; ty = 70;
    size = 56; ctx.font = '700 ' + size + 'px Poppins, Arial, sans-serif';
    while (ctx.measureText(code).width > W - tx - 24 && size > 24) { size -= 4; ctx.font = '700 ' + size + 'px Poppins, Arial, sans-serif'; }
    ctx.fillStyle = '#000'; ctx.fillText(code, tx, ty);
    ctx.font = '34px Inter, Arial, sans-serif'; ty += 56;
    lines = wrap(ctx, name, W - tx - 24).slice(0, 4);
    for (i = 0; i < lines.length; i++) { ctx.fillText(lines[i], tx, ty); ty += 44; }
    ctx.fillStyle = '#555'; ctx.font = '28px Inter, Arial, sans-serif'; ctx.fillText(meta, tx, ty + 8);
    ctx.font = '24px Inter, Arial, sans-serif'; ctx.fillText('PT. SINAR SOSRO GUNUNG SLAMAT', tx, H - 28);
    ctx.strokeStyle = '#999'; ctx.lineWidth = 3; ctx.strokeRect(1.5, 1.5, W - 3, H - 3);
    c.toBlob(function (blob) {
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob); a.download = btn.getAttribute('data-file') || 'label.png';
      document.body.appendChild(a); a.click(); document.body.removeChild(a);
      setTimeout(function () { URL.revokeObjectURL(a.href); }, 2000);
    }, 'image/png');
  }

  Array.prototype.forEach.call(document.querySelectorAll('[data-download]'), function (b) {
    b.addEventListener('click', function () { downloadPng(b); });
  });
})();
