<?php
// alumni/includes/footer.php
// Shared bottom of every alumni page: closes <main>, shared scripts, then the page's own $foot_extra.
// Set $foot_extra (page <script>) before requiring this file, usually with ob_start() / ob_get_clean().
$foot_extra = $foot_extra ?? '';
?>
</main>
<script src="../assets/vendor/bootstrap/bootstrap.bundle.min.js"></script>
<script>
function toggleSidebar() { document.getElementById('sidebar').classList.toggle('open'); document.getElementById('overlay').classList.toggle('show'); }
function closeSidebar()  { document.getElementById('sidebar').classList.remove('open'); document.getElementById('overlay').classList.remove('show'); }
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { closeSidebar(); } });
</script>
<?= $foot_extra ?>
</body>
</html>
