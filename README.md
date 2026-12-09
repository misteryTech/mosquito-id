# MosquitoID

MosquitoID identifies mosquitoes from photos and controls a fan and a repellent diffuser through an ESP32 board. When it detects a dengue mosquito (genus *Aedes*, mainly *Aedes aegypti* and *Aedes albopictus*), the website raises an alarm on every open page and the ESP32 can run the diffuser and stop the fan.

Full documentation: [docs/SYSTEM_DOCUMENTATION.md](docs/SYSTEM_DOCUMENTATION.md) (also as a [Word file](docs/MosquitoID_System_Documentation.docx)).

## Features

- Identify a mosquito from an uploaded photo or the camera, using the Kindwise insect.id service
- Auto detect: the camera watches for movement and saves a frame only when a mosquito is identified
- Gallery of every captured mosquito photo, with dengue and auto-capture tags
- Dengue alarm with a siren, flashing tab title and photo of the detected mosquito
- Species guide with 24 mosquito species and their diseases, habitat and prevention
- History of every check
- Auto and Manual control of the fan and diffuser from the website or from the ESP32's own page

## How it is built

| Part | Runs on | Job |
|---|---|---|
| Website | PC with XAMPP (Apache, PHP 8.1+, SQLite) | Identification, storage, dengue alarm, relay decisions |
| Controller | ESP32 with a 2-channel relay module | Checks the website every second and switches the relays; serves a control page at its own IP |

| Relay | ESP32 pin | Device |
|---|---|---|
| Relay 1 | GPIO 27 | Diffuser button (2 clicks on in mode 2, 1 click off) |
| Relay 2 | GPIO 26 | Fan |

## Setup

### Website

1. Put the project in `C:\xampp\htdocs\MOSQUITO`.
2. Install dependencies: `php composer.phar install` (download `composer.phar` from getcomposer.org if needed).
3. Copy `config.local.example.php` to `config.local.php` and set `kindwise_api_key`.
4. Start Apache in XAMPP and open http://localhost/MOSQUITO/

The database is created on the first request.

The camera only works on `localhost` or over HTTPS. From a phone on the same WiFi, use `https://<PC IP>/MOSQUITO/` and accept the certificate warning.

### ESP32

1. Open `mosquito/mosquito_esp32` in VS Code with PlatformIO.
2. Set the WiFi network at the top of `src/main.cpp` (`WIFI_NETWORKS`): name, password, router subnet and website address. Default: `densor` (router 192.168.5.1), ESP32 at 192.168.5.40, website PC at 192.168.5.51.
3. Upload. On this board, hold BOOT while the terminal shows `Connecting......`.
4. Turn the diffuser off by hand before the ESP32 starts.

The control page is then at `http://<ESP32 IP>/` (192.168.5.40 by default). The PC running XAMPP must have the address set in `apiBase` (192.168.5.51)..

## Project layout

| Path | Purpose |
|---|---|
| `index.php`, `species.php`, `history.php`, `controls.php` | Website pages |
| `api/` | Endpoints for identification, gallery, and device control |
| `lib/` | Database, identification, image handling, relay logic |
| `assets/` | JavaScript and CSS |
| `mosquito/mosquito_esp32/` | ESP32 firmware (PlatformIO) |
| `docs/` | System documentation |

## Limitations

- A photo cannot always separate closely related species; low-confidence results are genus-level only.
- The ESP32 cannot sense the diffuser. If it gets out of step, use the Sync button on the ESP32 page.
- The website has no login. Anyone on the same network can open the Controls page.
