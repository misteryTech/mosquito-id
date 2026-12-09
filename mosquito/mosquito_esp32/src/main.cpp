// ESP32 relay controller.
// All logic (Auto/Manual mode, mosquito/dengue detection) lives on the local XAMPP website
// (Controls page). This board asks the server what the relays should be and applies it.
//
// It also serves its own controller page at http://<ESP32 IP>/ (http://192.168.5.40/).
// Buttons there are forwarded to the XAMPP server, so both controllers stay in sync.
// If the server can't be reached, the ESP32 page switches the relays directly.

#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <WebServer.h>
#include <ArduinoJson.h>

// ---------------- Settings ----------------
// WiFi network to join (TP-Link WR840N, router address 192.168.5.1).
//   subnet = third number of the router's address (router 192.168.5.1 -> 5)
//   the ESP32 takes 192.168.<subnet>.40, the router is 192.168.<subnet>.1,
//   and apiBase is the XAMPP PC on that network.
// To add another network later, add one more line below.
struct WifiNetwork { const char* ssid; const char* password; uint8_t subnet; const char* apiBase; };
const WifiNetwork WIFI_NETWORKS[] = {
  { "densor", "123456789", 5, "http://192.168.5.51/MOSQUITO/api/" },
};
const uint8_t ESP32_HOST = 40;            // ESP32 address = 192.168.<subnet>.40
const int WIFI_NETWORK_COUNT = sizeof(WIFI_NETWORKS) / sizeof(WIFI_NETWORKS[0]);

// Hotspot the ESP32 opens when none of the networks above is found (controller at http://192.168.4.1/).
const char* AP_SSID     = "densor-esp32";
const char* AP_PASSWORD = "123456789";            // at least 8 characters
const unsigned long WIFI_CONNECT_TIMEOUT_MS    = 15000;  // time to try each network
const unsigned long WIFI_RETRY_INTERVAL_MS     = 30000;  // while on hotspot: try the next network this often
const unsigned long HOTSPOT_KEEP_AFTER_WIFI_MS = 60000;  // keep hotspot 1 min after WiFi returns

// Fixed (static) IP for this ESP32, so its address never changes.
// Set per network in tryNetwork() from WIFI_NETWORKS above.
IPAddress SUBNET(255, 255, 255, 0);
IPAddress DNS2(8, 8, 8, 8);

// XAMPP server of the network in use. For the Hostinger site instead, put this in apiBase:
//   "https://lightpink-yak-189167.hostingersite.com/MOSQUITO/api/"
const char* API_BASE = WIFI_NETWORKS[0].apiBase;

#define ALARM_RELAY_PIN 27        // relay 1: diffuser button (S pin on GPIO 27)
#define FAN_RELAY_PIN   26        // relay 2: fan (S pin on GPIO 26)
#define RELAY_ACTIVE_LOW true     // most relay modules are active-LOW; set false if reversed

// Diffuser: relay 1 is wired across the diffuser's push button and "clicks" it.
const int DIFFUSER_ON_CLICKS  = 2;               // off -> mode 1 -> mode 2 (ON in mode 2)
const int DIFFUSER_OFF_CLICKS = 1;               // mode 2 -> off
const unsigned long CLICK_PRESS_MS = 200;        // how long each click holds the button
const unsigned long CLICK_GAP_MS   = 300;        // pause between clicks

const unsigned long POLL_INTERVAL_MS         = 1000;  // ask the server every 1 s
const unsigned long OFFLINE_POLL_INTERVAL_MS = 5000;  // retry less often while the server is down
const unsigned long OFFLINE_TIMEOUT_MS       = 15000; // no server reply this long -> safe state
// ------------------------------------------

WebServer web(80);

bool fanState = false;
bool alarmState = false;
String serverMode = "auto";       // last mode reported by the server
String serverReason = "";
bool serverOnline = false;
bool localOverride = false;       // relays set from the ESP32 page while the server was offline
unsigned long lastPollAt = 0;
unsigned long lastOkAt = 0;
bool offlineSafe = false;

// ---------------- Relays ----------------
void setRelay(int pin, bool on) {
  digitalWrite(pin, (on ^ RELAY_ACTIVE_LOW) ? HIGH : LOW);
}

// ---- Diffuser clicker (non-blocking, so the web page keeps working while it clicks) ----
// alarmState is the diffuser state the ESP32 believes it is in (it can't sense the real one).
int clicksLeft = 0;               // clicks still to do in the current sequence
bool clickPressed = false;        // relay currently holding the button
unsigned long clickNextAt = 0;
bool clickTarget = false;         // state the current click sequence is moving to
bool diffuserBusy = false;

// One extra click that does NOT change the remembered state. Used to bring the real
// diffuser back in step when it shows the opposite of what the page says.
void syncClick() {
  clickTarget = alarmState;
  clicksLeft = 1;
  clickPressed = false;
  clickNextAt = millis();
  diffuserBusy = true;
  Serial.println("Diffuser sync: 1 extra click");
}

void startDiffuser(bool on) {
  clickTarget = on;
  clicksLeft = on ? DIFFUSER_ON_CLICKS : DIFFUSER_OFF_CLICKS;
  clickPressed = false;
  clickNextAt = millis();
  diffuserBusy = true;
  Serial.printf("Diffuser %s: %d click(s)\n", on ? "ON" : "OFF", clicksLeft);
}

void updateDiffuser() {
  if (!diffuserBusy || millis() < clickNextAt) return;

  if (clickPressed) {             // release the button
    setRelay(ALARM_RELAY_PIN, false);
    clickPressed = false;
    clicksLeft--;
    clickNextAt = millis() + CLICK_GAP_MS;
    return;
  }

  if (clicksLeft > 0) {           // press the button
    setRelay(ALARM_RELAY_PIN, true);
    clickPressed = true;
    clickNextAt = millis() + CLICK_PRESS_MS;
    return;
  }

  // Sequence finished.
  diffuserBusy = false;
  alarmState = clickTarget;
  Serial.println(alarmState ? "Diffuser is ON" : "Diffuser is OFF");
}

void applyRelays(bool fan, bool alarm) {
  if (fan != fanState) {
    fanState = fan;
    setRelay(FAN_RELAY_PIN, fan);
    Serial.println(fan ? "Fan ON" : "Fan OFF");
  }
  // Start clicking only when idle; a change that arrives mid-sequence is picked up afterwards
  // (the server is asked again every second).
  if (!diffuserBusy && alarm != alarmState) startDiffuser(alarm);
}

// ---------------- WiFi ----------------
// ---- WiFi: main network, backup network, then own hotspot ----
// The ESP32 tries each network in WIFI_NETWORKS. If none can be joined, it opens its own
// hotspot (AP_SSID) so the controller page still works: connect a phone and open http://192.168.4.1/
bool apActive = false;
int currentNet = 0;               // index in WIFI_NETWORKS being tried / used
unsigned long wifiLostAt = 0;     // when the WiFi connection was last seen missing
unsigned long lastAttemptAt = 0;  // when the current network was last tried
unsigned long wifiConnectedAt = 0;

void startHotspot() {
  if (apActive) return;
  WiFi.mode(WIFI_AP_STA);         // keep trying the networks while the hotspot runs
  WiFi.softAP(AP_SSID, AP_PASSWORD);
  apActive = true;
  Serial.printf("No WiFi found. Hotspot \"%s\" started, controller: http://%s\n",
                AP_SSID, WiFi.softAPIP().toString().c_str());
}

void stopHotspot() {
  if (!apActive) return;
  WiFi.softAPdisconnect(true);
  WiFi.mode(WIFI_STA);
  apActive = false;
  Serial.println("Back on WiFi, hotspot stopped");
}

void tryNetwork(int index) {
  currentNet = index % WIFI_NETWORK_COUNT;
  const WifiNetwork& net = WIFI_NETWORKS[currentNet];
  Serial.printf("Trying WiFi \"%s\"\n", net.ssid);
  WiFi.disconnect(false, false);
  IPAddress localIp(192, 168, net.subnet, ESP32_HOST);
  IPAddress gateway(192, 168, net.subnet, 1);
  API_BASE = net.apiBase;
  if (!WiFi.config(localIp, gateway, SUBNET, gateway, DNS2)) {
    Serial.println("Static IP setup failed, using DHCP");
  }
  WiFi.begin(net.ssid, net.password);
  lastAttemptAt = millis();
}

void announceConnected() {
  Serial.printf("WiFi \"%s\" connected. ESP32 controller: http://%s\n",
                WiFi.SSID().c_str(), WiFi.localIP().toString().c_str());
}

// Prints why the router refused or dropped the ESP32 (shown in the Serial Monitor).
void onWifiDisconnected(WiFiEvent_t event, WiFiEventInfo_t info) {
  uint8_t reason = info.wifi_sta_disconnected.reason;
  const char* hint = "";
  switch (reason) {
    case 201: hint = "network not found: check SSID spelling, 2.4 GHz, channel 1-11"; break;
    case 2: case 15: case 204:
              hint = "wrong password or security type: use WPA2-PSK + AES"; break;
    case 202: hint = "authentication failed: check password / security type"; break;
    case 203: hint = "association failed: check MAC filtering / max clients"; break;
    case 200: hint = "beacon timeout: weak signal, move closer"; break;
  }
  Serial.printf("WiFi disconnected, reason %u %s\n", reason, hint);
}

// Startup: try each network for up to WIFI_CONNECT_TIMEOUT_MS, then fall back to the hotspot.
void connectWiFiAtStartup() {
  static bool eventAdded = false;
  if (!eventAdded) {
    WiFi.onEvent(onWifiDisconnected, ARDUINO_EVENT_WIFI_STA_DISCONNECTED);
    eventAdded = true;
  }
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);

  for (int i = 0; i < WIFI_NETWORK_COUNT; i++) {
    tryNetwork(i);
    while (WiFi.status() != WL_CONNECTED && millis() - lastAttemptAt < WIFI_CONNECT_TIMEOUT_MS) {
      delay(500);
      Serial.print(".");
    }
    Serial.println();
    if (WiFi.status() == WL_CONNECTED) {
      wifiConnectedAt = millis();
      announceConnected();
      return;
    }
  }

  wifiLostAt = millis();
  startHotspot();
  lastAttemptAt = millis();
}

// Called from loop(): never blocks. Switches networks, starts/stops the hotspot.
void manageWiFi() {
  if (WiFi.status() == WL_CONNECTED) {
    if (wifiConnectedAt == 0) {
      wifiConnectedAt = millis();
      announceConnected();
    }
    wifiLostAt = 0;
    // Keep the hotspot a little longer so a phone using it isn't cut off mid-tap.
    if (apActive && millis() - wifiConnectedAt >= HOTSPOT_KEEP_AFTER_WIFI_MS) stopHotspot();
    return;
  }

  if (wifiConnectedAt != 0) {     // just lost the connection
    Serial.println("WiFi lost");
    wifiConnectedAt = 0;
    wifiLostAt = millis();
    lastAttemptAt = millis();     // give auto-reconnect a chance on the same network first
  }
  if (wifiLostAt == 0) wifiLostAt = millis();

  // After every network has had its turn, open the hotspot.
  if (!apActive && millis() - wifiLostAt >= WIFI_CONNECT_TIMEOUT_MS * WIFI_NETWORK_COUNT) startHotspot();

  // Move on to the next network: quickly at first, slower once the hotspot is up.
  unsigned long wait = apActive ? WIFI_RETRY_INTERVAL_MS : WIFI_CONNECT_TIMEOUT_MS;
  if (millis() - lastAttemptAt >= wait) tryNetwork(currentNet + 1);
}

// ---------------- Talking to the XAMPP server ----------------
// Sends a request to API_BASE + endpoint. GET when form is empty, otherwise POST form data.
// Returns the HTTP status (negative = server not reachable). On 200 `doc` holds the reply;
// on another status `error` holds the server's message.
int serverRequest(const char* endpoint, const String& form, JsonDocument& doc, String& error) {
  if (WiFi.status() != WL_CONNECTED) return -1;

  static WiFiClientSecure secureClient;
  static WiFiClient plainClient;
  static bool clientReady = false;
  if (!clientReady) {
    secureClient.setInsecure();   // encrypted, but the server certificate isn't verified
    clientReady = true;
  }

  String url = String(API_BASE) + endpoint;
  bool https = url.startsWith("https://");

  HTTPClient http;
  http.setConnectTimeout(2000);
  http.setTimeout(https ? 8000 : 3000);
  http.setFollowRedirects(HTTPC_STRICT_FOLLOW_REDIRECTS);
  if (https) http.begin(secureClient, url);
  else       http.begin(plainClient, url);

  int code;
  if (form.length()) {
    http.addHeader("Content-Type", "application/x-www-form-urlencoded");
    code = http.POST(form);
  } else {
    code = http.GET();
  }

  if (code < 0) {
    Serial.printf("Server %s unreachable: %s\n", endpoint, http.errorToString(code).c_str());
    http.end();
    return code;
  }

  String body = http.getString();
  http.end();

  if (code != HTTP_CODE_OK) {
    JsonDocument err;
    error = (!deserializeJson(err, body) && err["error"].is<const char*>())
              ? String((const char*)err["error"]) : "Server error " + String(code);
    Serial.printf("Server %s error %d: %s\n", endpoint, code, error.c_str());
    return code;
  }

  if (deserializeJson(doc, body) || !doc["fan"].is<bool>() || !doc["alarm"].is<bool>()) {
    Serial.println("Bad reply from server");
    error = "Bad reply from server";
    return -2;
  }
  return code;
}

// Applies a full server status (from device_status.php or device_control.php).
void applyServerState(JsonDocument& doc) {
  applyRelays(doc["fan"], doc["alarm"]);
  serverMode = (const char*)(doc["mode"] | "auto");
  serverReason = (const char*)(doc["reason"] | "");
  serverOnline = true;
  localOverride = false;
  lastOkAt = millis();
  if (offlineSafe) {
    Serial.println("Server back online");
    offlineSafe = false;
  }
}

void markServerOffline() {
  serverOnline = false;
  if (!offlineSafe && !localOverride && millis() - lastOkAt >= OFFLINE_TIMEOUT_MS) {
    // Lost the server: go to standby so the alarm isn't stuck on.
    Serial.println("Server unreachable -> standby (fan ON, alarm OFF)");
    applyRelays(true, false);
    offlineSafe = true;
  }
}

void pollServer() {
  if (WiFi.status() != WL_CONNECTED) {
    serverOnline = false;
    markServerOffline();
    return;
  }
  JsonDocument doc;
  String error;
  if (serverRequest("device_status.php", "", doc, error) == HTTP_CODE_OK) applyServerState(doc);
  else markServerOffline();
}

// ---------------- ESP32 controller page ----------------
const char INDEX_HTML[] PROGMEM = R"HTML(<!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>ESP32 Mosquito Controller</title>
<style>
  :root{--bg:#f4f6f5;--card:#fff;--text:#1c2421;--muted:#68736f;--border:#dfe5e2;--primary:#0f5a3a;--ok:#1e8449;--danger:#c0392b;--off:#95a5a6}
  *{box-sizing:border-box}
  body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
  header{background:var(--primary);color:#fff;padding:14px 18px;font-weight:700;font-size:1.1rem}
  main{max-width:520px;margin:0 auto;padding:16px;display:grid;gap:12px}
  .card{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:16px}
  .row{display:flex;justify-content:space-between;align-items:center;gap:12px}
  h3{margin:0}
  .muted{color:var(--muted);font-size:.88rem;margin:2px 0 0}
  .seg{display:inline-flex;gap:4px;background:#eef2f0;padding:4px;border-radius:10px}
  .seg button{border:0;background:transparent;padding:9px 18px;border-radius:8px;font:inherit;cursor:pointer;color:var(--muted)}
  .seg button.active{background:#fff;color:var(--text);font-weight:600;box-shadow:0 1px 2px rgba(0,0,0,.1)}
  .switch{min-width:96px;padding:12px 18px;border:0;border-radius:10px;font:inherit;font-weight:700;color:#fff;background:var(--off);cursor:pointer}
  .switch.on{background:var(--ok)}
  .switch:disabled{opacity:.5;cursor:not-allowed}
  .badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.8rem;font-weight:700;color:#fff;background:var(--off)}
  .badge.ok{background:var(--ok)} .badge.bad{background:var(--danger)}
  .err{background:#fdecea;color:#922b21;padding:10px 12px;border-radius:10px;display:none}
  a{color:var(--primary)}
</style></head><body>
<header>🦟 ESP32 Mosquito Controller</header>
<main>
  <div class="card">
    <div class="row"><div><h3>Mode</h3><p class="muted" id="hint">Loading…</p></div>
      <div class="seg"><button id="mAuto">Auto</button><button id="mManual">Manual</button></div></div>
  </div>
  <div class="card row"><div><h3>🌀 Fan</h3><p class="muted">Relay 2 · GPIO 26</p></div>
    <button class="switch" id="fan" disabled>—</button></div>
  <div class="card row"><div><h3>💨 Diffuser</h3><p class="muted">Relay 1 · GPIO 27 · 2 clicks ON (mode 2), 1 click OFF</p></div>
    <button class="switch" id="alarm" disabled>—</button></div>
  <div class="card">
    <div class="row"><div><h3>Diffuser out of step?</h3>
      <p class="muted">If the diffuser is on when this page says OFF (or the other way round),
      press Sync until the diffuser matches the page. Each press is one click.</p></div>
      <button class="switch" id="sync" style="background:#2e86c1">Sync</button></div>
  </div>
  <div class="card">
    <h3>Status</h3>
    <p id="reason" style="font-weight:600;margin:6px 0">—</p>
    <p class="muted">XAMPP server: <span id="srv" class="badge">—</span></p>
    <p class="muted">Network: <span id="net">—</span></p>
    <p class="muted">ESP32 IP: <span id="ip">—</span> · Signal: <span id="rssi">—</span> dBm</p>
    <p class="muted"><a id="site" href="#" target="_blank">Open website Controls page →</a></p>
  </div>
  <div class="err" id="err"></div>
</main>
<script>
let st=null,busy=false;const $=id=>document.getElementById(id);
async function call(path,method){
  busy=true;
  try{
    const r=await fetch(path,{method:method||'GET',cache:'no-store'});
    const d=await r.json(); if(!r.ok) throw new Error(d.error||'Request failed');
    st=d; $('err').style.display='none'; render();
  }catch(e){ $('err').textContent=e.message; $('err').style.display='block'; }
  finally{ busy=false; }
}
function render(){
  const online=st.serverOnline, manual=st.mode==='manual'||!online;
  $('mAuto').classList.toggle('active',online&&st.mode==='auto');
  $('mManual').classList.toggle('active',online&&st.mode==='manual');
  $('mAuto').disabled=$('mManual').disabled=!online;
  $('hint').textContent=!online?'Server offline: direct control from this ESP32.'
    :manual?'Manual: you switch the relays.':'Auto: the camera detections control the relays.';
  for(const k of ['fan','alarm']){const b=$(k),busy=k==='alarm'&&st.diffuserBusy;b.textContent=busy?'…':(st[k]?'ON':'OFF');b.classList.toggle('on',st[k]);b.disabled=!manual||busy;}
  $('reason').textContent=st.reason||'—';
  $('srv').textContent=online?'online':'offline';$('srv').className='badge '+(online?'ok':'bad');
  $('net').textContent=st.network;$('ip').textContent=st.ip;$('rssi').textContent=st.rssi||'—';$('site').href=st.site;
}
$('mAuto').onclick=()=>call('/mode?m=auto','POST');
$('mManual').onclick=()=>call('/mode?m=manual','POST');
$('fan').onclick=()=>st&&call('/relay?r=fan&on='+(st.fan?0:1),'POST');
$('alarm').onclick=()=>st&&call('/relay?r=alarm&on='+(st.alarm?0:1),'POST');
$('sync').onclick=()=>call('/sync','POST');
call('/status');setInterval(()=>{if(!busy)call('/status')},1500);
</script></body></html>)HTML";

void sendStatus(int code = 200, const char* error = nullptr) {
  JsonDocument doc;
  if (error) doc["error"] = error;
  doc["mode"] = serverOnline ? serverMode : String("offline");
  doc["fan"] = fanState;
  doc["alarm"] = diffuserBusy ? clickTarget : alarmState;
  doc["diffuserBusy"] = diffuserBusy;
  doc["serverOnline"] = serverOnline;
  doc["reason"] = serverOnline ? serverReason
                  : (localOverride ? String("Direct control (server offline)")
                                   : String("Server offline: standby"));
  bool onWifi = WiFi.status() == WL_CONNECTED;
  doc["ip"] = onWifi ? WiFi.localIP().toString() : WiFi.softAPIP().toString();
  doc["rssi"] = onWifi ? WiFi.RSSI() : 0;
  doc["network"] = onWifi ? String("WiFi ") + WiFi.SSID()
                          : (apActive ? String("Hotspot ") + AP_SSID + " (no WiFi found)" : String("No WiFi"));
  String site = String(API_BASE);
  site.replace("api/", "controls.php");
  doc["site"] = site;

  String out;
  serializeJson(doc, out);
  web.send(code, "application/json", out);
}

// Forward a change to the XAMPP server; if it can't be reached, apply it locally.
void handleMode() {
  String m = web.arg("m");
  if (m != "auto" && m != "manual") { sendStatus(400, "m must be auto or manual"); return; }
  if (diffuserBusy) { sendStatus(409, "Diffuser is still clicking, wait a moment."); return; }

  JsonDocument doc;
  String error;
  int code = serverRequest("device_control.php", "mode=" + m, doc, error);
  if (code == HTTP_CODE_OK) {
    applyServerState(doc);
    sendStatus();
  } else if (code > 0) {
    sendStatus(code, error.c_str());
  } else {
    serverOnline = false;
    sendStatus(503, "XAMPP server offline: mode can't be changed. Use the Fan/Alarm buttons directly.");
  }
}

void handleRelay() {
  String r = web.arg("r");
  bool on = web.arg("on") == "1";
  if (r != "fan" && r != "alarm") { sendStatus(400, "r must be fan or alarm"); return; }
  if (diffuserBusy) { sendStatus(409, "Diffuser is still clicking, wait a moment."); return; }

  JsonDocument doc;
  String error;
  String form = "relay=" + r + "&on=" + (on ? "1" : "0");
  int code = serverRequest("device_control.php", form, doc, error);
  if (code == HTTP_CODE_OK) {
    applyServerState(doc);
    sendStatus();
    return;
  }
  if (code > 0) {
    // Server answered with an error (e.g. still in Auto mode).
    sendStatus(code, error.c_str());
    return;
  }

  // Server offline: switch the relay directly.
  serverOnline = false;
  localOverride = true;
  offlineSafe = false;
  if (r == "fan") applyRelays(on, alarmState);
  else            applyRelays(fanState, on);
  sendStatus();
}

void setupWebServer() {
  web.on("/", HTTP_GET, []() { web.send_P(200, "text/html", INDEX_HTML); });
  web.on("/status", HTTP_GET, []() { sendStatus(); });
  web.on("/mode", HTTP_POST, handleMode);
  web.on("/relay", HTTP_POST, handleRelay);
  web.on("/sync", HTTP_POST, []() {
    if (diffuserBusy) { sendStatus(409, "Diffuser is still clicking, wait a moment."); return; }
    syncClick();
    sendStatus();
  });
  web.onNotFound([]() { web.send(404, "text/plain", "Not found"); });
  web.begin();
}

// ---------------- Main ----------------
void setup() {
  Serial.begin(115200);
  pinMode(ALARM_RELAY_PIN, OUTPUT);
  pinMode(FAN_RELAY_PIN, OUTPUT);

  // Start in standby until the server answers: fan on, alarm off.
  fanState = true;
  alarmState = false;
  setRelay(FAN_RELAY_PIN, true);
  setRelay(ALARM_RELAY_PIN, false);

  Serial.println("Mosquito relay controller starting");
  connectWiFiAtStartup();
  setupWebServer();
  lastOkAt = millis();
}

void loop() {
  web.handleClient();
  updateDiffuser();
  manageWiFi();

  // Don't talk to the server while clicking: a slow request would hold the button down too long.
  if (diffuserBusy) return;

  unsigned long interval = serverOnline ? POLL_INTERVAL_MS : OFFLINE_POLL_INTERVAL_MS;
  if (millis() - lastPollAt >= interval) {
    lastPollAt = millis();
    pollServer();
  }
}
