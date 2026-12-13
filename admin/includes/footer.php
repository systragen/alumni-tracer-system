<?php
// admin/includes/footer.php
// Shared bottom of every admin page: closes <main>, shared scripts, then the page's own $foot_extra.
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
<style>
.admin-confirm-host {
    display: none; position: fixed; top: 84px; right: 20px; z-index: 9999;
    width: 360px; max-width: calc(100vw - 40px); pointer-events: none;
}
.admin-confirm-host.is-open { display: block; }
.admin-confirm-card {
    display: flex; align-items: flex-start; gap: 12px; width: 100%; padding: 14px;
    border: 1px solid #e5e7eb; border-left: 5px solid #2e7d32;
    border-radius: 16px; background: #fff;
    box-shadow: 0 12px 32px rgba(30,27,110,.18);
    font-family: 'Plus Jakarta Sans', sans-serif; pointer-events: auto;
    animation: admin-confirm-slide-in .18s ease-out;
}
.admin-confirm-card.danger { border-left-color: #c62828; }
.admin-confirm-icon {
    flex: 0 0 38px; width: 38px; height: 38px; display: grid; place-items: center;
    border-radius: 50%; color: #2e7d32; background: #e8f5e9;
    font-size: 20px; font-weight: 800;
}
.admin-confirm-icon.danger { color: #c62828; background: #fdecea; }
.admin-confirm-content { flex: 1; min-width: 0; }
.admin-confirm-title { margin: 0 0 4px; color: #1e1b6e; font-size: 14.5px; font-weight: 800; }
.admin-confirm-message { margin: 0 0 12px; color: #64748b; font-size: 12.5px; line-height: 1.5; }
.admin-confirm-actions { display: flex; justify-content: flex-end; gap: 8px; }
.admin-confirm-button {
    min-width: 72px; min-height: 32px; padding: 6px 12px; border: 0; border-radius: 9px;
    color: #fff; font: 700 12.5px 'Plus Jakarta Sans', sans-serif; cursor: pointer;
    transition: filter .15s, transform .15s;
}
.admin-confirm-button:hover { filter: brightness(.94); }
.admin-confirm-button:active { transform: scale(.99); }
.admin-confirm-button.cancel { color: #475569; background: #eef0f4; }
.admin-confirm-button.success { background: #2e7d32; }
.admin-confirm-button.danger { background: #c62828; }
@keyframes admin-confirm-slide-in {
    from { opacity: 0; transform: translateX(24px); }
    to { opacity: 1; transform: translateX(0); }
}
@media (max-width: 400px) {
    .admin-confirm-host { width: calc(100vw - 40px); }
}
@media (prefers-reduced-motion: reduce) {
    .admin-confirm-card { animation: none; }
}
</style>
<div class="admin-confirm-host" id="admin-confirm-host" aria-hidden="true">
    <section class="admin-confirm-card" id="admin-confirm-card" role="dialog"
             aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-message">
        <div class="admin-confirm-icon" id="admin-confirm-icon" aria-hidden="true"></div>
        <div class="admin-confirm-content">
            <h2 class="admin-confirm-title" id="admin-confirm-title"></h2>
            <p class="admin-confirm-message" id="admin-confirm-message"></p>
            <div class="admin-confirm-actions">
                <button type="button" class="admin-confirm-button cancel" id="admin-confirm-cancel">Cancel</button>
                <button type="button" class="admin-confirm-button" id="admin-confirm-ok"></button>
            </div>
        </div>
    </section>
</div>
<script>
(function() {
    var host = document.getElementById('admin-confirm-host');
    var card = document.getElementById('admin-confirm-card');
    var icon = document.getElementById('admin-confirm-icon');
    var title = document.getElementById('admin-confirm-title');
    var message = document.getElementById('admin-confirm-message');
    var cancelButton = document.getElementById('admin-confirm-cancel');
    var confirmButton = document.getElementById('admin-confirm-ok');
    var pendingAction = null;
    var bypassForm = null;

    function closeConfirmation(confirmed) {
        host.classList.remove('is-open');
        host.setAttribute('aria-hidden', 'true');
        var action = pendingAction;
        pendingAction = null;
        if (action && action.resolve) action.resolve(confirmed);
    }

    function openConfirmation(options) {
        if (pendingAction && pendingAction.resolve) pendingAction.resolve(false);
        pendingAction = options;
        var type = options.type === 'danger' ? 'danger' : 'success';
        title.textContent = options.title || 'Please confirm';
        message.textContent = options.message || '';
        card.className = 'admin-confirm-card ' + type;
        icon.className = 'admin-confirm-icon ' + type;
        icon.textContent = type === 'danger' ? '!' : '✓';
        confirmButton.className = 'admin-confirm-button ' + type;
        confirmButton.textContent = options.ok || 'Confirm';
        host.classList.add('is-open');
        host.setAttribute('aria-hidden', 'false');
    }

    document.querySelectorAll('form[onsubmit]').forEach(function(form) {
        var handler = form.getAttribute('onsubmit') || '';
        var match = handler.match(/confirm\s*\(\s*(['"])((?:\\.|[\s\S])*?)\1\s*\)/);
        if (!match) return;

        if (!form.hasAttribute('data-confirm')) {
            var confirmMessage = match[2].replace(/\\(['"\\])/g, '$1')
                .replace(/\\n/g, '\n').replace(/\\r/g, '\r');
            var isDanger = /\b(?:delete|reject|revoke|deactivat|cancel)\w*\b|\bcannot\s+be\s+undone\b/i.test(confirmMessage);
            form.dataset.confirm = confirmMessage;
            form.dataset.type = isDanger ? 'danger' : 'success';
        }
        form.removeAttribute('onsubmit');
    });

    document.addEventListener('submit', function(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm')) return;
        if (bypassForm === form) {
            bypassForm = null;
            return;
        }

        event.preventDefault();
        openConfirmation({
            form: form,
            submitter: event.submitter || null,
            title: form.dataset.title,
            message: form.dataset.confirm,
            ok: form.dataset.ok,
            type: form.dataset.type
        });
    });

    confirmButton.addEventListener('click', function() {
        if (!pendingAction) return;
        var action = pendingAction;
        closeConfirmation(true);
        if (!action.form) return;
        if (!action.form.reportValidity()) return;

        bypassForm = action.form;
        if (action.submitter) {
            action.form.requestSubmit(action.submitter);
        } else {
            action.form.requestSubmit();
        }
    });

    cancelButton.addEventListener('click', function() { closeConfirmation(false); });
    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape' && host.classList.contains('is-open')) {
            closeConfirmation(false);
        }
    });

    window.showAdminConfirmation = function(options) {
        return new Promise(function(resolve) {
            openConfirmation({
                title: options.title,
                message: options.message,
                ok: options.ok,
                type: options.type,
                resolve: resolve
            });
        });
    };
})();
</script>
<?= $foot_extra ?>
</body>
</html>
