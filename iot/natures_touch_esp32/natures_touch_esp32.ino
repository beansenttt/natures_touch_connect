#include <Wire.h>
#include <SPI.h>
#include <WiFi.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <Adafruit_GFX.h>
#include <Adafruit_SH110X.h>
#include <LiquidCrystal_I2C.h>
#include <DHT.h>
#include <MFRC522.h>

// wifi and server settings (copy secrets.example.h -> secrets.h)
#include "secrets.h"
const char* WIFI_SSID   = NT_WIFI_SSID;
const char* WIFI_PASS   = NT_WIFI_PASS;
const char* API_BASE    = NT_API_BASE;
const char* IOT_API_KEY = NT_IOT_API_KEY;
const char* DEVICE_KEY  = "cafe-main-esp32";
const char* FW_VERSION  = "2.2.2";

// pin definitions
// 16x2 LCD (I2C bus 1)
#define LCD_SDA 21
#define LCD_SCL 22
LiquidCrystal_I2C lcd(0x27, 16, 2);

// 128x64 OLED (I2C bus 2, yellow top / blue bottom)
#define OLED_SDA 25
#define OLED_SCL 26
#define OLED_ADDR 0x3C
Adafruit_SH1106G display(128, 64, &Wire1, -1);

// DHT22 sensor
#define DHTPIN 4
#define DHTTYPE DHT22
DHT dht(DHTPIN, DHTTYPE);

// RC522 RFID reader
#define SS_PIN 5
#define RST_PIN 27
MFRC522 rfid(SS_PIN, RST_PIN);

// buzzer
#define BUZZER_PIN 32
// set to true if the buzzer module is active-low
#define BUZZER_ACTIVE_LOW false
#define BUZZER_ON  (BUZZER_ACTIVE_LOW ? LOW  : HIGH)
#define BUZZER_OFF (BUZZER_ACTIVE_LOW ? HIGH : LOW)

// local backup list used when wifi is offline
struct Employee {
  const char* uid;
  const char* name;         // max 16 chars for the LCD
  bool isClockedIn;
  unsigned long lastTapMs;
};

Employee employees[] = {
  { "33 50 70 21", "Admin", false, 0 },
  { "FA 2B 33 02", "Maria Santos", false, 0 }
};
const int NUM_EMPLOYEES = sizeof(employees) / sizeof(employees[0]);

// intervals and state variables
const unsigned long TAP_COOLDOWN      = 10000; // 10s debounce for offline taps
const unsigned long LCD_HOLD_MS       = 5000;  // how long to keep tap msg on LCD
const unsigned long OLED_EVENT_MS     = 3500;  // how long to show tap screen on OLED
const unsigned long SCAN_LOCKOUT_MS   = 1500;  // ignore same card right after scanning
const unsigned long DHT_INTERVAL      = 2500;  // read DHT22 every 2.5s
const unsigned long DHT_RF_GUARD_MS   = 2500;  // wait after RFID/buzzer/HTTP before reading DHT
const unsigned long ENV_UPLOAD_MS     = 30000; // send temp/humidity every 30s
const unsigned long ENV_RETRY_MS      = 10000; // retry sooner if last upload failed
const unsigned long WIFI_RETRY_MS     = 15000; // wifi reconnect check interval
const int           HTTP_TIMEOUT_MS   = 12000; // timeout for HTTPS requests
const uint8_t       DHT_MAX_FAILS     = 5;     // fails before showing sensor error

bool oledOk = false;
bool lcdOk  = false;
bool rfidOk = false;

unsigned long lastDhtRead      = 0;
unsigned long lastEnvUpload    = 0;
unsigned long lastCardScan     = 0;
unsigned long lastWifiCheck    = 0;
unsigned long lastRfActivityMs = 0; // timestamp of last RFID/wifi/buzzer activity
unsigned long oledEventUntilMs = 0;
bool showingCard               = false;

// OLED tap popup state
enum OledEventType { EVT_NONE, EVT_TIME_IN, EVT_TIME_OUT, EVT_COOLDOWN, EVT_UNKNOWN };
OledEventType oledEventType = EVT_NONE;
char oledEventName[20]      = "";
char oledEventSub[22]       = "";

// staff counts from server (uses local list if offline)
bool hasServerCount   = false;
int  serverInCount    = 0;
int  serverTotalStaff = NUM_EMPLOYEES;
bool lastSyncOk       = false;
int  lastHttpCode     = 0;     // 200 = ok, negative = client/connection error
bool lastDnsFailed    = false;
bool wasWifiConnected = false;

// last valid DHT22 values
bool          hasValidDht         = false;
float         lastTempC           = NAN;
float         lastHumPct          = NAN;
uint8_t       dhtConsecutiveFails = 0;

// OLED bitmap icons
// wifi ok (8x8)
static const unsigned char ICON_WIFI_OK[] PROGMEM = {
  0x00, 0x3C, 0x42, 0x99, 0x24, 0x00, 0x18, 0x18
};
// wifi off (8x8)
static const unsigned char ICON_WIFI_OFF[] PROGMEM = {
  0x81, 0x42, 0x24, 0x18, 0x18, 0x24, 0x42, 0x81
};
// thermometer (8x10)
static const unsigned char ICON_THERMO[] PROGMEM = {
  0x18, 0x24, 0x24, 0x2C, 0x2C, 0x2C, 0x6E, 0x7E, 0x7E, 0x3C
};
// humidity droplet (8x10)
static const unsigned char ICON_DROP[] PROGMEM = {
  0x10, 0x10, 0x38, 0x38, 0x7C, 0x7C, 0xFE, 0xFA, 0x7C, 0x38
};
// check icon for time in (16x16)
static const unsigned char ICON_CHECK_16[] PROGMEM = {
  0x07, 0xE0, 0x1F, 0xF8, 0x38, 0x1C, 0x60, 0x06,
  0x60, 0x06, 0xC0, 0x13, 0xC0, 0x33, 0xC6, 0x63,
  0xCE, 0xC3, 0xC7, 0x83, 0xC3, 0x03, 0x60, 0x06,
  0x60, 0x06, 0x38, 0x1C, 0x1F, 0xF8, 0x07, 0xE0
};
// exit icon for time out (16x16)
static const unsigned char ICON_OUT_16[] PROGMEM = {
  0x07, 0xE0, 0x1F, 0xF8, 0x38, 0x1C, 0x60, 0x06,
  0x60, 0x66, 0xC0, 0x33, 0xCF, 0xF9, 0xCF, 0xF9,
  0xC0, 0x33, 0x60, 0x66, 0x60, 0x06, 0x38, 0x1C,
  0x1F, 0xF8, 0x07, 0xE0, 0x00, 0x00, 0x00, 0x00
};
// alert icon for unknown/cooldown (16x16)
static const unsigned char ICON_ALERT_16[] PROGMEM = {
  0x01, 0x80, 0x03, 0xC0, 0x07, 0xE0, 0x06, 0x60,
  0x0E, 0x70, 0x1E, 0x78, 0x1C, 0x38, 0x3C, 0x3C,
  0x3D, 0xBC, 0x7D, 0xBE, 0x79, 0x9E, 0xFF, 0xFF,
  0xFE, 0x7F, 0xFE, 0x7F, 0xFF, 0xFF, 0x7F, 0xFE
};

// hardware helper functions
void markRfActivity() {
  lastRfActivityMs = millis();
}

void beep(int times, int durationMs, int gapMs = 80) {
  markRfActivity();
  for (int i = 0; i < times; i++) {
    digitalWrite(BUZZER_PIN, BUZZER_ON);
    delay(durationMs);
    digitalWrite(BUZZER_PIN, BUZZER_OFF);
    if (i < times - 1) delay(gapMs);
  }
  markRfActivity();
}

void sendOledCmd(byte cmd) {
  Wire1.beginTransmission(OLED_ADDR);
  Wire1.write(0x00);
  Wire1.write(cmd);
  Wire1.endTransmission();
}

// turn on SH1106G charge pump on cold boot so the screen lights up
void wakeOledChargePump() {
  sendOledCmd(0xAE);
  sendOledCmd(0x8D);
  sendOledCmd(0x14);
  sendOledCmd(0x81);
  sendOledCmd(0xFF);
  sendOledCmd(0xA4);
  sendOledCmd(0xAF);
}

bool foundOnBus(TwoWire &bus, byte addr) {
  bus.beginTransmission(addr);
  return (bus.endTransmission() == 0);
}

int countLocalClockedIn() {
  int total = 0;
  for (int i = 0; i < NUM_EMPLOYEES; i++) {
    if (employees[i].isClockedIn) total++;
  }
  return total;
}

void showLcdMessage(const char* line1, const char* line2) {
  if (!lcdOk) return;
  char l1[17];
  char l2[17];
  snprintf(l1, sizeof(l1), "%-16.16s", line1 ? line1 : "");
  snprintf(l2, sizeof(l2), "%-16.16s", line2 ? line2 : "");
  lcd.clear();
  lcd.setCursor(0, 0);
  lcd.print(l1);
  lcd.setCursor(0, 1);
  lcd.print(l2);
}

void showLcdIdle() {
  if (WiFi.status() == WL_CONNECTED) {
    showLcdMessage("Attendance Ready", "Tap your card...");
  } else {
    showLcdMessage("Offline Mode", "Tap your card...");
  }
}

// OLED display functions (top 16px yellow, bottom 48px blue)
const char* getComfortLabel(float t, float h) {
  if (t >= 33.0f) return "Warm Peak Heat";
  if (t <= 21.5f) return "Cool Mountain";
  if (h >= 78.0f) return "Lush Humidity";
  if (t >= 29.0f) return "Warm Garden";
  return "Ideal Breeze";
}

void renderOledBootSplash(const char* statusText, int progressPct) {
  if (!oledOk) return;
  display.clearDisplay();
  display.setTextWrap(false);
  display.setTextColor(SH110X_WHITE);

  // top yellow header
  display.setTextSize(1);
  display.setCursor(16, 4);
  display.print("NATURE'S TOUCH");

  // blue section
  display.setCursor(19, 22);
  display.print("Garden Cafe IoT");

  display.setCursor(12, 36);
  display.print(statusText);

  // loading bar
  int clamped = progressPct < 0 ? 0 : (progressPct > 100 ? 100 : progressPct);
  int fillW = (104 * clamped) / 100;
  display.drawRoundRect(12, 50, 108, 9, 3, SH110X_WHITE);
  if (fillW > 2) {
    display.fillRoundRect(14, 52, fillW, 5, 2, SH110X_WHITE);
  }

  display.display();
}

void triggerOledEvent(OledEventType evt, const char* nameStr, const char* subStr) {
  oledEventType = evt;
  snprintf(oledEventName, sizeof(oledEventName), "%.16s", nameStr ? nameStr : "");
  snprintf(oledEventSub, sizeof(oledEventSub), "%.19s", subStr ? subStr : "");
  oledEventUntilMs = millis() + OLED_EVENT_MS;
}

void renderOledEventScreen() {
  display.clearDisplay();
  display.setTextWrap(false);
  display.setTextColor(SH110X_WHITE);

  int inNow = hasServerCount ? serverInCount : countLocalClockedIn();
  int inMax = hasServerCount ? serverTotalStaff : NUM_EMPLOYEES;

  // top bar: event label and staff count
  const char* header = "RFID EVENT";
  const unsigned char* icon = ICON_CHECK_16;
  if (oledEventType == EVT_TIME_IN) {
    header = "TIME IN";
    icon = ICON_CHECK_16;
  } else if (oledEventType == EVT_TIME_OUT) {
    header = "TIME OUT";
    icon = ICON_OUT_16;
  } else if (oledEventType == EVT_COOLDOWN) {
    header = "COOLDOWN";
    icon = ICON_ALERT_16;
  } else if (oledEventType == EVT_UNKNOWN) {
    header = "UNKNOWN";
    icon = ICON_ALERT_16;
  }

  display.fillRoundRect(2, 1, 66, 13, 3, SH110X_WHITE);
  display.setTextColor(SH110X_BLACK);
  display.setTextSize(1);
  display.setCursor(7, 4);
  display.print(header);

  display.setTextColor(SH110X_WHITE);
  display.drawRoundRect(74, 1, 52, 13, 3, SH110X_WHITE);
  display.setCursor(79, 4);
  display.printf("IN:%d/%d", inNow, inMax);

  // middle area: icon and employee info
  display.drawBitmap(4, 24, icon, 16, 16, SH110X_WHITE);

  display.setTextSize(1);
  display.setCursor(25, 24);
  display.print(oledEventName);

  display.setCursor(25, 36);
  display.print(oledEventSub);

  // bottom status line
  display.drawFastHLine(0, 52, 128, SH110X_WHITE);
  display.setCursor(2, 55);
  display.print(WiFi.status() == WL_CONNECTED ? "Synced: Live Cloud" : "Saved: Offline Mode");

  display.display();
}

void renderOledDashboard() {
  display.clearDisplay();
  display.setTextWrap(false);
  display.setTextColor(SH110X_WHITE);

  int inNow   = hasServerCount ? serverInCount : countLocalClockedIn();
  int inMax   = hasServerCount ? serverTotalStaff : NUM_EMPLOYEES;
  bool wifiUp = (WiFi.status() == WL_CONNECTED);

  // top bar: wifi icon, title, staff count
  display.drawBitmap(2, 3, wifiUp ? ICON_WIFI_OK : ICON_WIFI_OFF, 8, 8, SH110X_WHITE);
  display.setTextSize(1);
  display.setCursor(13, 4);
  display.print("NT CAFE");

  // clocked-in counter box on the right
  char inBuf[12];
  snprintf(inBuf, sizeof(inBuf), "IN:%d/%d", inNow, inMax);
  int pillW = (strlen(inBuf) * 6) + 10;
  int pillX = 127 - pillW;
  display.drawRoundRect(pillX, 1, pillW, 13, 3, SH110X_WHITE);
  display.setCursor(pillX + 5, 4);
  display.print(inBuf);

  // main body: temp and humidity readings
  if (!hasValidDht && dhtConsecutiveFails >= DHT_MAX_FAILS) {
    display.drawBitmap(10, 24, ICON_ALERT_16, 16, 16, SH110X_WHITE);
    display.setTextSize(1);
    display.setCursor(32, 24);
    display.print("DHT22 Sensor");
    display.setCursor(32, 35);
    display.print("Check Wiring");
  } else if (!hasValidDht) {
    display.setTextSize(1);
    display.setCursor(18, 30);
    display.print("Reading Sensor...");
  } else {
    // left side: temperature
    display.drawBitmap(2, 18, ICON_THERMO, 8, 10, SH110X_WHITE);
    display.setTextSize(1);
    display.setCursor(13, 20);
    display.print("TEMP");

    char tBuf[8];
    if (lastTempC >= 100.0f || lastTempC <= -10.0f) {
      snprintf(tBuf, sizeof(tBuf), "%.0f", lastTempC);
    } else {
      snprintf(tBuf, sizeof(tBuf), "%.1f", lastTempC);
    }
    display.setTextSize(2);
    display.setCursor(1, 33);
    display.print(tBuf);

    // draw degree symbol and C
    int tEndX = 1 + (strlen(tBuf) * 12);
    if (tEndX <= 52) {
      display.drawCircle(tEndX + 2, 35, 2, SH110X_WHITE);
      display.setTextSize(1);
      display.setCursor(tEndX + 6, 33);
      display.print("C");
    }

    // dotted middle divider
    for (int y = 19; y <= 49; y += 3) {
      display.drawPixel(65, y, SH110X_WHITE);
    }

    // right side: humidity
    display.drawBitmap(70, 18, ICON_DROP, 8, 10, SH110X_WHITE);
    display.setTextSize(1);
    display.setCursor(81, 20);
    display.print("HUMID");

    char hBuf[8];
    if (lastHumPct >= 99.95f) {
      snprintf(hBuf, sizeof(hBuf), "100");
    } else {
      snprintf(hBuf, sizeof(hBuf), "%.1f", lastHumPct);
    }
    display.setTextSize(2);
    display.setCursor(69, 33);
    display.print(hBuf);

    int hEndX = 69 + (strlen(hBuf) * 12);
    if (hEndX <= 121) {
      display.setTextSize(1);
      display.setCursor(hEndX + 1, 40);
      display.print("%");
    }
  }

  // bottom bar
  display.drawFastHLine(0, 52, 128, SH110X_WHITE);
  display.setTextSize(1);
  display.setCursor(2, 55);
  if (hasValidDht) {
    display.print(getComfortLabel(lastTempC, lastHumPct));
  } else {
    display.print("Sensor Warmup");
  }

  // connection status tag on bottom right
  char syncTag[8];
  if (!wifiUp) {
    snprintf(syncTag, sizeof(syncTag), "OFFL");
  } else if (lastSyncOk) {
    snprintf(syncTag, sizeof(syncTag), "LIVE");
  } else if (lastDnsFailed) {
    snprintf(syncTag, sizeof(syncTag), "DNS!");
  } else if (lastHttpCode != 0) {
    snprintf(syncTag, sizeof(syncTag), "E%d", lastHttpCode);
  } else {
    snprintf(syncTag, sizeof(syncTag), "WIFI");
  }
  int tagX = 126 - (strlen(syncTag) * 6);
  if (tagX < 92) tagX = 92;
  display.setCursor(tagX, 55);
  display.print(syncTag);

  display.display();
}

void renderOled() {
  if (!oledOk) return;
  if (oledEventType != EVT_NONE && (long)(oledEventUntilMs - millis()) > 0) {
    renderOledEventScreen();
  } else {
    oledEventType = EVT_NONE;
    renderOledDashboard();
  }
}

// simple json parsers and http client
String extractJsonString(const String& json, const char* key) {
  String pattern = String("\"") + key + "\":\"";
  int start = json.indexOf(pattern);
  if (start < 0) return "";
  start += pattern.length();
  int end = json.indexOf("\"", start);
  if (end < 0) return "";
  return json.substring(start, end);
}

int extractJsonInt(const String& json, const char* key, int fallback) {
  String pattern = String("\"") + key + "\":";
  int start = json.indexOf(pattern);
  if (start < 0) return fallback;
  start += pattern.length();
  while (start < (int)json.length() && json[start] == ' ') start++;
  int end = start;
  while (end < (int)json.length() && (isDigit(json[end]) || json[end] == '-')) end++;
  if (end == start) return fallback;
  return json.substring(start, end).toInt();
}

bool postJsonToServer(const char* endpointPath, const String& jsonPayload, String& outResponse) {
  if (WiFi.status() != WL_CONNECTED) return false;

  markRfActivity();

  String fullUrl = String(API_BASE) + endpointPath;
  bool isHttps = fullUrl.startsWith("https://");

  // pull out the host to test DNS before making the request
  int hostStart = fullUrl.indexOf("://");
  hostStart = (hostStart >= 0) ? (hostStart + 3) : 0;
  int hostEnd = fullUrl.indexOf('/', hostStart);
  String hostName = (hostEnd > hostStart) ? fullUrl.substring(hostStart, hostEnd) : fullUrl.substring(hostStart);
  int colonPos = hostName.indexOf(':');
  if (colonPos > 0) hostName = hostName.substring(0, colonPos);

  IPAddress resolvedIp;
  if (!WiFi.hostByName(hostName.c_str(), resolvedIp)) {
    Serial.printf("[NET ERR] DNS failed for %s\n", hostName.c_str());
    lastDnsFailed = true;
    lastSyncOk = false;
    lastHttpCode = -99;
    markRfActivity();
    return false;
  }
  lastDnsFailed = false;

  HTTPClient http;
  http.setConnectTimeout(HTTP_TIMEOUT_MS);
  http.setTimeout(HTTP_TIMEOUT_MS);
  http.setReuse(false);
  http.setFollowRedirects(HTTPC_STRICT_FOLLOW_REDIRECTS);
  http.setUserAgent("NaturesTouch-ESP32/2.2");

  bool begun = false;
  WiFiClient* plainClient = nullptr;
  WiFiClientSecure* secureClient = nullptr;

  if (isHttps) {
    secureClient = new WiFiClientSecure();
    if (!secureClient) {
      Serial.println("[NET ERR] Out of heap for WiFiClientSecure");
      lastSyncOk = false;
      lastHttpCode = -98;
      markRfActivity();
      return false;
    }
    secureClient->setInsecure(); // skip cert verification for HTTPS
    secureClient->setTimeout(HTTP_TIMEOUT_MS / 1000);
    secureClient->setHandshakeTimeout(15);
    begun = http.begin(*secureClient, fullUrl);
  } else {
    plainClient = new WiFiClient();
    if (!plainClient) {
      lastSyncOk = false;
      lastHttpCode = -98;
      markRfActivity();
      return false;
    }
    plainClient->setTimeout(HTTP_TIMEOUT_MS / 1000);
    begun = http.begin(*plainClient, fullUrl);
  }

  bool success = false;
  if (begun) {
    http.addHeader("Content-Type", "application/json");
    http.addHeader("Accept", "application/json");
    http.addHeader("Connection", "close");
    http.addHeader("X-IOT-KEY", IOT_API_KEY);
    http.addHeader("Authorization", String("Bearer ") + IOT_API_KEY);

    Serial.printf("[HTTP ->] %s (%s) | key=%.12s.. (len=%u) | heap=%u\n",
                  endpointPath, resolvedIp.toString().c_str(), IOT_API_KEY, (unsigned)strlen(IOT_API_KEY), ESP.getFreeHeap());
    int code = http.POST(jsonPayload);
    lastHttpCode = code;

    if (code > 0) {
      outResponse = http.getString();
      Serial.printf("[HTTP %d] %s -> %s\n", code, endpointPath, outResponse.c_str());
      success = (code >= 200 && code < 300);
    } else {
      Serial.printf("[HTTP ERR %d] %s -> %s\n", code, endpointPath, http.errorToString(code).c_str());
    }
    http.end();
  } else {
    Serial.printf("[NET ERR] http.begin failed for %s\n", fullUrl.c_str());
    lastHttpCode = -97;
  }

  if (secureClient) delete secureClient;
  if (plainClient)  delete plainClient;

  markRfActivity();
  lastSyncOk = success;
  return success;
}

void logVisible24GhzNetworks() {
  Serial.println("[WIFI] Scanning 2.4GHz networks to diagnose...");
  WiFi.disconnect(true);
  delay(120);
  int n = WiFi.scanNetworks();
  bool foundTarget = false;
  if (n <= 0) {
    Serial.println("[WIFI] No 2.4GHz networks found.");
  } else {
    for (int i = 0; i < n; i++) {
      String ssid = WiFi.SSID(i);
      int rssi = WiFi.RSSI(i);
      int ch = WiFi.channel(i);
      wifi_auth_mode_t auth = WiFi.encryptionType(i);
      bool isTarget = ssid.equals(WIFI_SSID);
      if (isTarget) foundTarget = true;
      if (isTarget || i < 6) {
        Serial.printf("  %s SSID='%s' | RSSI=%d dBm | CH=%d | Auth=%d\n",
                      isTarget ? ">>>" : " - ", ssid.c_str(), rssi, ch, (int)auth);
      }
    }
    if (!foundTarget) {
      Serial.printf("[WIFI] '%s' NOT SEEN on 2.4GHz! Ensure hotspot is ON and set to 2.4GHz (not 5GHz).\n", WIFI_SSID);
    } else {
      Serial.printf("[WIFI] '%s' IS visible on 2.4GHz — check password or switch hotspot security to WPA2.\n", WIFI_SSID);
    }
  }
  WiFi.scanDelete();
}

void ensureWifiConnected(bool blockingBoot = false) {
  if (WiFi.status() == WL_CONNECTED) return;

  // reset wifi state first so we don't hit the "sta is connecting" error
  WiFi.persistent(false);
  WiFi.mode(WIFI_STA);
  WiFi.disconnect(true, blockingBoot); // clear old saved wifi config on boot
  delay(120);
  WiFi.setSleep(false); // disable modem sleep so HTTPS doesn't drop
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);

  if (blockingBoot) {
    Serial.printf("[WIFI] Connecting to %s", WIFI_SSID);
    unsigned long startMs = millis();
    int step = 0;
    while (WiFi.status() != WL_CONNECTED && millis() - startMs < 12000) {
      delay(250);
      step++;
      renderOledBootSplash("Connecting WiFi...", 25 + min(step * 2, 60));
      Serial.print(".");
    }
    Serial.println();
    if (WiFi.status() == WL_CONNECTED) {
      wasWifiConnected = true;
      Serial.printf("[ OK ] Wi-Fi Connected | IP: %s | DNS: %s | CH: %d | RSSI: %d dBm\n",
                    WiFi.localIP().toString().c_str(),
                    WiFi.dnsIP().toString().c_str(),
                    WiFi.channel(),
                    WiFi.RSSI());
      renderOledBootSplash("Wi-Fi Connected!", 92);
    } else {
      wasWifiConnected = false;
      Serial.printf("[WARN] Wi-Fi unavailable at boot (status=%d) — running in Offline-First mode.\n", (int)WiFi.status());
      logVisible24GhzNetworks();
      // try connecting again in the background after scanning
      WiFi.begin(WIFI_SSID, WIFI_PASS);
      renderOledBootSplash("Offline Mode Ready", 92);
    }
    delay(350);
  } else {
    Serial.printf("[WIFI] Retrying connection to '%s'...\n", WIFI_SSID);
  }
}

// DHT22 reading and server upload
void readDhtSafely() {
  // skip reading right after RFID/buzzer/HTTP to avoid bad DHT values
  if (lastRfActivityMs != 0 && (millis() - lastRfActivityMs < DHT_RF_GUARD_MS)) {
    return;
  }

  float h = dht.readHumidity();
  float t = dht.readTemperature();

  bool valid = !isnan(t) && !isnan(h) && t >= -10.0f && t <= 60.0f && h >= 0.0f && h <= 100.0f;
  if (valid) {
    lastTempC = t;
    lastHumPct = h;
    hasValidDht = true;
    dhtConsecutiveFails = 0;
  } else {
    if (dhtConsecutiveFails < 255) dhtConsecutiveFails++;
    Serial.printf("[DHT] Transient read miss #%u (preserving cached value)\n", dhtConsecutiveFails);
    // re-init DHT22 if it fails 3 times in a row
    if (dhtConsecutiveFails == 3) {
      dht.begin();
    }
    // clear old values if the sensor keeps failing
    if (dhtConsecutiveFails >= DHT_MAX_FAILS * 2) {
      hasValidDht = false;
    }
  }

  renderOled();
}

void uploadEnvironmentIfDue(bool force = false) {
  unsigned long now = millis();
  unsigned long interval = lastSyncOk ? ENV_UPLOAD_MS : ENV_RETRY_MS;
  if (!force && lastEnvUpload != 0 && (now - lastEnvUpload < interval)) return;
  if (!hasValidDht) return;
  if (WiFi.status() != WL_CONNECTED) return;

  lastEnvUpload = now;

  char body[180];
  snprintf(
    body,
    sizeof(body),
    "{\"temperature\":%.2f,\"humidity\":%.2f,\"device_key\":\"%s\",\"firmware\":\"%s\"}",
    lastTempC, lastHumPct, DEVICE_KEY, FW_VERSION
  );

  String resp;
  if (postJsonToServer("/iot_environment.php", String(body), resp)) {
    serverInCount    = extractJsonInt(resp, "in_count", serverInCount);
    serverTotalStaff = extractJsonInt(resp, "total_staff", serverTotalStaff);
    hasServerCount   = true;
  }
  renderOled();
}

// RFID attendance handling
void handleAttendanceOfflineFallback(const String& uid) {
  unsigned long now = millis();

  for (int i = 0; i < NUM_EMPLOYEES; i++) {
    if (uid.equalsIgnoreCase(employees[i].uid)) {
      if (employees[i].lastTapMs != 0 && (now - employees[i].lastTapMs < TAP_COOLDOWN)) {
        Serial.printf("[OFFLINE SKIP] %s tapped too soon\n", employees[i].name);
        showLcdMessage("Already Logged!", employees[i].name);
        triggerOledEvent(EVT_COOLDOWN, employees[i].name, "Wait 10s to tap");
        renderOled();
        beep(1, 250);
        return;
      }

      employees[i].isClockedIn = !employees[i].isClockedIn;
      employees[i].lastTapMs = now;
      hasServerCount = false;

      if (employees[i].isClockedIn) {
        Serial.printf("[OFFLINE LOG] %s | %s | TIME IN\n", employees[i].name, employees[i].uid);
        showLcdMessage("Welcome! TIME IN", employees[i].name);
        triggerOledEvent(EVT_TIME_IN, employees[i].name, "Shift Started");
        renderOled();
        beep(1, 120);
      } else {
        Serial.printf("[OFFLINE LOG] %s | %s | TIME OUT\n", employees[i].name, employees[i].uid);
        showLcdMessage("TIME OUT - Bye!", employees[i].name);
        triggerOledEvent(EVT_TIME_OUT, employees[i].name, "Shift Completed");
        renderOled();
        beep(2, 100, 80);
      }
      return;
    }
  }

  Serial.println("[OFFLINE UNKNOWN] Unregistered UID: " + uid);
  showLcdMessage("Unknown Card!", uid.c_str());
  triggerOledEvent(EVT_UNKNOWN, "Unregistered", uid.c_str());
  renderOled();
  beep(1, 600);
}

void handleAttendanceTap(const String& uid) {
  markRfActivity(); // pause DHT reads briefly during tap and HTTP request

  if (WiFi.status() == WL_CONNECTED) {
    showLcdMessage("Verifying Card..", uid.c_str());

    char body[180];
    snprintf(
      body,
      sizeof(body),
      "{\"uid\":\"%s\",\"device_key\":\"%s\",\"firmware\":\"%s\"}",
      uid.c_str(), DEVICE_KEY, FW_VERSION
    );

    String resp;
    if (postJsonToServer("/iot_attendance.php", String(body), resp)) {
      String status = extractJsonString(resp, "status");
      String line1  = extractJsonString(resp, "lcd_line1");
      String line2  = extractJsonString(resp, "lcd_line2");

      serverInCount    = extractJsonInt(resp, "in_count", serverInCount);
      serverTotalStaff = extractJsonInt(resp, "total_staff", serverTotalStaff);
      hasServerCount   = true;

      if (status == "TIME_IN") {
        showLcdMessage(line1.length() ? line1.c_str() : "Welcome! TIME IN", line2.c_str());
        triggerOledEvent(EVT_TIME_IN, line2.c_str(), "Shift Started");
        renderOled();
        beep(1, 120);
      } else if (status == "TIME_OUT") {
        showLcdMessage(line1.length() ? line1.c_str() : "TIME OUT - Bye!", line2.c_str());
        triggerOledEvent(EVT_TIME_OUT, line2.c_str(), "Shift Completed");
        renderOled();
        beep(2, 100, 80);
      } else if (status == "COOLDOWN") {
        showLcdMessage(line1.length() ? line1.c_str() : "Already Logged!", line2.c_str());
        triggerOledEvent(EVT_COOLDOWN, line2.c_str(), "Already Logged");
        renderOled();
        beep(1, 250);
      } else {
        showLcdMessage(line1.length() ? line1.c_str() : "Unknown Card!", uid.c_str());
        triggerOledEvent(EVT_UNKNOWN, "Unregistered", uid.c_str());
        renderOled();
        beep(1, 600);
      }
      return;
    }
  }

  handleAttendanceOfflineFallback(uid);
}

void checkRfid() {
  if (!rfidOk) return;
  if (lastCardScan != 0 && (millis() - lastCardScan < SCAN_LOCKOUT_MS)) return;
  if (!rfid.PICC_IsNewCardPresent() || !rfid.PICC_ReadCardSerial()) return;

  String uidStr = "";
  for (byte i = 0; i < rfid.uid.size; i++) {
    if (rfid.uid.uidByte[i] < 0x10) uidStr += "0";
    uidStr += String(rfid.uid.uidByte[i], HEX);
    if (i < rfid.uid.size - 1) uidStr += " ";
  }
  uidStr.toUpperCase();

  rfid.PICC_HaltA();
  rfid.PCD_StopCrypto1();

  handleAttendanceTap(uidStr);

  showingCard = true;
  lastCardScan = millis();
}

// setup and main loop
void setup() {
  Serial.begin(115200);

  // make sure buzzer starts off
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, BUZZER_OFF);

  delay(300);

  Wire.begin(LCD_SDA, LCD_SCL);
  Wire1.begin(OLED_SDA, OLED_SCL);
  Wire1.setClock(100000);

  if (foundOnBus(Wire, 0x27)) {
    lcd.init();
    lcd.backlight();
    lcdOk = true;
    showLcdMessage("Nature's Touch", "Booting IoT...");
    Serial.println("[ OK ] 16x2 LCD");
  }

  if (foundOnBus(Wire1, OLED_ADDR) && display.begin(OLED_ADDR, true)) {
    wakeOledChargePump(); // fix for OLED staying dark on cold boot
    oledOk = true;
    renderOledBootSplash("Init Sensors...", 15);
    Serial.println("[ OK ] Mini OLED");
  }

  dht.begin();

  SPI.begin();
  rfid.PCD_Init();
  delay(50);
  byte v = rfid.PCD_ReadRegister(MFRC522::VersionReg);
  if (v != 0x00 && v != 0xFF) {
    rfidOk = true;
    rfid.PCD_SetAntennaGain(rfid.RxGain_max);
    Serial.printf("[ OK ] RFID-RC522 (0x%02X)\n", v);
  }

  ensureWifiConnected(true);
  showLcdIdle();

  // give DHT22 a moment to settle before first reading
  delay(600);
  lastRfActivityMs = 0; // allow immediate first DHT read
  readDhtSafely();
  uploadEnvironmentIfDue(true);

  beep(1, 80);
}

void loop() {
  checkRfid();

  unsigned long now = millis();

  if (showingCard && (now - lastCardScan >= LCD_HOLD_MS)) {
    showingCard = false;
    showLcdIdle();
  }

  // switch OLED back to main temp/humidity screen after tap message
  if (oledEventType != EVT_NONE && (long)(oledEventUntilMs - now) <= 0) {
    oledEventType = EVT_NONE;
    renderOled();
  }

  if (now - lastDhtRead >= DHT_INTERVAL) {
    lastDhtRead = now;
    readDhtSafely();
  }

  bool wifiNow = (WiFi.status() == WL_CONNECTED);
  if (wifiNow && !wasWifiConnected) {
    wasWifiConnected = true;
    Serial.printf("[ OK ] Wi-Fi Reconnected | IP: %s | RSSI: %d dBm\n",
                  WiFi.localIP().toString().c_str(), WiFi.RSSI());
    if (!showingCard) showLcdIdle();
    renderOled();
    uploadEnvironmentIfDue(true);
  } else if (!wifiNow && wasWifiConnected) {
    wasWifiConnected = false;
    lastSyncOk = false;
    Serial.println("[WARN] Wi-Fi connection lost — switched to Offline Mode.");
    if (!showingCard) showLcdIdle();
    renderOled();
  }

  if (now - lastWifiCheck >= WIFI_RETRY_MS) {
    lastWifiCheck = now;
    if (!wifiNow) {
      ensureWifiConnected(false);
    }
  }

  uploadEnvironmentIfDue(false);
}
