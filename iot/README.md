# Nature's Touch Connect — ESP32 IoT Integration Guide

This folder contains the Wi-Fi & HTTPS-ready ESP32 firmware for **Nature's Touch Garden Food & Cafe**:
- **DHT22 Sensor** → Streams live temperature & humidity to the Public Landing Page (`public/index.php`) and Admin Climate Graphs (`admin/iot_monitor.php`).
- **RFID RC522 + 16×2 LCD + Mini OLED + Active Buzzer** → Logs contactless staff `TIME IN` / `TIME OUT` directly to MySQL (`staff_attendance_logs` + `audit_logs`) and syncs real staff names & live `IN: X/Y` headcount back to the displays.

---

## 1. Quick Setup on Local XAMPP (LAN)
1. **Run the DB migration** (or import `schema/database_setup.sql`):
   ```bash
   php schema/migrate.php
   ```
2. **Find your PC's local Wi-Fi IP** (run `ipconfig` in PowerShell and look for `IPv4 Address`, e.g., `192.168.1.10`).
   - Ensure Windows Firewall allows Apache on port `80` for your local network.
3. **Open `iot/natures_touch_esp32/natures_touch_esp32.ino`** in Arduino IDE and edit the 4 lines at the top:
   ```cpp
   const char* WIFI_SSID   = "YourWiFiName";
   const char* WIFI_PASS   = "YourWiFiPassword";
   const char* API_BASE    = "http://192.168.1.10/natures-touch-connect/api";
   const char* IOT_API_KEY = "nt_iot_dev_key_change_in_production";
   ```
4. **Flash to ESP32** (uses only the libraries you already have + built-in ESP32 `WiFi`, `HTTPClient`, `WiFiClientSecure`).

---

## 2. Switching to Live Deployment (HTTPS)
1. Set a strong secret key in your production `.env`:
   ```env
   IOT_API_KEY=your_long_random_production_secret_here
   ```
2. Update just 2 lines in the ESP32 sketch and re-flash:
   ```cpp
   const char* API_BASE    = "https://yourdomain.com/api";
   const char* IOT_API_KEY = "your_long_random_production_secret_here";
   ```
   The sketch automatically switches to `WiFiClientSecure` whenever `API_BASE` starts with `https://`.

---

## 3. Binding New RFID Cards (No Re-Flashing Required!)
1. Tap any new blank RFID card on the ESP32 reader.
2. Open **Admin → IoT & Attendance → RFID Staff Attendance**.
3. Under **Unassigned RFID Cards**, click **Assign** next to the card UID and save it to any staff member in **Manage Staff**.
4. Next time they tap, the 16×2 LCD displays their real name and logs their shift automatically!

---

## 4. Test Without Plugging In the ESP32 (PowerShell Simulator)
Verify your APIs immediately against XAMPP:
```powershell
# 1. Send a DHT22 temperature & humidity reading
Invoke-RestMethod -Method Post `
  -Uri "http://localhost/natures-touch-connect/api/iot_environment.php" `
  -Headers @{ "X-IOT-KEY" = "nt_iot_dev_key_change_in_production" } `
  -ContentType "application/json" `
  -Body '{"temperature":27.4,"humidity":68.5,"device_key":"cafe-main-esp32","firmware":"2.0.0"}'

# 2. Simulate an RFID card tap (cashier1 starter card: FA 2B 33 02)
Invoke-RestMethod -Method Post `
  -Uri "http://localhost/natures-touch-connect/api/iot_attendance.php" `
  -Headers @{ "X-IOT-KEY" = "nt_iot_dev_key_change_in_production" } `
  -ContentType "application/json" `
  -Body '{"uid":"FA 2B 33 02","device_key":"cafe-main-esp32"}'
```
