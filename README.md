# Nature's Touch Connect

Web app and POS system for Nature's Touch Garden Cafe built with PHP and MySQL.

## Features
- Public landing page, gallery, and live menu
- Staff login with role-based access (admin and cashier)
- POS terminal for taking orders and recording Cash/GCash payments
- Admin dashboard with sales overview, menu management, staff accounts, gallery uploads, and audit logs

## Local Setup (XAMPP)
1. Place this folder inside `htdocs` (e.g., `C:\xampp\htdocs\natures-touch-connect`).
2. Start Apache and MySQL in XAMPP.
3. Import `schema/database_setup.txt` into phpMyAdmin to create `natures_touch_db`.
4. Copy `.env.example` to `.env` if you need custom database credentials.
5. Open `http://localhost/natures-touch-connect/` in your browser.
