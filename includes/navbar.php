<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/security.php';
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
?>

<?php if ($isStaffPortal): ?>
    <!-- Embedded Fail-Safe Styles for Staff Side Navigation -->
    <style>
        :root {
            --sidebar-w: 250px;
            --sidebar-w-collapsed: 72px;
            --topbar-h: 60px;
            --sidebar-bg: #142911;
            --sidebar-accent: #2D5A27;
            --sidebar-hover: rgba(255, 255, 255, 0.08);
            --sidebar-border: rgba(255, 255, 255, 0.1);
            --content-bg: #FAF8F5;
        }

        body, h1, h2, h3, h4, h5, h6, .card-title, .brand-title, .topbar-page-title, .modal-title, .kpi-value, .kpi-label {
            background-color: transparent;
            font-family: 'Inter', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
        }

        body {
            background-color: var(--content-bg) !important;
            overflow-x: hidden;
            font-family: 'Inter', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif !important;
        }

        /* App Layout Shell */
        .app-layout {
            display: flex;
            min-height: 100vh;
            width: 100%;
            position: relative;
        }

        /* Fixed Left Sidebar */
        .app-sidebar {
            width: var(--sidebar-w);
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            height: 100vh;
            background: linear-gradient(180deg, #12240f 0%, #1a3516 100%);
            color: #ffffff !important;
            display: flex;
            flex-direction: column;
            z-index: 1040;
            box-shadow: 2px 0 16px rgba(0, 0, 0, 0.2);
            transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1), transform 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            overflow: visible !important;
        }

        /* Sidebar Brand */
        .sidebar-brand-wrap {
            height: var(--topbar-h);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 1.25rem;
            border-bottom: 1px solid var(--sidebar-border);
            flex-shrink: 0;
        }
        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            color: #ffffff !important;
            text-decoration: none !important;
            white-space: nowrap;
        }
        .sidebar-brand-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: rgba(135, 169, 107, 0.2);
            color: #87A96B;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            flex-shrink: 0;
            border: 1px solid rgba(135, 169, 107, 0.35);
        }
        .sidebar-logo-img {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid rgba(135, 169, 107, 0.5);
            flex-shrink: 0;
            background: #ffffff;
            box-shadow: 0 2px 6px rgba(0,0,0,0.2);
        }
        .navbar-logo-img {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid rgba(255, 255, 255, 0.6);
            background: #ffffff;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }
        .sidebar-brand-text {
            display: flex;
            flex-direction: column;
            line-height: 1.15;
        }
        .brand-title {
            font-size: 1.05rem;
            font-weight: 700;
            letter-spacing: -0.01em;
            color: #ffffff;
        }
        .brand-subtitle {
            font-size: 0.7rem;
            font-weight: 500;
            color: #87A96B;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .sidebar-toggle-btn {
            background: transparent;
            border: none;
            color: rgba(255, 255, 255, 0.7);
            font-size: 1.15rem;
            cursor: pointer;
            padding: 0.35rem;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s;
        }
        .sidebar-toggle-btn:hover {
            color: #ffffff;
            background: rgba(255, 255, 255, 0.1);
        }
        .sidebar-close-mobile-btn {
            background: transparent;
            border: none;
            color: rgba(255, 255, 255, 0.7);
            font-size: 1.1rem;
            padding: 0.25rem;
        }

        /* Sidebar Navigation */
        .sidebar-nav {
            flex: 1 1 auto;
            overflow-y: auto;
            overflow-x: hidden;
            padding: 1.25rem 0.75rem;
        }
        .sidebar-heading {
            font-size: 0.68rem;
            text-transform: uppercase;
            font-weight: 700;
            letter-spacing: 1px;
            color: rgba(255, 255, 255, 0.45);
            padding: 0 0.75rem 0.6rem;
            white-space: nowrap;
        }
        .sidebar-menu {
            gap: 0.35rem;
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 0.85rem;
            padding: 0.7rem 0.85rem;
            color: rgba(255, 255, 255, 0.8) !important;
            font-weight: 500;
            font-size: 0.92rem;
            border-radius: 10px;
            text-decoration: none !important;
            transition: all 0.2s ease;
            white-space: nowrap;
        }
        .sidebar-link i {
            font-size: 1.2rem;
            width: 24px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: rgba(255, 255, 255, 0.65);
            transition: all 0.2s ease;
        }
        .sidebar-link:hover {
            color: #ffffff !important;
            background: var(--sidebar-hover);
        }
        .sidebar-link:hover i {
            color: #87A96B;
        }
        .sidebar-link.active {
            color: #ffffff !important;
            background: var(--sidebar-accent);
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.2);
        }
        .sidebar-link.active i {
            color: #ffffff;
        }

        /* Sidebar Footer / User Profile & Logout */
        .sidebar-footer {
            padding: 1rem 0.75rem;
            border-top: 1px solid var(--sidebar-border);
            background: rgba(0, 0, 0, 0.2);
            flex-shrink: 0;
            position: relative;
            overflow: visible !important;
        }
        .sidebar-user-card {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.5rem 0.75rem;
            margin-bottom: 0.5rem;
        }
        .user-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: rgba(255, 255, 255, 0.15);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-size: 1.1rem;
            flex-shrink: 0;
            border: 1px solid rgba(255, 255, 255, 0.25);
        }
        .user-meta {
            display: flex;
            flex-direction: column;
            min-width: 0;
            line-height: 1.2;
        }
        .user-name {
            font-size: 0.85rem;
            font-weight: 600;
            color: #ffffff;
        }
        .user-badge {
            font-size: 0.62rem;
            width: fit-content;
            margin-top: 0.2rem;
            letter-spacing: 0.5px;
            padding: 0.2em 0.6em;
        }
        .sidebar-logout-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            padding: 0.6rem;
            border-radius: 8px;
            background: rgba(220, 53, 69, 0.15);
            border: 1px solid rgba(220, 53, 69, 0.35);
            color: #ff99a0 !important;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.2s ease;
            text-decoration: none !important;
            white-space: nowrap;
        }
        .sidebar-logout-btn:hover {
            background: #dc3545;
            color: #ffffff !important;
            border-color: #dc3545;
        }

        /* App Main Content Area */
        .app-main-content {
            flex: 1 1 auto;
            margin-left: var(--sidebar-w);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            transition: margin-left 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            background-color: var(--content-bg);
            width: calc(100% - var(--sidebar-w));
            position: relative;
        }
        .app-topbar {
            height: var(--topbar-h);
            background: #ffffff;
            border-bottom: 1px solid #E2E8F0;
            padding: 0 1.25rem;
            position: sticky;
            top: 0;
            z-index: 1020;
            box-shadow: 0 1px 4px rgba(0,0,0,0.03);
        }
        .topbar-page-title {
            max-width: 260px;
            font-size: 1rem;
            white-space: nowrap;
            overflow: visible !important;
            text-overflow: ellipsis;
        }
        #topbarLiveClock {
            padding: 0.45rem 0.75rem;
            font-size: 0.82rem;
            border-radius: 8px;
            white-space: nowrap;
            flex-shrink: 0;
        }
        @media (max-width: 767.98px) {
            .app-topbar {
                padding: 0 0.75rem !important;
                height: 54px !important;
            }
            .topbar-page-title {
                max-width: 140px !important;
                font-size: 0.88rem !important;
            }
            #topbarLiveClock {
                padding: 0.35rem 0.5rem !important;
                font-size: 0.74rem !important;
            }
            .app-content-body {
                padding: 0.75rem 0.65rem !important;
            }
        }
        .btn-outline-garden-dark {
            color: #1B3817;
            border-color: #CBD5E1;
            background: #ffffff;
        }
        .btn-outline-garden-dark:hover {
            background: #FAF8F5;
            color: #2D5A27;
            border-color: #87A96B;
        }
        .app-content-body {
            padding: 1.5rem;
            flex: 1;
        }

        /* POS Layout Lock - Full viewport fit & zero bottom cut-off */
        body.is-pos-page,
        body:has(.pos-wrapper) {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
        }
        body.is-pos-page .app-main-content,
        body:has(.pos-wrapper) .app-main-content {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
        }
        body.is-pos-page .app-content-body,
        body:has(.pos-wrapper) .app-content-body {
            padding: 0 !important;
            margin: 0 !important;
            height: calc(100vh - var(--topbar-h)) !important;
            max-height: calc(100vh - var(--topbar-h)) !important;
            overflow: hidden !important;
            display: flex !important;
            flex-direction: column !important;
        }
        body.is-pos-page .app-staff-footer,
        body:has(.pos-wrapper) .app-staff-footer {
            display: none !important;
        }

        /* Desktop Collapsed Sidebar State */
        body.sidebar-collapsed .app-sidebar {
            width: var(--sidebar-w-collapsed) !important;
        }
        body.sidebar-collapsed .app-main-content {
            margin-left: var(--sidebar-w-collapsed) !important;
            width: calc(100% - var(--sidebar-w-collapsed)) !important;
        }
        body.sidebar-collapsed .sidebar-brand-text,
        body.sidebar-collapsed .link-text,
        body.sidebar-collapsed .sidebar-heading,
        body.sidebar-collapsed .user-meta,
        body.sidebar-collapsed .logout-text {
            display: none !important;
        }
        body.sidebar-collapsed .sidebar-brand-wrap {
            justify-content: center;
            padding: 0;
        }
        body.sidebar-collapsed .sidebar-brand {
            cursor: pointer;
            justify-content: center;
            width: 100%;
            padding: 0.5rem 0;
        }
        body.sidebar-collapsed .sidebar-logo-img {
            cursor: pointer;
            transition: transform 0.28s cubic-bezier(0.34, 1.56, 0.64, 1), box-shadow 0.25s ease;
        }
        body.sidebar-collapsed .sidebar-brand:hover .sidebar-logo-img {
            transform: scale(1.18) rotate(8deg);
            box-shadow: 0 0 16px rgba(135, 169, 107, 0.8);
        }
        body.sidebar-collapsed .sidebar-toggle-btn {
            display: none !important;
        }
        body.sidebar-collapsed .sidebar-link {
            justify-content: center;
            padding: 0.75rem 0;
        }
        body.sidebar-collapsed .sidebar-footer {
            padding: 0.6rem 0.35rem !important;
        }
        body.sidebar-collapsed .btn-sidebar-user {
            justify-content: center !important;
            padding: 0.35rem 0 !important;
            border: none !important;
            background: transparent !important;
        }
        body.sidebar-collapsed .btn-sidebar-user .user-meta,
        body.sidebar-collapsed .btn-sidebar-user .sidebar-user-chevron {
            display: none !important;
        }

        /* Sidebar Bottom Left User Profile Dropup Styles */
        .btn-sidebar-user {
            background: rgba(255, 255, 255, 0.08);
            border: 1px solid rgba(255, 255, 255, 0.15);
            color: #ffffff;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            text-decoration: none !important;
        }
        .btn-sidebar-user:hover,
        .btn-sidebar-user:focus {
            background: rgba(255, 255, 255, 0.16);
            border-color: rgba(135, 169, 107, 0.6);
            color: #ffffff;
        }
        .user-profile-dropup {
            position: relative;
            overflow: visible !important;
        }
        .user-profile-dropup .dropdown-menu {
            position: absolute !important;
            bottom: 100% !important;
            top: auto !important;
            left: 0 !important;
            right: auto !important;
            transform: none !important;
            min-width: 230px !important;
            width: 100% !important;
            margin-bottom: 0.6rem !important;
            z-index: 1070 !important;
            box-shadow: 0 12px 36px rgba(0, 0, 0, 0.35);
            border-radius: 12px !important;
            animation: slideUpMenu 0.22s cubic-bezier(0.16, 1, 0.3, 1) forwards;
            transform-origin: bottom left;
        }
        /* When sidebar is collapsed (72px), float menu cleanly to the right */
        body.sidebar-collapsed .user-profile-dropup .dropdown-menu {
            position: fixed !important;
            bottom: 12px !important;
            left: calc(var(--sidebar-w-collapsed) + 8px) !important;
            top: auto !important;
            right: auto !important;
            transform: none !important;
            min-width: 240px !important;
            width: auto !important;
            margin: 0 !important;
            z-index: 1070 !important;
            box-shadow: 4px 8px 30px rgba(0, 0, 0, 0.35) !important;
            border-radius: 12px !important;
        }
        @keyframes slideUpMenu {
            from {
                opacity: 0;
                transform: translateY(8px) scale(0.97);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* Mobile & Tablet Drawer Mode (< 992px) */
        @media (max-width: 991.98px) {
            .app-sidebar {
                transform: translateX(-100%);
                width: 270px !important;
                z-index: 1060;
            }
            .app-sidebar.show-mobile {
                transform: translateX(0) !important;
            }
            .app-main-content,
            body.sidebar-collapsed .app-main-content {
                margin-left: 0 !important;
                width: 100% !important;
            }
            body.sidebar-mobile-open {
                overflow: hidden !important;
            }
            .sidebar-backdrop {
                display: none;
                position: fixed;
                inset: 0;
                background: rgba(0, 0, 0, 0.5);
                backdrop-filter: blur(2px);
                z-index: 1050;
                opacity: 0;
                transition: opacity 0.25s ease;
            }
            .sidebar-backdrop.show {
                display: block;
                opacity: 1;
            }
            .app-topbar {
                padding: 0 1rem;
            }
            .app-content-body {
                padding: 1rem;
            }
        }

        /* POS Focus Mode & Fullscreen Overrides */
        body.pos-focus-active .app-sidebar,
        body.pos-focus-active .sidebar-backdrop,
        body.pos-focus-active .app-topbar,
        body.pos-focus-active .app-staff-footer {
            display: none !important;
        }
        body.pos-focus-active .app-main-content,
        body.pos-focus-active.sidebar-collapsed .app-main-content {
            margin-left: 0 !important;
            width: 100vw !important;
            max-width: 100vw !important;
            min-height: 100vh !important;
        }
        body.pos-focus-active .app-content-body {
            padding: 0 !important;
        }
        body.pos-focus-active .pos-wrapper {
            height: 100vh !important;
            max-height: 100vh !important;
        }
        body.pos-focus-active .pos-focus-exit-bar {
            display: flex !important;
        }
        @media (min-width: 768px) {
            body.pos-focus-active .pos-container {
                flex-direction: row !important;
                height: calc(100vh - 46px) !important;
            }
            body.pos-focus-active .pos-left-panel {
                flex: 0 0 58% !important;
                max-width: 58% !important;
                display: flex !important;
                border-right: 1px solid var(--nt-border) !important;
            }
            body.pos-focus-active .pos-right-panel {
                flex: 0 0 42% !important;
                max-width: 42% !important;
                display: flex !important;
            }
            body.pos-focus-active .pos-mobile-nav {
                display: none !important;
            }
        }
        @media (max-width: 767.98px) {
            body.pos-focus-active .pos-wrapper {
                height: auto !important;
                max-height: none !important;
                min-height: 100vh !important;
                overflow: visible !important;
            }
            body.pos-focus-active .pos-container {
                flex-direction: column !important;
                height: auto !important;
                overflow: visible !important;
            }
            body.pos-focus-active .pos-left-panel,
            body.pos-focus-active .pos-right-panel {
                flex: 0 0 100% !important;
                max-width: 100% !important;
                width: 100% !important;
                height: auto !important;
                border-right: none !important;
            }
            body.pos-focus-active .pos-left-scroll,
            body.pos-focus-active .pos-cart-scroll {
                max-height: none !important;
                overflow-y: visible !important;
            }
            body.pos-focus-active .pos-right-footer {
                position: sticky !important;
                bottom: 0 !important;
                z-index: 20 !important;
                box-shadow: 0 -4px 16px rgba(0,0,0,0.08) !important;
                background: #ffffff !important;
            }
            body.pos-focus-active #btnMobileFocusMode {
                display: none !important;
            }
            body.pos-focus-active .pos-focus-exit-bar {
                padding: 0.4rem 0.75rem !important;
            }
            body.pos-focus-active .pos-focus-exit-bar .badge-focus,
            body.pos-focus-active .pos-focus-exit-bar #posFocusClock {
                display: none !important;
            }
        }
    </style>

    <!-- Staff Sidebar Portal Layout -->
    <div class="app-layout">
        <!-- Sidebar Backdrop Overlay for Mobile / Tablet -->
        <div id="sidebarBackdrop" class="sidebar-backdrop"></div>

        <!-- Collapsible Side Navigation Bar -->
        <aside id="appSidebar" class="app-sidebar" aria-label="Main Navigation">
            <!-- Sidebar Header & Brand -->
            <div class="sidebar-brand-wrap">
                <a class="sidebar-brand d-flex align-items-center" id="sidebarBrandLink" href="<?= $role === 'admin' ? sanitize($basePath) . '/admin/dashboard.php' : sanitize($basePath) . '/pos/terminal.php' ?>" title="Nature's Touch">
                    <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="38" height="38" class="sidebar-logo-img" id="sidebarLogoImg" style="width: 38px !important; height: 38px !important; max-width: 38px !important; max-height: 38px !important; border-radius: 50% !important; object-fit: cover !important; flex-shrink: 0;">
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

            <!-- Navigation Links (Home and Menu removed as requested) -->
            <nav class="sidebar-nav">
                <div class="sidebar-heading">Navigation</div>
                <ul class="nav flex-column sidebar-menu">
                    <?php if ($role === 'admin'): ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/dashboard.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/dashboard.php">
                                <i class="bi bi-grid-1x2-fill"></i>
                                <span class="link-text">Dashboard</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/pos/terminal.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/pos/terminal.php">
                                <i class="bi bi-calculator-fill"></i>
                                <span class="link-text">POS Terminal</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_menu.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_menu.php">
                                <i class="bi bi-journal-bookmark-fill"></i>
                                <span class="link-text">Manage Menu</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_gallery.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_gallery.php">
                                <i class="bi bi-images"></i>
                                <span class="link-text">Manage Gallery</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/manage_staff.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/manage_staff.php">
                                <i class="bi bi-people-fill"></i>
                                <span class="link-text">Manage Staff</span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/audit_logs.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/admin/audit_logs.php">
                                <i class="bi bi-shield-check"></i>
                                <span class="link-text">Audit &amp; Logs</span>
                            </a>
                        </li>
                    <?php elseif ($role === 'cashier'): ?>
                        <li class="nav-item">
                            <a class="nav-link sidebar-link <?= str_contains($currentScript, '/pos/terminal.php') ? 'active' : '' ?>" href="<?= sanitize($basePath) ?>/pos/terminal.php">
                                <i class="bi bi-calculator-fill"></i>
                                <span class="link-text">POS Terminal</span>
                            </a>
                        </li>
                    <?php endif; ?>
                </ul>
            </nav>

            <!-- Bottom Left Section: User Profile Dropup Component -->
            <div class="sidebar-footer">
                <div class="dropup user-profile-dropup w-100">
                    <button class="btn btn-sidebar-user w-100 d-flex align-items-center justify-content-between p-2 rounded-3 border-0" type="button" id="sidebarUserProfileBtn" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" title="Account &amp; Profile Settings">
                        <div class="d-flex align-items-center gap-2 overflow-hidden">
                            <div class="user-avatar" id="sidebarAvatarInitial" style="width: 36px; height: 36px; border-radius: 50%; background: linear-gradient(135deg, #2D5A27 0%, #142911 100%); color: #ffffff; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 0.85rem; border: 2px solid #87A96B; flex-shrink: 0;">
                                <?= sanitize($userInitials) ?>
                            </div>
                            <div class="user-meta text-start overflow-hidden">
                                <span class="user-name text-white fw-bold text-truncate d-block" id="sidebarUserFullName" style="font-size: 0.85rem; line-height: 1.2;"><?= sanitize($userFullName) ?></span>
                                <span class="user-badge badge bg-<?= $userRole === 'admin' ? 'success' : 'secondary' ?>-subtle text-<?= $userRole === 'admin' ? 'success' : 'secondary' ?> text-uppercase fw-semibold" style="font-size: 0.62rem; padding: 0.15em 0.5em; width: fit-content;"><?= sanitize($roleBadge) ?></span>
                            </div>
                        </div>
                        <i class="bi bi-chevron-up text-white-50 small sidebar-user-chevron ms-1"></i>
                    </button>
                    <ul class="dropdown-menu shadow-lg border-0 user-profile-menu mb-2" aria-labelledby="sidebarUserProfileBtn" style="min-width: 230px; border-radius: 12px; padding: 0.6rem;">
                        <li class="px-3 py-2 border-bottom mb-2 bg-light rounded-3">
                            <div class="d-flex align-items-center gap-2">
                                <div class="modal-profile-avatar" id="dropdownAvatarInitial" style="width: 36px; height: 36px; border-radius: 50%; background: #2D5A27; color: white; display: flex; align-items: center; justify-content: center; font-size: 0.9rem; font-weight: bold; border: 2px solid #87A96B; flex-shrink: 0;">
                                    <?= sanitize($userInitials) ?>
                                </div>
                                <div class="overflow-hidden">
                                    <div class="fw-bold text-nt-dark text-truncate" id="dropdownUserFull"><?= sanitize($userFullName) ?></div>
                                    <div class="text-muted small">@<?= sanitize($userLoginName) ?></div>
                                </div>
                            </div>
                            <div class="mt-2 d-flex align-items-center gap-1">
                                <span class="badge bg-nt-primary rounded-pill small"><?= $userRole === 'admin' ? 'Administrator' : 'Cashier' ?></span>
                                <span class="badge bg-success-subtle text-success small"><i class="bi bi-shield-check me-1"></i>Active</span>
                            </div>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" data-bs-toggle="modal" data-bs-target="#userProfileModal">
                                <i class="bi bi-person-gear text-nt-primary fs-5"></i>
                                <div>
                                    <span class="d-block fw-semibold" style="font-size: 0.88rem;">My Profile</span>
                                    <small class="text-muted" style="font-size: 0.72rem;">Update name &amp; password</small>
                                </div>
                            </button>
                        </li>
                        <?php if ($userRole === 'admin'): ?>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/manage_staff.php">
                                    <i class="bi bi-people text-nt-secondary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold" style="font-size: 0.88rem;">Manage Staff</span>
                                        <small class="text-muted" style="font-size: 0.72rem;">Team accounts &amp; roles</small>
                                    </div>
                                </a>
                            </li>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/audit_logs.php">
                                    <i class="bi bi-shield-check text-nt-primary fs-5"></i>
                                    <div>
                                        <span class="d-block fw-semibold" style="font-size: 0.88rem;">Audit &amp; System Logs</span>
                                        <small class="text-muted" style="font-size: 0.72rem;">Security &amp; POS receipts</small>
                                    </div>
                                </a>
                            </li>
                        <?php endif; ?>
                        <?php if (str_contains($currentScript, '/admin/')): ?>
                            <li>
                                <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/pos/terminal.php">
                                    <i class="bi bi-calculator text-success fs-5"></i>
                                    <span>Open POS Terminal</span>
                                </a>
                            </li>
                        <?php else: ?>
                            <?php if ($userRole === 'admin'): ?>
                                <li>
                                    <a class="dropdown-item d-flex align-items-center gap-2 py-2 rounded-2" href="<?= sanitize($basePath) ?>/admin/dashboard.php">
                                        <i class="bi bi-grid-1x2 text-success fs-5"></i>
                                        <span>Admin Dashboard</span>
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
            <!-- Staff Top Bar (Responsive across desktop, tablet, and phone) -->
            <header class="app-topbar d-flex justify-content-between align-items-center">
                <div class="d-flex align-items-center gap-2">
                    <!-- Mobile Hamburger Button -->
                    <button type="button" id="sidebarToggleMobile" class="btn btn-sm btn-outline-garden-dark d-lg-none" aria-label="Open menu">
                        <i class="bi bi-list fs-5"></i>
                    </button>
                    <!-- Desktop Expand/Collapse Button in Topbar -->
                    <button type="button" id="sidebarToggleDesktopNav" class="btn btn-sm btn-outline-garden-dark d-none d-lg-inline-flex" title="Toggle Sidebar">
                        <i class="bi bi-layout-sidebar fs-6"></i>
                    </button>
                    <span class="topbar-page-title fw-bold text-nt-dark mb-0 text-truncate"><?= sanitize($pageTitle ?? 'Nature\'s Touch') ?></span>
                </div>
                <div class="d-flex align-items-center gap-2 gap-sm-3">
                    <?php if (str_contains($currentScript, '/pos/')): ?>
                        <!-- Focus Mode Quick Button for POS -->
                        <button type="button" id="topbarFocusModeBtn" onclick="togglePosFocusMode();" class="btn btn-sm btn-garden d-inline-flex align-items-center gap-1 shadow-xs" title="Enter Focus Mode / Fullscreen">
                            <i class="bi bi-arrows-fullscreen"></i>
                            <span class="d-none d-sm-inline">Focus Mode</span>
                        </button>
                    <?php endif; ?>
                    <!-- Correct Philippine Time (PST UTC+8) Live Clock -->
                    <span id="topbarLiveClock" class="badge bg-light text-nt-dark border d-flex align-items-center gap-1 shadow-2xs">
                        <i class="bi bi-clock-fill text-nt-secondary"></i>
                        <span id="topbarClockText"><?= date('h:i A') ?></span>
                    </span>
                </div>
            </header>

            <!-- Main Page Content Container -->
            <div class="app-content-body flex-grow-1">

<?php else: ?>
    <!-- Public Navbar for Website Customers -->
    <nav class="navbar navbar-expand-lg navbar-garden sticky-top">
        <div class="container">
            <a class="navbar-brand d-flex align-items-center" href="<?= sanitize($basePath) ?>/public/index.php">
                <img src="<?= sanitize($basePath) ?>/assets/images/logo.png" alt="Nature's Touch" width="40" height="40" class="navbar-logo-img me-2" style="width: 40px !important; height: 40px !important; max-width: 40px !important; max-height: 40px !important; border-radius: 50% !important; object-fit: cover !important; flex-shrink: 0;">
                <span class="fw-bold text-white">Nature's Touch</span>
            </a>
            
            <button class="navbar-toggler border-white" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <i class="bi bi-list text-white fs-2"></i>
            </button>
            
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto align-items-lg-center">
                    <li class="nav-item">
                        <a class="nav-link text-white" href="<?= sanitize($basePath) ?>/public/index.php">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link text-white" href="<?= sanitize($basePath) ?>/public/menu.php">Menu</a>
                    </li>
                    <li class="nav-item mt-2 mt-lg-0 ms-lg-2">
                        <a class="nav-link text-white d-inline-flex align-items-center gap-1 bg-white bg-opacity-10 px-3 py-1 rounded-pill" href="tel:09266683360" title="Call for Free Delivery in Bilaran">
                            <i class="bi bi-telephone-fill text-warning"></i>
                            <span class="small fw-semibold">0926 668 3360</span>
                        </a>
                    </li>
                    <li class="nav-item mt-2 mt-lg-0 ms-lg-2">
                        <a class="btn btn-sm btn-outline-light d-inline-flex align-items-center gap-1 px-3 py-1 rounded-pill" href="<?= sanitize($basePath) ?>/auth/login.php">
                            <i class="bi bi-person-lock"></i>
                            <span>Staff Portal</span>
                        </a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>
<?php endif; ?>
