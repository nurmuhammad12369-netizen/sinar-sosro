/* Terapkan tema tersimpan SEBELUM halaman digambar (mencegah kedip terang→gelap saat pindah halaman). */
(function () {
  try { if (localStorage.getItem('ss-theme') === 'dark') { document.documentElement.setAttribute('data-theme', 'dark'); } } catch (e) {}
})();
