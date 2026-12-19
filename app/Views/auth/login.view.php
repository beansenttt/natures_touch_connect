<?php
require NT_APP_DIR . '/Views/layouts/header.php';
?>

<main class="login-page">
    <!-- Left Botanical Brand Showcase (Desktop) -->
    <section class="login-left-panel d-none d-lg-flex" aria-label="Nature's Touch Brand Showcase">
        <div class="login-left-inner">
            <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch Garden Food &amp; Cafe Logo" width="92" height="92" class="nt-logo-login mb-4">
            <h2>Nature's Touch</h2>
            <div class="login-left-motto">&ldquo;Sip Happy, Live Fresh&rdquo;</div>
            <p class="mb-0">
                Hospitality Point of Sale &amp; Operations Suite for <strong>Nature's Touch Garden Food &amp; Cafe</strong> in Nasugbu, Batangas.
            </p>
            <div class="login-highlights">
                <div class="login-highlight-chip">
                    <i class="bi bi-calculator-fill"></i>
                    <strong class="d-block">Fast POS Register</strong>
                    <span class="opacity-75">Cash, GCash &amp; thermal print</span>
                </div>
                <div class="login-highlight-chip">
                    <i class="bi bi-journal-bookmark-fill"></i>
                    <strong class="d-block">Live Menu Sync</strong>
                    <span class="opacity-75">Instant public availability</span>
                </div>
                <div class="login-highlight-chip">
                    <i class="bi bi-graph-up-arrow"></i>
                    <strong class="d-block">Sales Insights</strong>
                    <span class="opacity-75">30-day revenue &amp; receipts</span>
                </div>
                <div class="login-highlight-chip">
                    <i class="bi bi-shield-check"></i>
                    <strong class="d-block">Audit Protected</strong>
                    <span class="opacity-75">Role-based staff security</span>
                </div>
            </div>
        </div>
    </section>

    <!-- Right Sign-In Form Panel -->
    <section class="login-right-panel">
        <div class="login-card">
            <div class="login-mobile-strip d-lg-none" aria-hidden="true"></div>
            <div class="d-flex flex-column align-items-center text-center mb-4">
                <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch" width="76" height="76" class="nt-logo-login d-lg-none mb-3">
                <span class="badge nt-badge-sage rounded-pill text-uppercase letter-spacing-1 mb-2" style="font-size: 0.68rem;">Staff Access</span>
                <h1 class="h2 mb-1">Staff Portal</h1>
                <p class="login-sub mb-0">Nature's Touch Garden Food &amp; Cafe</p>
            </div>

            <?php if (!empty($_SESSION['logged_in'])): ?>
                <div class="alert alert-info py-2 px-3 small mb-3 rounded-3">
                    <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                        <span><i class="bi bi-info-circle me-1"></i> Signed in as <strong><?= sanitize($_SESSION['username'] ?? '') ?></strong> (<?= sanitize($_SESSION['role'] ?? '') ?>)</span>
                        <a href="<?= sanitize($basePath) ?>/auth/logout.php" class="btn btn-sm btn-outline-danger py-0 px-2">Sign Out</a>
                    </div>
                    <div class="text-muted mt-1" style="font-size: 0.76rem;">Or sign in below to switch accounts.</div>
                </div>
            <?php endif; ?>

            <form action="<?= sanitize($basePath) ?>/auth/login.php" method="POST">
                <?= csrfInputField() ?>

                <div class="mb-3">
                    <label for="loginUsername" class="form-label">Username</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input type="text" class="form-control" id="loginUsername" name="username" placeholder="Enter staff username" autocomplete="username" required autofocus>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="loginPassword" class="form-label">Password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input type="password" class="form-control" id="loginPassword" name="password" placeholder="Enter your password" autocomplete="current-password" required>
                        <button type="button" class="btn btn-outline-garden-dark" id="toggleLoginPass" aria-label="Show or hide password" title="Show / Hide Password">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-garden w-100 py-2 mb-3">
                    <i class="bi bi-box-arrow-in-right me-1"></i> Sign In
                </button>

                <div class="text-center pt-1">
                    <a href="<?= sanitize($basePath) ?>/public/index.php" class="text-decoration-none small fw-semibold text-nt-secondary">
                        <i class="bi bi-arrow-left me-1"></i> Back to Home
                    </a>
                </div>
            </form>
        </div>
    </section>
</main>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const toggleBtn = document.getElementById('toggleLoginPass');
    const passInput = document.getElementById('loginPassword');
    if (toggleBtn && passInput) {
        toggleBtn.addEventListener('click', function() {
            const icon = this.querySelector('i');
            if (passInput.type === 'password') {
                passInput.type = 'text';
                if (icon) icon.className = 'bi bi-eye-slash';
            } else {
                passInput.type = 'password';
                if (icon) icon.className = 'bi bi-eye';
            }
        });
    }
});
</script>
<?php if ($error): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Login Failed',
        text: <?= json_encode($error) ?>,
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['logged_out'])): ?>
<script>
    if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
        navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_POS_CACHE' });
    }
    Swal.fire({
        icon: 'success',
        title: 'Logged Out',
        text: 'You have been successfully logged out.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'unauthorized'): ?>
<script>
    Swal.fire({
        icon: 'warning',
        title: 'Access Denied',
        text: 'Please log in to access that page.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'forbidden'): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Access Forbidden',
        text: 'You do not have permission to access that page.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
<?php if (isset($_GET['error']) && $_GET['error'] === 'deactivated'): ?>
<script>
    Swal.fire({
        icon: 'error',
        title: 'Account Deactivated',
        text: 'Your account has been deactivated. Please contact an administrator.',
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 4000,
        timerProgressBar: true
    });
</script>
<?php endif; ?>
</body>
</html>
