// Membundel generator QR (qrcode-generator, Kazuhiko Arase, MIT) menjadi 1 file browser.
// Sumber: modul vendor milik paket npm "qrcode-terminal" (npm sudah menyertakannya).
// Pakai:  node scripts/build_qr_vendor.js [folder-sumber]
const fs = require('fs'), path = require('path');
const src = process.argv[2] || '/usr/lib/node_modules/npm/node_modules/qrcode-terminal/vendor/QRCode';
const order = ['QRMode','QRErrorCorrectLevel','QRMaskPattern','QRMath','QRPolynomial','QR8bitByte','QRBitBuffer','QRRSBlock','QRUtil','index'];
let out = `/*! SINAR SOSRO WMS - bundel lokal generator QR Code (tanpa internet).
 * Berdasarkan "QRCode for JavaScript", Copyright (c) 2009 Kazuhiko Arase, http://www.d-project.com/
 * Lisensi MIT: http://www.opensource.org/licenses/mit-license.php
 * "QR Code" adalah merek terdaftar DENSO WAVE INCORPORATED.
 * Kode asli tidak diubah; hanya dibungkus agar dapat dipakai di browser (lihat scripts/build_qr_vendor.js). */
(function (global) {
'use strict';
var __mods = {}, __defs = {};
function __req(name) {
  name = name.replace(/^\\.\\//, '');
  if (__mods[name]) return __mods[name].exports;
  var m = __mods[name] = { exports: {} };
  __defs[name](m, m.exports, __req);
  return m.exports;
}
`;
for (const n of order) {
  const code = fs.readFileSync(path.join(src, n + '.js'), 'utf8');
  out += `__defs[${JSON.stringify(n)}] = function (module, exports, require) {\n${code}\n};\n`;
}
out += `
var QRCode = __req('index');
var LEVELS = __req('QRErrorCorrectLevel');
/** Kembalikan matriks modul (array of array boolean). level: L|M|Q|H */
global.SSQR = {
  matrix: function (text, level) {
    var qr = new QRCode(-1, LEVELS[level || 'Q']);
    qr.addData(String(text));
    qr.make();
    return qr.modules.map(function (row) { return row.slice(); });
  }
};
})(typeof window !== 'undefined' ? window : globalThis);
`;
const dest = path.join(__dirname, '..', 'public', 'assets', 'vendor', 'qrcode', 'qrcode.js');
fs.writeFileSync(dest, out);
console.log('OK ->', dest, out.length, 'byte');
