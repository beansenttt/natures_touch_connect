<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/bootstrap.php';
initSession();
$basePath = getBasePath();
$isLoggedIn = !empty($_SESSION['logged_in']);
$role = $_SESSION['role'] ?? null;
$currentScript = $_SERVER['SCRIPT_NAME'] ?? '';
$isStaffPortal = (str_contains($currentScript, '/admin/') || str_contains($currentScript, '/pos/')) && $isLoggedIn;
if ($isStaffPortal) {
    $userFullName = $_SESSION['full_name'] ?? 'Staff Member';
    $userLoginName = $_SESSION['username'] ?? 'user';
    $userRole = $_SESSION['role'] ?? 'cashier';
    $roleBadge = $userRole === 'admin' ? 'Admin' : 'Cashier';

    $nameParts = explode(' ', trim((string)$userFullName));
    $userInitials = '';
    foreach ($nameParts as $part) {
        if ($part !== '') {
            $userInitials .= mb_substr($part, 0, 1);
            if (mb_strlen($userInitials) >= 2) break;
        }
    }
    $userInitials = strtoupper($userInitials ?: 'U');
}

$isPublicHome = str_contains($currentScript, '/public/index.php') || preg_match('#/index\.php$#', $currentScript);
$isPublicMenu = str_contains($currentScript, '/public/menu.php');
?>

<?php if ($isStaffPortal): ?>
    <!-- Staff Sidebar Portal Layout -->
    <div class="app-layout">
        <!-- Sidebar Backdrop Overlay for Mobile / Tablet -->
        <div id="sidebarBackdrop" class="sidebar-backdrop"></div>

        <!-- Collapsible Side Navigation Bar -->
        <aside id="appSidebar" class="app-sidebar" aria-label="Main Navigation">
            <!-- Sidebar Header & Brand -->
            <div class="sidebar-brand-wrap">
                <a class="sidebar-brand d-flex align-items-center" id="sidebarBrandLink" href="<?= $role === 'admin' ? sanitize($basePath) . '/admin/dashboard.php' : sanitize($basePath) . '/pos/terminal.php' ?>" title="Nature's Touch">
                    <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch" width="38" height="38" class="sidebar-logo-img nt-logo-sidebar" id="sidebarLogoImg">
                    <div class="sidebar-brand-text">
                        <span class="brand-title">Nature's Touch</span>
                        <span class="brand-subtitle"><?= $role === 'admin' ? 'Admin Suite' : 'Cashier Portal' ?></span>
                    </div>
                </a>
                <!-- Desktop Sidebar Collapse Toggle Button -->
                <button type="button" id="sidebarCollapseBtn" class="sidebar-toggle-btn d-none d-lg-flex" title="Collapse / Expand Sidebar" aria-label="Toggle Sidebar">
                    <i class="bi bi-layout-sidebar-inset"></i>
                </button>
                <!-- Mobile / Tablet Drawer Close Button -->
                <button type="button" id="sidebarCloseMobileBtn" class="sidebar-close-mobile-btn d-lg-none" title="Close Menu" aria-label="Close Sidebar">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <!-- Navigation Links -->
            <nav class="sidebar-nav">
                <div class="sidebar-heading">Operations</div>
                <ul class="nav flex-column sidebar-menu">
                    <?php if ($role === 'admin'): ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/dashboard.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/dashboard.php" title="Dashboard">
                                <i class="bi bi-grid-1x2-fill"></i>
                                <span class="link-text">Dashboard</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/pos/terminal.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/pos/terminal.php" title="POS Terminal">
                                <i class="bi bi-calculator-fill"></i>
                                <span class="link-text">POS Terminal</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_menu.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_menu.php" title="Manage Menu">
                                <i class="bi bi-journal-bookmark-fill"></i>
                                <span class="link-text">Manage Menu</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_inventory.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_inventory.php" title="Inventory &amp; Stocks">
                                <i class="bi bi-box-seam-fill"></i>
                                <span class="link-text">Inventory &amp; Stocks</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_gallery.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_gallery.php" title="Manage Gallery">
                                <i class="bi bi-images"></i>
                                <span class="link-text">Manage Gallery</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_staff.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_staff.php" title="Manage Staff">
                                <i class="bi bi-people-fill"></i>
                                <span class="link-text">Manage Staff</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/iot_monitor.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/iot_monitor.php" title="IoT &amp; Attendance">
                                <i class="bi bi-cpu-fill"></i>
                                <span class="link-text">IoT &amp; Attendance</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/audit_logs.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/audit_logs.php" title="Audit &amp; Logs">
                                <i class="bi bi-shield-check"></i>
                                <span class="link-text">Audit &amp; Logs</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/backup_recovery.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/backup_recovery.php" title="Backup &amp; Recovery">
                                <i class="bi bi-database-fill-gear"></i>
                                <span class="link-text">Backup &amp; Recovery</span>
                            </a>
                        </li>
                    <?php elseif ($role === 'cashier'): ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/pos/terminal.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/pos/terminal.php" title="POS Terminal">
                                <i class="bi bi-calculator-fill"></i>
                                <span class="link-text">POS Terminal</span>
                            </a>
                        </li>
                    <?php endif; ?>
                </ul>

                <!-- Direct Account Actions for Tablet & Mobile Drawer (one-tap Profile & Sign Out) -->
                <div class="d-lg-none sidebar-account-section">
                    <div class="sidebar-heading">Account</div>
                    <ul class="nav flex-column sidebar-menu">
                        <li class="nav-item">
                            <button type="button" class="nav-link sidebar-link sidebar-link-btn" data-bs-toggle="modal" data-bs-target="#userProfileModal" title="My Profile">
                                <i class="bi bi-person-gear"></i>
                                <span class="link-text">My Profile</span>
                            </button>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link sidebar-link-logout" href="<?= sanitize($basePath) ?>/auth/logout.php" title="Sign Out">
                                <i class="bi bi-box-arrow-right"></i>
                                <span class="link-text">Sign Out</span>
                            </a>
                        </li>
                    </ul>
                </div>
            </nav>

            <!-- Bottom Left Section: User Profile Dropup Component -->
            <div class="sidebar-footer">
                <div class="dropup user-profile-dropup w-100">
                    <button class="btn btn-sidebar-user w-100 d-flex align-items-center justify-content-between p-2 rounded-3" type="button" id="sidebarUserProfileBtn" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" title="Account &amp; Profile Settings">
                        <div class="d-flex align-items-center gap-2 overflow-hidden">
                            <div class="user-avatar user-avatar-brand" id="sidebarAvatarInitial">
                                <?= sanitize($userInitials) ?>
                            </div>
                            <div class="user-meta text-start overflow-hidden">
                                <span class="user-name text-truncate d-block" id="sidebarUserFullName"><?= sanitize($userFullName) ?></span>
                                <span class="user-badge badge <?= $userRole === 'admin' ? 'badge-role-admin' : 'badge-role-cashier' ?> text-uppercase fw-semibold"><?= sanitize($roleBadge) ?></span>
                            </div>
                        </div>
                        <i class="bi bi-chevron-up sidebar-user-chevron ms-1"></i>
                    </button>
                    <ul class="dropdown-menu shadow-lg border user-profile-menu mb-2" aria-labelledby="sidebarUserProfileBtn">
                        <li class="profile-menu-header px-3 py-2 mb-2 rounded-3">
                            <div class="d-flex align-items-center gap-2">
                                <div class="modal-profile-avatar modal-profile-avatar-sm" id="dropdownAvatarInitial">
                                    <?= sanitize($userInitials) ?>
                                </div>
                                <div class="overflow-hidden">
                                    <div class="fw-bold text-nt-dark text-truncate" id="dropdownUserFull"><?= sanitize($userFullName) ?></div>
                                    <div class="text-nt-muted small">@<?= sanitize($userLoginName) ?></div>
                                </div>
                            </div>
                            <div class="mt-2 d-flex align-items-center gap-1">
                                <span class="badge bg-nt-primary rounded-pill small"><?= $userRole === 'admin' ? 'Administrator' : 'Cashier' ?></span>
                                <span class="badge nt-badge-success rounded-pill small"><i class="bi bi-shield-check me-1"></i>Active</span>
                            </div>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" data-bs-toggle="modal" data-bs-target="#userProfileModal">
                                <i class="bi bi-person-gear text-nt-primary fs-5"></i>
                                <div>
                                    <span class="d-block fw-semibold profile-item-title">My Profile</span>
                                    <small class="text-nt-muted profile-item-sub">Update name &amp; password</small>
                                </div>
                            </button>
                        </li>
                        <?php if ($userRole === 'admin'): ?>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/manage_staff.php">
                                    <i class="bi bi-people text-nt-secondary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold profile-item-title">Manage Staff</span>
                                        <small class="text-nt-muted profile-item-sub">Team accounts &amp; RFID cards</small>
                                    </div>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/iot_monitor.php">
                                    <i class="bi bi-cpu text-nt-primary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold profile-item-title">IoT &amp; Attendance</span>
                                        <small class="text-nt-muted profile-item-sub">Climate graphs &amp; shifts</small>
                                    </div>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/audit_logs.php">
                                    <i class="bi bi-shield-check text-nt-primary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold profile-item-title">Audit &amp; System Logs</span>
                                        <small class="text-nt-muted profile-item-sub">Security &amp; POS receipts</small>
                                    </div>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/backup_recovery.php">
                                    <i class="bi bi-database-gear text-nt-primary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold profile-item-title">Backup &amp; Recovery</span>
                                        <small class="text-nt-muted profile-item-sub">Database snapshots &amp; restore</small>
                                    </div>
                                </a>
                            </li>
                        <?php endif; ?>
                        <?php if (str_contains($currentScript, '/admin/')): ?>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/pos/terminal.php">
                                    <i class="bi bi-calculator text-nt-primary fs-5"></i>
                                    <span class="fw-semibold profile-item-title">Open POS Terminal</span>
                                </a>
                            </li>
                        <?php else: ?>
                            <?php if ($userRole === 'admin'): ?>
                                <li>
                                    <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/dashboard.php">
                                        <i class="bi bi-grid-1x2 text-nt-primary fs-5"></i>
                                        <span class="fw-semibold profile-item-title">Admin Dashboard</span>
                                    </a>
                                </li>
                            <?php endif; ?>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider my-2"></li>
                        <li>
                            <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2 text-danger" href="<?= sanitize($basePath) ?>/auth/logout.php">
                                <i class="bi bi-box-arrow-right fs-5"></i>
                                <span class="fw-semibold">Sign Out</span>
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </aside>

        <!-- Main Content Wrapper for Staff Portal -->
        <div class="app-main-content">
            <!-- Staff Top Bar -->
            <header class="app-topbar d-flex justify-content-between align-items-center gap-2">
                <div class="d-flex align-items-center gap-2 min-w-0 flex-grow-1 overflow-hidden">
                    <!-- Mobile Hamburger Button -->
                    <button type="button" id="sidebarToggleMobile" class="btn btn-sm btn-outline-garden-dark d-lg-none flex-shrink-0" aria-label="Open menu">
                        <i class="bi bi-list fs-5"></i>
                    </button>
                    <!-- Desktop Expand/Collapse Button in Topbar -->
                    <button type="button" id="sidebarToggleDesktopNav" class="btn btn-sm btn-outline-garden-dark d-none d-lg-inline-flex align-items-center justify-content-center flex-shrink-0" title="Toggle Sidebar" aria-label="Toggle Sidebar">
                        <i class="bi bi-layout-sidebar fs-6"></i>
                    </button>
                    <span class="topbar-page-title fw-bold text-nt-dark mb-0 text-truncate"><?= sanitize(preg_replace("/\s*[-–—]\s*Nature's Touch.*$/i", '', (string)($pageTitle ?? "Nature's Touch")) ?: "Nature's Touch") ?></span>
                </div>
                <div class="d-flex align-items-center gap-2 gap-sm-3 flex-shrink-0">
                    <?php if (str_contains($currentScript, '/pos/')): ?>
                        <!-- Focus Mode Quick Button for POS (Desktop; Mobile uses switcher bar button) -->
                        <button type="button" id="topbarFocusModeBtn" onclick="togglePosFocusMode();" class="btn btn-sm btn-garden d-none d-lg-inline-flex align-items-center gap-1 shadow-xs" title="Enter Focus Mode / Fullscreen">
                            <i class="bi bi-arrows-fullscreen"></i>
                            <span>Focus Mode</span>
                        </button>
                    <?php endif; ?>
                    <!-- Philippine Time (PST UTC+8) Live Clock -->
                    <span id="topbarLiveClock" class="nt-clock-pill d-flex align-items-center gap-2 shadow-2xs tabular-nums">
                        <i class="bi bi-clock-fill text-nt-gold"></i>
                        <span id="topbarClockText"><?= date('h:i A') ?></span>
                    </span>
                </div>
            </header>

            <!-- Main Page Content Container -->
            <div class="app-content-body flex-grow-1">

<?php else: ?>
    <!-- Public Navbar for Website Customers -->
    <nav class="navbar navbar-expand-lg navbar-garden sticky-top" aria-label="Primary Navigation">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center gap-2" href="<?= sanitize($basePath) ?>/public/index.php">
                <img src="<?= sanitize(getLogoUrl()) ?>" alt="Nature's Touch" width="42" height="42" class="navbar-logo-img nt-logo-nav">
                <span class="navbar-brand-stack">
                    <span class="navbar-brand-name">Nature's Touch</span>
                    <span class="navbar-brand-sub d-none d-sm-block">Garden Food &amp; Cafe</span>
                </span>
            </a>

            <button class="navbar-toggler border-0" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav" aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
                <i class="bi bi-list text-white fs-2"></i>
            </button>

            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-1">
                    <li class="nav-item">
                        <a class="nav-link <?= $isPublicHome ? 'active' : '' ?>" <?= $isPublicHome ? 'aria-current="page"' : '' ?> href="<?= sanitize($basePath) ?>/public/index.php">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $isPublicMenu ? 'active' : '' ?>" <?= $isPublicMenu ? 'aria-current="page"' : '' ?> href="<?= sanitize($basePath) ?>/public/menu.php">Menu</a>
                    </li>
                    <li class="nav-item mt-2 mt-lg-0 ms-lg-2">
                        <a class="nav-link nav-hotline-pill d-inline-flex align-items-center gap-2" href="tel:09266683360" title="Call for Free Delivery in Bilaran">
                            <i class="bi bi-telephone-fill text-nt-gold"></i>
                            <span class="small fw-semibold tabular-nums">0926 668 3360</span>
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
<?php endif; ?>
