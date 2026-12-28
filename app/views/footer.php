    </main>
    <footer class="footer"><?= e(config('app.company')) ?> &middot; <?= e(config('app.short')) ?></footer>
</div>

<!-- Modal konfirmasi (dipakai elemen dengan data-confirm) -->
<div class="modal" id="confirmModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="confirmTitle">
        <h3 id="confirmTitle">Konfirmasi</h3>
        <p id="confirmText"></p>
        <div class="modal-actions">
            <button type="button" class="btn btn-ghost" id="confirmNo">Batal</button>
            <button type="button" class="btn btn-primary" id="confirmYes">Ya, lanjutkan</button>
        </div>
    </div>
</div>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<script src="<?= e(asset('js/page-tools.js')) ?>"></script>
<script src="<?= e(asset('js/ui-effects.js')) ?>"></script>
<?php foreach (($extraScripts ?? []) as $__s): ?>
<script src="<?= e(asset($__s)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
