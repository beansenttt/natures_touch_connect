# Nature's Touch Connect — Modular Layered Architecture (MVC-Aligned Code Map)

> **Purpose:** Instant architectural & line-by-line guide for developers, groupmates, and live panel walkthroughs. Every visible UI feature, API endpoint, security defense, PWA offline worker, IoT handler, and automated backup job is mapped directly to its exact file and line numbers.

---

## 1. Layered Architecture Overview (MVC Mapping)

Nature's Touch Connect uses a **Modular Layered Web Architecture** optimized for PHP 8 + MySQL (XAMPP & Namecheap cPanel shared hosting) with clear separation of concerns:

| MVC Role | Project Folders / Files | Responsibility |
| :--- | :--- | :--- |
| **View / Presentation Layer** | `public/`, `pos/`, `admin/`, `auth/`, `includes/`, `assets/` | Customer storefront, POS terminal UI, Admin modules, shared sidebar/navbar/footer, responsive CSS & client JS. |
| **Controller / API Layer** | `api/*.php` | JSON REST endpoints for POS checkout, voids, CSRF heartbeat, live menu/order search, ESP32 telemetry & RFID attendance, and scheduled backup ticks. |
| **Model / Service Layer** | `config/*.php` | Reusable domain engines: PDO Singleton (`database.php`), Auth/RBAC/CSRF/XSS/Audit (`security.php`), Rate Limiting (`rate_limiter.php`), Inventory & Stock Transactions (`inventory.php`), Backup/Restore & Scheduler (`backup.php`), IoT Helpers (`iot.php`). |
| **Offline PWA & Sync Layer** | `manifest.webmanifest`, `sw.js`, `assets/js/pos-offline.js` | Installable PWA manifest, Service Worker cache & Background Sync (`nt-pos-sync`), IndexedDB durable offline order queue, sequential auto-sync. |
| **Automation / CLI Layer** | `cli/auto_backup.php` | Strictly CLI-only cron runner (`403 Forbidden` over HTTP) for unattended Namecheap cPanel / Task Scheduler database backups. |
| **Data & Schema Layer** | `schema/`, `backups/` | Base SQL (`database_setup.sql`), versioned migrations (`001`–`006`), and `.htaccess`-protected SQL snapshot vault. |
| **IoT Hardware Layer** | `iot/natures_touch_esp32/` | ESP32 firmware (`natures_touch_esp32.ino` + gitignored `secrets.h`) driving DHT22 climate sensor + RC522 RFID reader. |
| **Quality Assurance Layer** | `run_tests.py`, `tests/` | Isolated 125-test automated suite with zero operational DB drift verification. |

---

## 2. Exact Feature → File & Line Locator

### Public Storefront (`public/`, `includes/`)
- **Live Garden Climate Pill (ESP32 DHT22):** `public/index.php` (L15)
- **Featured Favorites Query (`is_featured DESC`):** `public/index.php` (L23)
- **Public Menu, Categories & Drink Sizes:** `public/menu.php` (L11–L71)
- **Discreet Bottom-Right `🔒 Staff` Portal Link:** `includes/footer.php` (L193)
- **PWA Manifest & Theme Meta Tags:** `includes/header.php` (L16–L22)
- **Role-Aware Admin Sidebar & Mobile Drawer (with Account → Profile / Sign Out):** `includes/navbar.php` (L41–L143)

### Authentication, RBAC & Security (`auth/`, `config/`, `.htaccess`)
- **PDO Native Prepared Statements (`ATTR_EMULATE_PREPARES => false`):** `config/database.php` (L7, L34, L79)
- **Hardened Sessions, Security Headers & CSP (`worker-src 'self'`):** `config/security.php` (L23, L74–L84)
- **CSRF Token Generation & `hash_equals()` Verification:** `config/security.php` (L87–L94)
- **Role-Based Guards (`requireAuth`, `requireApiAuth`):** `config/security.php` (L178–L203)
- **XSS & CSV Formula Sanitization (`sanitize`, `safeJsonForHtml`, `csvSafeCell`):** `config/security.php` (L232–L251)
- **Brute-Force Lockout & Audit Trail:** `config/security.php` (L333–L381, L613), `config/rate_limiter.php` (L70–L151)
- **Login Verification (`password_verify`, `session_regenerate_id`):** `auth/login.php` (L26, L63, L69)
- **Logout + PWA Runtime Cache Purge (`CLEAR_POS_CACHE`):** `auth/logout.php` (L10–L35), `auth/login.php` (L247)
- **Apache HTTPS Redirect & `403 Forbidden` Directory/File Firewall:** `.htaccess` (L22–L65)

### Point-of-Sale Terminal & Offline PWA Mode (`pos/`, `api/`, `sw.js`, `assets/js/`)
- **POS Terminal UI, Offline Banner, Connectivity Pill & Queue Modal:** `pos/terminal.php` (L81–L120, L492–L525, L590–L596)
- **PWA App Manifest:** `manifest.webmanifest`
- **Service Worker (Static/Runtime Cache, Logout Purge & Background Sync `nt-pos-sync`):** `sw.js` (L13–L14, L61–L62, L197–L297)
- **IndexedDB Durable Queue, Sequential Auto-Sync & Install Prompt:** `assets/js/pos-offline.js` (L41, L189, L249, L580, L605)
- **Authenticated CSRF Refresh Heartbeat (for Offline Reconnect Sync):** `api/pos_csrf.php` (L18–L27)
- **POS Cart, Discounts, Hold Orders, Offline Checkout Queue & Stock Offsets:** `assets/js/pos.js` (L417–L455, L1003–L1105)
- **Atomic Server Checkout (`beginTransaction`, Idempotency Key, Server Discount Math):** `api/pos_checkout.php` (L36–L97, L198–L470)
- **Void / Refund with Admin Password or RFID Approval & Stock Restore:** `api/order_void.php` (L78–L183)

### Inventory & Stocks (`admin/manage_inventory.php`, `config/inventory.php`)
- **113 Official Cafe Ingredients (14 Sections) Migration & Seed:** `schema/migrations/006_ingredient_inventory.php` (L12–L32)
- **Transactional Stock Engine (Row Locks + Idempotent Void Restore):** `config/inventory.php` (L101, L193, L239, L293)
- **Stock In/Out (AM/PM), Spoilage, Bulk Restock Low & CSV Exports:** `admin/manage_inventory.php` (L21, L109–L249)

### Admin Analytics, Menu, Gallery, Staff & Audit (`admin/`)
- **Dashboard Date Filters, Sales CSV, Top 10, Peak Hours & Climate-vs-Sales:** `admin/dashboard.php` (L78, L197–L294), `assets/js/dashboard.js` (L36–L219)
- **Menu CRUD, Categories, Drink Size Variants & Featured Star Toggle:** `admin/manage_menu.php` (L121, L134, L179)
- **Gallery Image Upload & Validation:** `admin/manage_gallery.php` (L25–L118)
- **Staff Accounts & RFID Card UID Binding:** `admin/manage_staff.php` (L15–L65)
- **System Audit Trail & POS Transaction Exports:** `admin/audit_logs.php` (L17–L78)

### Automated Backups & Recovery (`config/backup.php`, `cli/`, `api/`, `admin/backup_recovery.php`)
- **Pure-PHP PDO SQL Dump & Safe Restore with Live IoT Shield:** `config/backup.php` (L77, L165, L354, L381)
- **Automated Backup Schedule, File Lock & Retention Pruning (`auto_*` only):** `config/backup.php` (L451–L645)
- **CLI Cron Runner (Strictly CLI-Only, HTTP 403 Blocked):** `cli/auto_backup.php` (L13–L35), `cli/.htaccess`
- **Opportunistic In-App Auto-Backup Tick (15-min Staff Heartbeat):** `api/auto_backup_tick.php` (L20–L45), `includes/footer.php` (L480–L492)
- **Admin Backup & Recovery Center + Schedule Controls + cPanel Cron Command:** `admin/backup_recovery.php` (L70–L255, L368–L475)

### ESP32 IoT Telemetry & Contactless RFID Attendance (`iot/`, `api/`, `admin/iot_monitor.php`)
- **ESP32 Firmware (DHT22 + RC522 RFID + `X-IOT-KEY` from gitignored `secrets.h`):** `iot/natures_touch_esp32/natures_touch_esp32.ino` (L9–L41, L539, L693, L759)
- **IoT Climate & Attendance APIs:** `api/iot_environment.php` (L18, L56), `api/iot_attendance.php` (L18, L30, L115–L174)
- **Admin IoT & Attendance Monitor:** `admin/iot_monitor.php` (L26–L270)
