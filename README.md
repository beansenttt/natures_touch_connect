# Nature's Touch Connect

Web app, POS system, inventory management, and ESP32 IoT suite for Nature's Touch Garden Food & Cafe built with PHP and MySQL.

## Features
- **Public Website:** Landing page with live ESP32 Garden Climate status, curated featured favorites, gallery showcase, and responsive filterable menu
- **POS Terminal:** Dine-In/Take-Out & Table #, drink size variants, per-item notes/modifiers, structured discounts (Senior/PWD 20%, Promo 10%, Custom), Hold/Park orders, Cash & GCash (with Ref #), 58mm/80mm thermal receipt print/reprint, and Admin-approved Void/Refund
- **Inventory & Stocks:** Cafe ingredients & supplies checklist across 14 sections (113 seeded SKUs), AM/PM shift Stock In/Out, spoilage logs, section summary, low-stock alerts, and CSV exports
- **Admin Dashboard & Menu Management:** Custom date-range sales reports, Sales CSV export, top sellers, category breakdown, peak order hours, IoT climate-vs-sales insight, category & variant CRUD, and homepage featured curation
- **IoT & RFID Attendance:** Live ESP32 DHT22 temperature/humidity telemetry and RC522 contactless staff attendance monitoring
- **In-App Backup & Recovery:** Pure-PHP SQL backup snapshots, selective/full downloads, and password-verified restore with automatic pre-restore safety snapshots and IoT data preservation

## Local Setup (XAMPP)
1. Place this folder inside `htdocs` (e.g., `C:\xampp\htdocs\natures-touch-connect`).
2. Start **Apache** and **MySQL** in XAMPP.
3. Open phpMyAdmin (`http://localhost/phpmyadmin`), go to **Import**, and import `schema/database_setup.sql` (or `schema/database_setup.txt`).
4. Copy `.env.example` to `.env` and configure your MySQL credentials and `IOT_API_KEY`.
5. Run incremental migrations anytime with:
   ```bash
   php schema/migrate.php
   ```
6. Open `http://localhost/natures-touch-connect/` in your browser.
