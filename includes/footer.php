<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/security.php';
$basePath = getBasePath();
$currentScript = $_SERVER['SCRIPT_NAME'] ?? '';
$isStaffPortal = (str_contains($currentScript, '/admin/') || str_contains($currentScript, '/pos/')) && !empty($_SESSION['logged_in']);
?>

<?php if ($isStaffPortal): ?>
            </div> <!-- End app-content-body -->
            <footer class="app-staff-footer py-2 px-3 border-top bg-white text-muted small d-flex justify-content-between align-items-center">
                <span>&copy; <?= date('Y') ?> Nature's Touch Connect &bull; Portal</span>
                <span class="d-none d-sm-inline">Batangas, Philippines</span>
            </footer>
        </div> <!-- End app-main-content -->
    </div> <!-- End app-layout -->

    <!-- Global Staff User Profile & Security Modal -->
    <?php
    $modalUserFull = $_SESSION['full_name'] ?? 'Staff Member';
    $modalUserLogin = $_SESSION['username'] ?? 'user';
    $modalUserRole = $_SESSION['role'] ?? 'cashier';
    $modalRoleLabel = $modalUserRole === 'admin' ? 'Administrator' : 'Cashier';
    $words = explode(' ', trim((string)$modalUserFull));
    $modalInitials = '';
    foreach ($words as $w) {
        if ($w !== '') {
            $modalInitials .= mb_substr($w, 0, 1);
            if (mb_strlen($modalInitials) >= 2) break;
        }
    }
    $modalInitials = strtoupper($modalInitials ?: 'U');
    $modalCsrf = generateCsrfToken();
    ?>
    <div class="modal fade" id="userProfileModal" tabindex="-1" aria-labelledby="userProfileModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="modal-header bg-garden text-white py-3 px-4">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-person-circle fs-4"></i>
                        <h5 class="modal-title fw-bold mb-0" id="userProfileModalLabel">User Profile &amp; Security</h5>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <!-- Profile Header Summary Card -->
                    <div class="d-flex align-items-center gap-3 p-3 rounded-3 bg-light border mb-4">
                        <div class="modal-profile-avatar" id="modalProfileAvatar" style="width: 52px; height: 52px; border-radius: 50%; background: linear-gradient(135deg, #2D5A27 0%, #1B3817 100%); color: white; display: flex; align-items: center; justify-content: center; font-size: 1.25rem; font-weight: bold; border: 3px solid #87A96B; flex-shrink: 0;">
                            <?= sanitize($modalInitials) ?>
                        </div>
                        <div class="overflow-hidden">
                            <h5 class="mb-0 fw-bold text-nt-dark text-truncate" id="modalDisplayFullName"><?= sanitize($modalUserFull) ?></h5>
                            <div class="text-muted small">@<?= sanitize($modalUserLogin) ?> &bull; <span class="badge bg-nt-primary"><?= sanitize($modalRoleLabel) ?></span></div>
                            <div class="text-muted mt-1" style="font-size: 0.75rem;">Account: <span class="text-success fw-semibold"><i class="bi bi-check-circle-fill me-1"></i>Active</span> &bull; Timezone: <strong>Asia/Manila (PST)</strong></div>
                        </div>
                    </div>

                    <!-- Pills: Edit Name vs Change Password -->
                    <ul class="nav nav-pills nav-fill mb-3" id="profileModalTabs" role="tablist">
                        <li class="nav-item">
                            <button class="nav-link active btn-sm" id="tab-profile-name" data-bs-toggle="pill" data-bs-target="#pane-profile-name" type="button"><i class="bi bi-person-fill me-1"></i>Display Name</button>
                        </li>
                        <li class="nav-item">
                            <button class="nav-link btn-sm" id="tab-profile-pass" data-bs-toggle="pill" data-bs-target="#pane-profile-pass" type="button"><i class="bi bi-key-fill me-1"></i>Change Password</button>
                        </li>
                    </ul>

                    <div class="tab-content pt-2">
                        <!-- Tab 1: Edit Name -->
                        <div class="tab-pane fade show active" id="pane-profile-name">
                            <form id="updateNameForm">
                                <input type="hidden" name="csrf_token" value="<?= sanitize($modalCsrf) ?>">
                                <input type="hidden" name="action" value="update_name">
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold text-nt-dark">System Username</label>
                                    <input type="text" class="form-control form-control-sm bg-light" value="@<?= sanitize($modalUserLogin) ?>" readonly disabled>
                                    <div class="form-text small">Usernames are system-assigned identifiers.</div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold text-nt-dark">Full / Display Name</label>
                                    <input type="text" class="form-control" name="full_name" id="profileFullNameInput" value="<?= sanitize($modalUserFull) ?>" required maxlength="100" placeholder="e.g. Maria Santos">
                                </div>
                                <button type="submit" class="btn btn-garden w-100 py-2 fw-semibold d-flex align-items-center justify-content-center gap-2" id="btnSaveProfileName">
                                    <i class="bi bi-check2-circle"></i> Save Display Name
                                </button>
                            </form>
                        </div>

                        <!-- Tab 2: Change Password -->
                        <div class="tab-pane fade" id="pane-profile-pass">
                            <form id="changePasswordForm">
                                <input type="hidden" name="csrf_token" value="<?= sanitize($modalCsrf) ?>">
                                <input type="hidden" name="action" value="change_password">
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold text-nt-dark">Current Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" name="current_password" id="currentPasswordInput" required autocomplete="current-password" placeholder="Enter current password">
                                        <button class="btn btn-outline-secondary" type="button" onclick="togglePassView('currentPasswordInput', this)"><i class="bi bi-eye"></i></button>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold text-nt-dark">New Password <span class="text-muted">(Min 8 chars)</span></label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" name="new_password" id="newPasswordInput" required minlength="8" autocomplete="new-password" placeholder="New secure password">
                                        <button class="btn btn-outline-secondary" type="button" onclick="togglePassView('newPasswordInput', this)"><i class="bi bi-eye"></i></button>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold text-nt-dark">Confirm New Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" name="confirm_password" id="confirmPasswordInput" required minlength="8" autocomplete="new-password" placeholder="Re-type new password">
                                        <button class="btn btn-outline-secondary" type="button" onclick="togglePassView('confirmPasswordInput', this)"><i class="bi bi-eye"></i></button>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-garden w-100 py-2 fw-semibold d-flex align-items-center justify-content-center gap-2" id="btnSavePassword">
                                    <i class="bi bi-shield-check"></i> Update Password
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php else: ?>
    <!-- Customer Public Botanical Footer -->
    <footer class="footer-garden mt-auto">
        <div class="container">
            <div class="row gy-4">
                <div class="col-lg-4 col-md-6">
                    <h5 class="footer-brand mb-3 d-flex align-items-center">
                        <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="38" height="38" class="rounded-circle me-2 border border-white shadow-xs" style="width: 38px !important; height: 38px !important; max-width: 38px !important; max-height: 38px !important; object-fit: cover !important; background: #ffffff;">
                        Nature's Touch Connect
                    </h5>
                    <p class="opacity-75">
                        Experience the perfect blend of botanical beauty, cozy evening fairy lights, and comforting food in Nasugbu, Batangas. We bring nature's best flavors right to your table.
                    </p>
                    <div class="footer-social d-flex gap-2 mt-4">
                        <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" title="Facebook Page"><i class="bi bi-facebook"></i></a>
                        <a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer" title="Messenger Inquiries"><i class="bi bi-messenger"></i></a>
                    </div>
                </div>
                
                <div class="col-lg-4 col-md-6">
                    <h5 class="fw-bold mb-3">Quick Links</h5>
                    <ul class="list-unstyled">
                        <li class="mb-2"><a href="<?= sanitize($basePath) ?>/public/index.php">Home</a></li>
                        <li class="mb-2"><a href="<?= sanitize($basePath) ?>/public/menu.php">Menu</a></li>
                        <li class="mb-2"><a href="https://maps.app.goo.gl/jH3Pdoeqf9HLFVG47" target="_blank" rel="noopener noreferrer"><i class="bi bi-geo-alt me-1"></i>Find Us on Maps</a></li>
                        <li class="mb-2"><a href="https://www.facebook.com/profile.php?id=61582187043280" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-1"></i>Official Facebook</a></li>
                    </ul>
                </div>
                
                <div class="col-lg-4 col-md-12">
                    <h5 class="fw-bold mb-3">Visit Us in Nasugbu</h5>
                    <ul class="list-unstyled opacity-75">
                        <li class="mb-2 d-flex align-items-start">
                            <i class="bi bi-geo-alt-fill me-3 mt-1 text-nt-secondary"></i>
                            <a href="https://maps.app.goo.gl/jH3Pdoeqf9HLFVG47" target="_blank" rel="noopener noreferrer" class="text-white text-decoration-none">
                                Camalig St., Sitio Camatchilihan<br>Brgy. Bilaran, Nasugbu, Batangas
                            </a>
                        </li>
                        <li class="mb-2 d-flex align-items-center">
                            <i class="bi bi-clock-fill me-3 text-nt-secondary"></i>
                            <span>Daily: 10:00 AM &ndash; 10:00 PM</span>
                        </li>
                        <li class="mb-2 d-flex align-items-center">
                            <i class="bi bi-telephone-fill me-3 text-nt-secondary"></i>
                            <a href="tel:09266683360" class="text-white text-decoration-none"><strong>0926 668 3360</strong> (Delivery &amp; Call)</a>
                        </li>
                        <li class="mb-2 d-flex align-items-center">
                            <i class="bi bi-truck me-3 text-nt-secondary"></i>
                            <span>Free Delivery in Bilaran &bull; Free Shuttle (6-10 PM)</span>
                        </li>
                        <li class="mb-2 d-flex align-items-center">
                            <i class="bi bi-facebook me-3 text-nt-secondary"></i>
                            <span>Facebook Messenger Orders &amp; Inquiries</span>
                        </li>
                    </ul>
                </div>
            </div>
            
            <div class="footer-bottom">
                <div class="row">
                    <div class="col-md-6 text-center text-md-start">
                        <small>&copy; <?= date('Y') ?> Nature's Touch Connect. All rights reserved.</small>
                    </div>
                </div>
            </div>
        </div>
    </footer>
<?php endif; ?>

    <!-- Bootstrap JS Bundle -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <!-- SweetAlert2 JS -->
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    
    <!-- Sidebar Toggle Script for Staff Portal -->
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const sidebar = document.getElementById('appSidebar');
        const backdrop = document.getElementById('sidebarBackdrop');
        const mobileToggle = document.getElementById('sidebarToggleMobile');
        const closeMobileBtn = document.getElementById('sidebarCloseMobileBtn');
        const desktopCollapseBtn = document.getElementById('sidebarCollapseBtn');
        const desktopNavBtn = document.getElementById('sidebarToggleDesktopNav');

        if (!sidebar) return;

        // Restore desktop collapsed state from localStorage
        const isCollapsed = localStorage.getItem('nt_sidebar_collapsed') === 'true';
        if (isCollapsed && window.innerWidth >= 992) {
            document.body.classList.add('sidebar-collapsed');
        }

        function toggleDesktopSidebar() {
            document.body.classList.toggle('sidebar-collapsed');
            const collapsed = document.body.classList.contains('sidebar-collapsed');
            localStorage.setItem('nt_sidebar_collapsed', collapsed ? 'true' : 'false');
        }

        if (desktopCollapseBtn) {
            desktopCollapseBtn.addEventListener('click', toggleDesktopSidebar);
        }
        if (desktopNavBtn) {
            desktopNavBtn.addEventListener('click', toggleDesktopSidebar);
        }

        // Password view toggle helper
        window.togglePassView = function(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const icon = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                if (icon) icon.className = 'bi bi-eye-slash';
            } else {
                input.type = 'password';
                if (icon) icon.className = 'bi bi-eye';
            }
        };

        // Topbar Live Clock in Philippine Standard Time (PST UTC+8)
        function updateLiveClock() {
            const clockEl = document.getElementById('topbarClockText');
            if (!clockEl) return;
            const now = new Date();
            clockEl.textContent = now.toLocaleTimeString('en-US', {
                timeZone: 'Asia/Manila',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: true
            });
        }
        setInterval(updateLiveClock, 1000);
        updateLiveClock();

        // Expand sidebar when logo/brand is clicked while minimized
        const brandLink = document.getElementById('sidebarBrandLink');
        if (brandLink) {
            brandLink.addEventListener('click', function(e) {
                if (document.body.classList.contains('sidebar-collapsed')) {
                    e.preventDefault();
                    e.stopPropagation();
                    toggleDesktopSidebar();
                }
            });
        }

        // Global CSRF Token Synchronizer
        function updateGlobalCsrfToken(newToken) {
            if (!newToken) return;
            document.querySelectorAll('input[name="csrf_token"]').forEach(input => {
                input.value = newToken;
            });
            const metaToken = document.querySelector('meta[name="csrf-token"]');
            if (metaToken) {
                metaToken.setAttribute('content', newToken);
            }
            if (window.POS_CONFIG) {
                window.POS_CONFIG.csrfToken = newToken;
            }
        }

        // User Profile AJAX: Display Name
        const updateNameForm = document.getElementById('updateNameForm');
        if (updateNameForm) {
            updateNameForm.addEventListener('submit', async function(e) {
                e.preventDefault();
                const btn = document.getElementById('btnSaveProfileName');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

                try {
                    const formData = new FormData(this);
                    const res = await fetch('<?= sanitize($basePath) ?>/api/update_profile.php', {
                        method: 'POST',
                        body: formData
                    });
                    const data = await res.json();

                    if (data && data.new_csrf_token) {
                        updateGlobalCsrfToken(data.new_csrf_token);
                    }

                    if (data.success) {
                        if (document.getElementById('modalDisplayFullName')) document.getElementById('modalDisplayFullName').textContent = data.full_name;
                        if (document.getElementById('topbarNavFullName')) document.getElementById('topbarNavFullName').textContent = data.full_name;
                        if (document.getElementById('dropdownUserFull')) document.getElementById('dropdownUserFull').textContent = data.full_name;
                        if (document.getElementById('sidebarUserFullName')) document.getElementById('sidebarUserFullName').textContent = data.full_name;

                        if (data.initials) {
                            if (document.getElementById('topbarAvatarInitial')) document.getElementById('topbarAvatarInitial').textContent = data.initials;
                            if (document.getElementById('dropdownAvatarInitial')) document.getElementById('dropdownAvatarInitial').textContent = data.initials;
                            if (document.getElementById('modalProfileAvatar')) document.getElementById('modalProfileAvatar').textContent = data.initials;
                            if (document.getElementById('sidebarAvatarInitial')) document.getElementById('sidebarAvatarInitial').textContent = data.initials;
                        }

                        Swal.fire({
                            icon: 'success',
                            title: 'Saved!',
                            text: data.message,
                            timer: 1800,
                            showConfirmButton: false
                        });
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update name.', 'error');
                    }
                } catch (err) {
                    Swal.fire('Error', 'Network or server error occurred.', 'error');
                } finally {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check2-circle"></i> Save Display Name';
                }
            });
        }

        // User Profile AJAX: Change Password
        const changePasswordForm = document.getElementById('changePasswordForm');
        if (changePasswordForm) {
            changePasswordForm.addEventListener('submit', async function(e) {
                e.preventDefault();
                const btn = document.getElementById('btnSavePassword');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Updating...';

                try {
                    const formData = new FormData(this);
                    const res = await fetch('<?= sanitize($basePath) ?>/api/update_profile.php', {
                        method: 'POST',
                        body: formData
                    });
                    const data = await res.json();

                    if (data && data.new_csrf_token) {
                        updateGlobalCsrfToken(data.new_csrf_token);
                    }

                    if (data.success) {
                        changePasswordForm.reset();
                        Swal.fire({
                            icon: 'success',
                            title: 'Password Updated',
                            text: data.message,
                            timer: 2000,
                            showConfirmButton: false
                        });
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update password.', 'error');
                    }
                } catch (err) {
                    Swal.fire('Error', 'Network or server error occurred.', 'error');
                } finally {
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-shield-check"></i> Update Password';
                }
            });
        }

        // Mobile / Tablet Drawer Toggle
        function openMobileSidebar() {
            sidebar.classList.add('show-mobile');
            if (backdrop) backdrop.classList.add('show');
            document.body.classList.add('sidebar-mobile-open');
        }

        function closeMobileSidebar() {
            sidebar.classList.remove('show-mobile');
            if (backdrop) backdrop.classList.remove('show');
            document.body.classList.remove('sidebar-mobile-open');
        }

        if (mobileToggle) mobileToggle.addEventListener('click', openMobileSidebar);
        if (closeMobileBtn) closeMobileBtn.addEventListener('click', closeMobileSidebar);
        if (backdrop) backdrop.addEventListener('click', closeMobileSidebar);

        // Auto-close drawer on link click in mobile view
        sidebar.querySelectorAll('.sidebar-link').forEach(link => {
            link.addEventListener('click', () => {
                if (window.innerWidth < 992) closeMobileSidebar();
            });
        });
    });
    </script>
    
    <?php if (isset($extraScripts)) echo $extraScripts; ?>
</body>
</html>
