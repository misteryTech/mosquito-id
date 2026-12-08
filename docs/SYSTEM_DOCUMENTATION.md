# MosquitoID System Documentation

Version: December 2026

## 1. Overview

MosquitoID identifies mosquitoes from photos and controls two devices through an ESP32 board: a fan and a repellent diffuser. When the system detects a dengue mosquito (genus *Aedes*, mainly *Aedes aegypti* and *Aedes albopictus*), the website raises an alarm, and the ESP32 can run the diffuser and stop the fan.

The system has two parts:

| Part | Runs on | Job |
|---|---|---|
| Website | PC with XAMPP (Apache + PHP + SQLite) | Takes photos, identifies the insect, stores results, decides what the relays should do, raises the dengue alarm |
| Controller | ESP32 with a 2-channel relay module | Asks the website every second what the relays should do, switches them, and serves its own control page |

All decisions are made on the website. The ESP32 only follows them. The one exception is when the website cannot be reached; then the ESP32 page can switch the relays directly.

## 2. How it works

1. A user uploads a photo, takes one with the camera, or leaves the camera on Auto detect.
2. The website checks the file, resizes it to at most 1568 px, removes the photo's metadata, and sends it to the Kindwise insect.id service.
3. The result says whether the insect is a mosquito, and if so, its genus or species and a confidence score.
4. If the species is in the built-in catalog of 24 species, the website shows the catalog's information (diseases, risk level, habitat, biting behavior, prevention).
5. The result is saved in the database and the photo is saved in `uploads/`.
6. If the mosquito is a dengue vector, every open page of the website shows the dengue alarm.
7. The ESP32 reads the new relay state on its next check (within 1 second) and switches the fan and diffuser.

A detection counts as a dengue vector when any of these is true:

- the genus is *Aedes*
- the scientific name starts with "Aedes"
- the identification result or the catalog entry lists dengue as a disease

## 3. Hardware

### 3.1 Parts

- ESP32 DevKit (esp32dev), USB-serial chip CH340
- 2-channel relay module, active LOW
- Fan
- Diffuser with a push button
- 5 V supply for the relay module

### 3.2 Wiring

| Relay | ESP32 pin | Connected device | How it is switched |
|---|---|---|---|
| Relay 1 | GPIO 27 | Diffuser (wired across its push button) | Short clicks on its button. The button cycles off, mode 1, mode 2, off. The system uses mode 2 only: 2 clicks turn it on in mode 2, 1 click turns it off |
| Relay 2 | GPIO 26 | Fan | Held on or off |

Relay module VCC goes to 5 V (VIN on the ESP32) and GND to GND. If a relay works backwards (on when it should be off), set `RELAY_ACTIVE_LOW` to `false` in `main.cpp`.

### 3.3 Network

| Device | Address |
|---|---|
| WiFi network | `misterytech_micro` (2.4 GHz), backup `densor` |
| Gateway / hotspot | 192.168.42.1 |
| PC running XAMPP | 192.168.42.51 |
| ESP32 (static) | 192.168.42.40 |

The ESP32 uses a fixed address so its control page is always at http://192.168.42.40. The PC should also have a fixed address, because the ESP32 looks for the website at 192.168.42.51. To set it on Windows: Settings > Network > Wi-Fi > misterytech_micro > IP assignment > Edit > Manual. Use IP 192.168.42.51, prefix length 24, gateway 192.168.42.1, DNS 192.168.42.1.

## 4. Installation

### 4.1 Website

Requirements: XAMPP with PHP 8.1 or newer, with the `curl`, `gd`, `fileinfo` and `pdo_sqlite` extensions (enabled by default in XAMPP), and a Kindwise insect.id API key.

1. Put the project folder at `C:\xampp\htdocs\MOSQUITO`.
2. If the `vendor/` folder is missing, run `php composer.phar install` in that folder.
3. Copy `config.local.example.php` to `config.local.php` and enter the insect.id key in `kindwise_api_key`.
4. Start Apache from the XAMPP Control Panel. To have it start with Windows, run the Control Panel as Administrator and tick the Service box next to Apache.
5. Open http://localhost/MOSQUITO/

The database (`data/mosquito.sqlite`) and the species catalog are created on the first request.

### 4.2 ESP32 firmware

The firmware is a PlatformIO project in `mosquito/mosquito_esp32`. It needs the ArduinoJson library, which PlatformIO installs from `platformio.ini`.

1. Open the folder in VS Code with the PlatformIO extension.
2. Check the settings at the top of `src/main.cpp`: WiFi name and password, static IP, and `API_BASE` (the website address).
3. Connect the ESP32 by USB and click PlatformIO: Upload.
4. When the terminal shows `Connecting......`, hold the BOOT button until `Writing at 0x...` appears. This board does not enter upload mode on its own. A 10 µF capacitor between EN and GND removes the need to hold BOOT.
5. Press EN/RST after the upload.
6. Open the Serial Monitor at 115200 baud. A working board prints `WiFi connected. ESP32 controller: http://192.168.42.40`.

Turn the diffuser off by hand before the ESP32 starts. The ESP32 cannot sense the diffuser and assumes it is off at startup.

## 5. Using the website

The menu has four pages: Identify, Species Guide, History and Controls.

### 5.1 Identify

The top of the page has a control bar with the ESP32 status, the Auto/Manual switch, and Fan and Diffuser buttons.

To check one photo:

- Upload tab: choose or drag in a JPG, PNG, WebP or GIF up to 8 MB, then press Identify mosquito.
- Camera tab: press Start camera, then Capture, then Identify mosquito.

The result shows the species or genus, confidence, risk level, diseases, habitat, biting behavior and prevention. Below the result is the gallery of every photo identified as a mosquito, newest first. Each card shows the species, confidence, and tags for dengue and auto captures. Clicking a photo opens it at full size.

### 5.2 Auto detect

Auto detect keeps the camera watching and captures mosquitoes without anyone pressing a button.

1. Open the Camera tab and press Start camera.
2. Press Auto detect so it reads ON.

The browser compares camera frames about every 0.7 seconds. When the picture changes enough, it sends one frame for identification. It waits at least 6 seconds between checks. Frames that are not mosquitoes are discarded and not saved. Frames that are mosquitoes are saved, shown in the result panel, and added to the gallery.

Each check uses one insect.id credit. If the credits run out, Auto detect switches itself off.

Settings in `assets/app.js`:

| Setting | Default | Meaning |
|---|---|---|
| `MIN_GAP_MS` | 6000 | Minimum time between two checks |
| `MOTION_RATIO` | 0.015 | Share of the picture that must change to count as movement. Raise it if wind or light changes cause checks; lower it if mosquitoes are missed |
| `MOTION_PIXEL_DIFF` | 28 | How much a pixel's brightness must change to count as changed |

### 5.3 Dengue alarm

When a new dengue mosquito is detected, every open page of the website shows a red full-screen alert with the photo, species, confidence, time and basic advice. A siren plays, the tab title flashes, and phones vibrate where supported.

The alarm runs until someone presses "Acknowledge & stop alarm", or for at most 5 minutes. Acknowledging in one tab closes the alert in the other tabs of the same browser. A page that is opened later only alarms for detections from the last 2 minutes.

Browsers block sound until the user has clicked or tapped the page once. If the alert appears before that, it shows a note asking for a tap to turn the sound on.

### 5.4 Controls

The Controls page shows the mode, the fan and diffuser states, the reason for the current state, whether the ESP32 is online, and the last detection. It also links to the ESP32's own control page.

Auto mode:

- The fan is on by default.
- After a mosquito is detected, the fan turns off for 30 seconds.
- After a dengue mosquito is detected, the diffuser turns on for 10 seconds.

Manual mode:

- The Fan and Diffuser buttons switch the relays.
- Detections do not change the relays.
- Switching from Auto to Manual keeps the relays as they are at that moment.

The Auto mode times are set in `config.php` with `fan_off_seconds` and `alarm_seconds`. A longer `alarm_seconds`, such as 300, gives the diffuser time to work; the default of 10 seconds is short.

### 5.5 Species Guide and History

Species Guide lists the 24 catalog species and can be searched by name, genus or disease.

History lists the last 100 checks, including non-mosquito results from uploads and manual captures. Records can be deleted there, which also deletes the photo.

## 6. ESP32 control page

Open http://192.168.42.40 from any phone or PC on the same WiFi. The page has the same Auto/Manual switch and Fan and Diffuser buttons as the website, plus the WiFi signal strength.

When the website is online, button presses on this page are sent to the website, so all control pages stay in step.

When the website is offline:

- The page says the server is offline and the Fan and Diffuser buttons switch the relays directly.
- The mode cannot be changed, because Auto mode needs the website.
- If nobody uses the buttons, the ESP32 goes to standby after 15 seconds: fan on, diffuser off.
- When the website comes back, its settings take over again.

### WiFi networks and fallback hotspot

The ESP32 tries these networks in order. Both must use 192.168.42.x addresses, with the PC at 192.168.42.51.

| Order | Network (SSID) | Password |
|---|---|---|
| 1 (main) | `misterytech_micro` | `123456789` |
| 2 (backup) | `densor` | `123456789` |

Each network gets 15 seconds. If neither can be joined, the ESP32 opens its own WiFi network:

| Setting | Value |
|---|---|
| Network name (SSID) | `densor-esp32` |
| Password | `123456789` |
| Control page | http://192.168.4.1 |

Connect a phone to `densor-esp32` and open http://192.168.4.1. The page works in offline mode: the Fan and Diffuser buttons switch the relays directly, and the Network line shows "Hotspot densor-esp32 (no WiFi found)".

While the hotspot is on, the ESP32 tries the next network every 30 seconds. When it joins one, it goes back to following the website and closes the hotspot one minute later. If the connection drops later, it tries the same network again, then the other one, and opens the hotspot if both fail. The networks, hotspot name, password and timings are set at the top of `src/main.cpp` (`WIFI_NETWORKS`, `AP_SSID`, `AP_PASSWORD`, `WIFI_CONNECT_TIMEOUT_MS`, `WIFI_RETRY_INTERVAL_MS`, `HOTSPOT_KEEP_AFTER_WIFI_MS`).

### Diffuser clicking

Each click holds the button for 200 ms and then waits 300 ms. During a click sequence the diffuser button shows "…", other changes are refused, and the ESP32 stops contacting the website. This prevents a slow network request from holding the button down long enough to count as a long press.

Settings in `src/main.cpp`:

| Setting | Default |
|---|---|
| `DIFFUSER_ON_CLICKS` | 2 (off to mode 1 to mode 2) |
| `DIFFUSER_OFF_CLICKS` | 1 (mode 2 to off) |
| `CLICK_PRESS_MS` | 200 |
| `CLICK_GAP_MS` | 300 |

If the diffuser gets out of step with what the website shows (for example after someone presses its button by hand), press Sync on the ESP32 page until the diffuser matches. Sync sends one click and does not change the state the system remembers.

## 7. Files

| Path | Purpose |
|---|---|
| `index.php` | Identify page: upload, camera, Auto detect, result, gallery, control bar |
| `species.php` | Species Guide |
| `history.php` | History |
| `controls.php` | Controls page |
| `partials/layout.php` | Page header, menu and footer; loads the dengue alarm on every page |
| `assets/app.js` | Upload, camera, Auto detect, result display, gallery |
| `assets/device.js` | Control bar and Controls page logic |
| `assets/alert.js` | Dengue alarm |
| `assets/style.css` | Styles |
| `api/identify.php` | Receives a photo, identifies it, saves it |
| `api/captures.php` | Lists saved mosquito photos for the gallery |
| `api/device_status.php` | Called by the ESP32; returns the relay states |
| `api/device_control.php` | Called by the control pages; reads and changes mode and relays |
| `lib/kindwise.php` | insect.id request and result mapping |
| `lib/identifier.php` | Image resizing and cleanup |
| `lib/db.php` | Database tables, catalog, history |
| `lib/device.php` | Mode, relay logic, dengue check |
| `lib/species_seed.php` | The 24 catalog species |
| `config.php` | Settings |
| `config.local.php` | API key (not shared) |
| `data/mosquito.sqlite` | Database |
| `uploads/` | Saved photos |
| `mosquito/mosquito_esp32/src/main.cpp` | ESP32 firmware |
| `mosquito/mosquito_esp32/platformio.ini` | ESP32 build settings |

`.htaccess` files block web access to `config*.php`, `vendor/`, `lib/`, `partials/` and `data/`, and let `uploads/` serve only `.jpg` files.

## 8. API reference

All endpoints return JSON.

### POST `api/identify.php`

Send either a file in the form field `photo`, or a data URL in `image_data`. Add `auto=1` for Auto detect; then results that are not mosquitoes are not saved.

Response: `saved`, `id`, `image`, `result` (identification fields), `catalog` (catalog entry or null), `match_type` (`species`, `genus` or `none`).

### GET `api/captures.php`

Returns `count` and `items`, the saved mosquito photos (up to 300). Each item has `id`, `image`, `name`, `common_name`, `confidence`, `dengue`, `source` (`upload`, `camera` or `auto`), `created_at`.

### GET `api/device_status.php`

Used by the ESP32. Records that the ESP32 is online and returns:

```json
{"fan": true, "alarm": false, "mode": "auto", "reason": "Standby"}
```

`alarm` is the diffuser relay.

### GET / POST `api/device_control.php`

GET returns the mode, `fan`, `alarm`, `reason`, the latest detection, the ESP32's online state and IP, and the Auto mode timings.

POST changes:

- `mode=auto` or `mode=manual`
- `relay=fan` or `relay=alarm` with `on=1` or `on=0` (Manual mode only; returns 409 in Auto mode)

### ESP32 endpoints (http://192.168.42.40)

| Method | Path | Purpose |
|---|---|---|
| GET | `/` | Control page |
| GET | `/status` | Current state as JSON |
| POST | `/mode?m=auto` or `m=manual` | Change mode (forwarded to the website) |
| POST | `/relay?r=fan` or `r=alarm`, `&on=1` or `0` | Switch a relay (forwarded, or applied directly if the website is offline) |

## 9. Configuration

`config.php`:

| Setting | Default | Meaning |
|---|---|---|
| `provider` | `kindwise` | Identification service |
| `max_upload_bytes` | 8 MB | Largest accepted photo |
| `max_image_side` | 1568 | Photos are resized to this size before identification |
| `fan_off_seconds` | 30 | Auto mode: fan off time after a mosquito |
| `alarm_seconds` | 10 | Auto mode: diffuser on time after a dengue mosquito |

`config.local.php` holds `kindwise_api_key` and overrides any setting above.

`src/main.cpp`:

| Setting | Default |
|---|---|
| `WIFI_NETWORKS` | misterytech_micro, then densor (passwords set in the file) |
| `LOCAL_IP` | 192.168.42.40 |
| `API_BASE` | http://192.168.42.51/MOSQUITO/api/ |
| `ALARM_RELAY_PIN` | 27 (diffuser) |
| `FAN_RELAY_PIN` | 26 |
| `POLL_INTERVAL_MS` | 1000 |
| `OFFLINE_TIMEOUT_MS` | 15000 |

To point the ESP32 at the online copy of the site on Hostinger instead of the PC, set `API_BASE` to `https://lightpink-yak-189167.hostingersite.com/MOSQUITO/api/`. The firmware supports HTTPS.

## 10. Troubleshooting

| Problem | Cause and fix |
|---|---|
| Browser says "192.168.42.51 refused to connect" | Apache is not running. Start it in the XAMPP Control Panel, and set it as a service so it starts with Windows. |
| Browser says "192.168.42.40 refused to connect" | The ESP32 is running older firmware without the control page. Upload the current firmware. |
| "Camera is not supported here" | The page was opened over plain http from another device. Open https://192.168.42.51/MOSQUITO/ and accept the certificate warning, or use http://localhost on the PC itself. |
| Upload fails with "Wrong boot mode detected" | Hold BOOT while the terminal shows `Connecting......`. |
| Controls page shows the ESP32 offline | Check that the ESP32 is powered and on `misterytech_micro`, that the PC still has 192.168.42.51, and that Apache is running. |
| Serial Monitor shows `Server ... unreachable` | Same checks as above. The firewall rule for Apache (httpd.exe) must allow the network profile in use. |
| Diffuser does the opposite of the buttons (OFF turns it on, ON turns it off) | It got out of step with the ESP32. Open http://192.168.42.40 and press Sync until the diffuser matches the page. Each press is one click. |
| Diffuser misses clicks | Raise `CLICK_PRESS_MS` (for example to 300) and `CLICK_GAP_MS` (for example to 500). |
| No alarm sound | Click or tap the page once so the browser allows sound. |
| "credits or rate limit exhausted" | The insect.id account is out of credits. Add credits or wait for the limit to reset. |

## 11. Limitations

- A photo cannot always separate closely related species. Some groups need a microscope or a DNA test. Low-confidence results should be treated as genus-level only.
- The ESP32 does not sense the diffuser's real state; it tracks the clicks it has sent.
- The website has no login. Anyone on the same WiFi can open the Controls page and switch the relays.
- Auto detect only runs while a browser tab has the camera open.
- The local website and the Hostinger copy have separate databases. The ESP32 follows whichever one `API_BASE` points to.
