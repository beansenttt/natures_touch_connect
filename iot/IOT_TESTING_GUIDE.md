# Nature's Touch Connect — IoT System Testing & Evaluation Guide

Use this guide for your **live defense demonstration** and **Chapter 4 (Testing & Evaluation)** documentation. It follows **ISO/IEC 25010** software & IoT quality criteria (Functional Suitability, Reliability, Security, and Performance Efficiency).

---

## 1. Automated Software & Cloud-IoT Integration Testing (Run Live for Your Prof!)

We built a dedicated automated test script at `tests/test_iot_integration.py` that verifies **Security, Sensor Fault-Injection / Boundary Handling, End-to-End State Machine, and Network Latency**:

```bash
# Run safe Security, Boundary, and 10x Latency Benchmark against your LIVE HTTPS site:
python tests/test_iot_integration.py --live

# Run Full End-to-End Suite (including DHT22 + RFID TIME_IN / COOLDOWN / UNKNOWN) on XAMPP:
python tests/test_iot_integration.py
```

### Automated Test Case Matrix
| Test ID | Test Type | Scenario | Expected Result |
| :--- | :--- | :--- | :--- |
| `IOT-SEC-01` | Security Testing | Send climate POST without `X-IOT-KEY` header | Rejected with **HTTP 401 Unauthorized** |
| `IOT-SEC-02` | Security Testing | Send RFID tap with spoofed `X-IOT-KEY` | Rejected with **HTTP 401 Unauthorized** |
| `IOT-SEC-03` | Privacy Testing | Query public `/api/iot_status.php` | Returns climate only (**zero** staff names, UIDs, or IPs) |
| `IOT-SEC-04` | Access Control | Guest queries `/api/iot_admin_data.php` | Rejected with **HTTP 401 Unauthorized** |
| `IOT-BND-01` | Boundary / Fault | Inject DHT22 spike (`999.0°C`) | Rejected with **HTTP 422** (charts protected) |
| `IOT-BND-02` | Boundary / Fault | Inject impossible humidity (`150%`) | Rejected with **HTTP 422** |
| `IOT-BND-03` | Fault Injection | Send `NaN` sensor payload | Rejected with **HTTP 400** |
| `IOT-BND-04` | Input Validation | Send malformed RFID UID (`BAD-UID!`) | Rejected with **HTTP 400** |
| `IOT-FUN-01` | Functional E2E | Valid DHT22 reading (`27.4°C`, `68.5%`) | **HTTP 200**, saved to DB, comfort tag computed |
| `IOT-FUN-02` | Functional E2E | Public `/api/iot_status.php` after upload | Shows `online: true` and exact reading |
| `IOT-FUN-03` | Functional E2E | Registered card (`FA 2B 33 02`) tapped | **HTTP 200** `TIME_IN`, resolves `Maria Santos` |
| `IOT-FUN-04` | Anti-Duplicate | Second tap within 10 seconds | Returns `COOLDOWN` (`Already Logged!`), no duplicate row |
| `IOT-FUN-05` | Exception Handling | Unregistered RFID card (`DE AD BE EF`) | Returns `UNKNOWN`, queued in Admin for 1-click Assign |
| `IOT-PERF-01` | Performance / SLA | 10 consecutive HTTPS telemetry polls | **10/10 (100%)** success, Avg latency `< 2000ms` |

---

## 2. Physical Hardware Bench Tests (Great to Show Live in Front of Your Prof!)

### Test A — Offline Failover & Auto-Recovery Test (Reliability Testing)
Proves the café kiosk keeps working even if Wi-Fi drops:
1. Confirm OLED bottom-right shows **`LIVE`** and Wi-Fi icon is active.
2. Turn **OFF** the mobile hotspot (`beansent`).
3. Wait ~5 seconds; LCD switches to **`Offline Mode`** and OLED shows **`OFFL`**.
4. Tap a registered RFID card (`33 50 70 21` or `FA 2B 33 02`) → **PASS**: Buzzer chirps, LCD displays `Welcome! TIME IN` / `TIME OUT - Bye!`, and OLED increments `IN: X/Y` locally with zero freeze.
5. Turn the hotspot back **ON** → **PASS**: Within 15 seconds, ESP32 auto-reconnects without pressing Reset, and OLED returns to **`LIVE`**.

### Test B — RFID Rapid-Tap & DHT22 Interference Stress Test (Robustness Testing)
Proves our `DHT_RF_GUARD_MS` (2.5s quiet guard) + caching prevents DHT22 errors during card taps:
1. Tap an RFID card **5 times** over 60 seconds while watching the OLED.
2. **PASS Criteria**:
   - **0** `"DHT22 Read Error"` screens triggered during/after taps.
   - Taps within 10s show **`Already Logged!`** (`COOLDOWN`) and do NOT create duplicate database rows.
   - Taps >10s apart cleanly alternate `TIME IN` → `TIME OUT` on both the LCD and `Admin → IoT & Attendance`.

### Test C — DHT22 Sensor Accuracy / Calibration Test (Optional for Paper Table)
Compare the ESP32 DHT22 OLED reading against a reference digital room thermometer/hygrometer (or phone weather station at the same indoor spot) across 5 trials (5 minutes apart):

$$\text{Percentage Error} = \frac{|\text{DHT22 Reading} - \text{Reference Reading}|}{\text{Reference Reading}} \times 100\%$$

| Trial | Time | DHT22 Temp (°C) | Reference Temp (°C) | Temp Error (%) | DHT22 Hum (%) | Reference Hum (%) | Hum Error (%) |
| :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| 1 | 0:00 | | | | | | |
| 2 | 0:05 | | | | | | |
| 3 | 0:10 | | | | | | |
| 4 | 0:15 | | | | | | |
| 5 | 0:20 | | | | | | |
| **Avg** | — | | | *(Target: ±2% / ±0.5°C)* | | | *(Target: ±5% RH)* |

*(DHT22 datasheet specification: ±0.5°C temperature accuracy, ±2–5% RH humidity accuracy.)*
