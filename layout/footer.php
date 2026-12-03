    </main>
  </div>
</div>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
<?php if (!empty($pageScript) && is_string($pageScript)): ?>
  <?= $pageScript ?>
<?php endif; ?>
<script>
if ('serviceWorker' in navigator) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('<?= e(url('sw.js')) ?>').catch(function () { /* PWA opsional */ });
  });
}
</script>
</body>
</html>
