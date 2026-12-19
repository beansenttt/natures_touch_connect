# Nature's Touch Connect — PHP MVC Architecture & Live Code Locator

> **Purpose:** Complete Model-View-Controller (MVC) code map for VS Code, GitHub, cPanel, and live capstone panel walkthroughs. Every visible screen, API endpoint, security defense, offline PWA worker, IoT handler, and automated backup job maps directly to its exact `app/` MVC file and verified line numbers.

---

## 1. Real MVC Directory Structure (`app/`)

All application logic lives inside **`app/`** (web-blocked with `403 Forbidden` via `app/.htaccess` and root `.htaccess`), while root URL folders (`public/`, `auth/`, `pos/`, `admin/`, `api/`) act as thin 4-line route entrypoints so every live URL and ESP32 hardware endpoint remains 100% stable:

```text
natures-touch-connect/
├── app/                          # Core MVC Application (403 Forbidden to direct HTTP access)
│   ├── .htaccess                 # Require all denied
│   ├── bootstrap.php             # Central autoloader & NT_ROOT / NT_APP_DIR constants
│   ├── Core/                     # Framework & Security Primitives
│   │   ├── Database.php          # PDO Singleton (native prepared statements)
│   │   ├── Security.php          # Sessions, RBAC, CSRF, XSS, CSV safety, Brute-Force, Audit Logs
│   │   ├── RateLimiter.php       # File-backed API & login rate limiting
│   │   └── View.php              # Clean MVC View::render() template engine
│   ├── Models/                   # Domain & Data Engines
│   │   ├── InventoryModel.php    # 113 Cafe Ingredients, row-locked stock updates & void restore
│   │   ├── BackupModel.php       # Pure-PHP PDO SQL dump/restore, IoT shield & Auto-Backup engine
│   │   └── IoTModel.php          # ESP32 X-IOT-KEY auth, DHT22 climate & RC522 RFID attendance
│   ├── Controllers/              # Request Handling & Business Logic (11 Controller Classes)
│   │   ├── PublicController.php        # home(), menu()
│   │   ├── AuthController.php          # login(), logout()
│   │   ├── PosController.php           # terminal(), checkoutApi(), voidOrderApi(), recentOrdersApi(), ordersSearchApi(), menuDataApi(), csrfRefreshApi()
│   │   ├── AdminDashboardController.php# index() (KPIs, charts, date filters, sales CSV)
│   │   ├── AdminMenuController.php     # index(), toggleItemApi()
│   │   ├── AdminInventoryController.php# index() (113 ingredients, stock in/out, spoilage, CSV)
│   │   ├── AdminGalleryController.php  # index() (photo upload/CRUD)
│   │   ├── AdminStaffController.php    # index(), updateProfileApi() (staff CRUD & RFID cards)
│   │   ├── AdminAuditController.php    # index() (audit trail & receipt logs)
│   │   ├── AdminBackupController.php   # index(), autoBackupTickApi()
│   │   └── IoTController.php           # monitorPage(), statusApi(), environmentApi(), attendanceApi(), adminDataApi()
│   └── Views/                    # Pure HTML/PHP Presentation Templates
│       ├── layouts/              # header.php, navbar.php, footer.php
│       ├── public/               # home.view.php, menu.view.php
│       ├── auth/                 # login.view.php
│       ├── pos/                  # terminal.view.php
│       └── admin/                # dashboard, manage_menu, manage_inventory, manage_gallery, manage_staff, iot_monitor, audit_logs, backup_recovery (.view.php)
├── public/, auth/, pos/, admin/, api/  # Thin 4-line route entrypoints delegating to Controllers
├── config/, includes/                  # 2-line backward-compatibility shims pointing to app/
├── assets/                             # CSS (style.css), JS (pos.js, pos-offline.js, dashboard.js, iot_monitor.js), images
├── manifest.webmanifest & sw.js        # Offline-Capable POS Mode (PWA + Background Sync)
├── cli/auto_backup.php                 # Strictly CLI-only cPanel Cron Runner (HTTP 403 blocked)
├── schema/                             # database_setup.sql + migrations/001..006
├── backups/                            # Protected SQL Snapshot Vault (HTTP 403 blocked)
└── iot/natures_touch_esp32/            # ESP32 DHT22 + RC522 RFID firmware (gitignored secrets.h)
```

---

## 2. Exact Feature → MVC File & Line Lookup

### Core & Security (`app/Core/`, `.htaccess`)
| Capability | Exact MVC File & Line |
| :--- | :--- |
| **PDO Singleton & SQLi Prevention (`ATTR_EMULATE_PREPARES => false`)** | `app/Core/Database.php` (L7, L34, L79) |
| **Hardened Sessions, Security Headers & CSP (`worker-src 'self'`)** | `app/Core/Security.php` (L23, L74–L84) |
| **CSRF Token Generation & `hash_equals()` Validation** | `app/Core/Security.php` (L87–L94) |
| **RBAC Guards (`requireAuth`, `requireApiAuth`)** | `app/Core/Security.php` (L178–L203) |
| **XSS & CSV Formula Neutralization (`sanitize`, `safeJsonForHtml`, `csvSafeCell`)** | `app/Core/Security.php` (L232–L251) |
| **Brute-Force Lockout & Audit Trail** | `app/Core/Security.php` (L333, L613), `app/Core/RateLimiter.php` |
| **MVC Template Renderer (`View::render`)** | `app/Core/View.php` (L11) |
| **Apache HTTPS Redirect & `403 Forbidden` on `app/`, `cli/`, `.env`, `backups/`** | `.htaccess` (L22–L65), `app/.htaccess`, `cli/.htaccess` |

### Controllers & Views (`app/Controllers/`, `app/Views/`)
| Feature on Screen | Controller (Logic) | View (HTML/UI) |
| :--- | :--- | :--- |
| **Public Home, Live Climate Pill & Featured Favorites** | `app/Controllers/PublicController.php` (`home()` L8) | `app/Views/public/home.view.php` |
| **Public Live Menu, Category Tabs & Drink Sizes** | `app/Controllers/PublicController.php` (`menu()` L40) | `app/Views/public/menu.view.php` |
| **Discreet Bottom-Right `🔒 Staff` Link & Mobile Sidebar** | — | `app/Views/layouts/footer.php`, `app/Views/layouts/navbar.php` |
| **Staff Login (`password_verify`, `session_regenerate_id`) & Logout** | `app/Controllers/AuthController.php` (`login()` L8, L66, L72; `logout()` L121) | `app/Views/auth/login.view.php` |
| **POS Terminal, Atomic Checkout & Idempotency Key** | `app/Controllers/PosController.php` (`terminal()` L10, `checkoutApi()` L85, L266) | `app/Views/pos/terminal.view.php`, `assets/js/pos.js` |
| **Admin-Approved Void / Refund (Password or RFID) & Stock Restore** | `app/Controllers/PosController.php` (`voidOrderApi()` L610, L789) | `app/Views/pos/terminal.view.php` |
| **Offline-Capable POS Mode (PWA + IndexedDB + Background Sync)** | `app/Controllers/PosController.php` (`csrfRefreshApi()`) | `manifest.webmanifest`, `sw.js`, `assets/js/pos-offline.js` |
| **Admin Analytics Dashboard, Top 10, Peak Hours & Sales CSV** | `app/Controllers/AdminDashboardController.php` (`index()` L8, L82, L201, L233) | `app/Views/admin/dashboard.view.php`, `assets/js/dashboard.js` |
| **Menu CRUD, Categories, Drink Variants & Featured Toggle** | `app/Controllers/AdminMenuController.php` (`index()`, `toggleItemApi()`) | `app/Views/admin/manage_menu.view.php` |
| **Inventory & Stocks (113 Cafe Ingredients across 14 Sections)** | `app/Controllers/AdminInventoryController.php` (`index()` L8, L113, L131, L253) | `app/Views/admin/manage_inventory.view.php` |
| **Gallery Management, Staff & RFID Binding, Audit Logs** | `AdminGalleryController.php`, `AdminStaffController.php`, `AdminAuditController.php` | `app/Views/admin/manage_gallery`, `manage_staff`, `audit_logs` |
| **Backup, Recovery, Live IoT Shield & Automated Scheduled Backups** | `app/Controllers/AdminBackupController.php` (`index()` L8, L74, L107, L217, L247; `autoBackupTickApi()` L287) | `app/Views/admin/backup_recovery.view.php`, `cli/auto_backup.php` |
| **ESP32 IoT Climate & Contactless RFID Attendance** | `app/Controllers/IoTController.php` (`monitorPage()` L8, `statusApi()` L91, `environmentApi()` L127, `attendanceApi()` L203, `adminDataApi()` L386) | `app/Views/admin/iot_monitor.view.php`, `iot/natures_touch_esp32/` |

### Models (`app/Models/`)
- **`app/Models/InventoryModel.php`**: `ensureEnhancedSchema()` (L10), `adjustMenuItemStock()` (L101), `restoreOrderStockOnce()` (L193), `getIngredientInventorySummary()` (L239), `adjustIngredientStock()` (L293)
- **`app/Models/BackupModel.php`**: `generateSqlBackup()` (L77), `saveServerBackupSnapshot()` (L165), `NT_IOT_PROTECTED_TABLES` (L361), `restoreSqlBackup()` (L388), `pruneOldAutoBackups()` (L556), `runAutomatedBackup()` (L584)
- **`app/Models/IoTModel.php`**: `requireIotDeviceAuth()` (L56), `normalizeRfidUid()` (L93), `getLatestEnvironmentReading()` (L262)
