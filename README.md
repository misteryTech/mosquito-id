# MosquitoID: mosquito identification system (PHP)

Identify mosquitoes from a **camera capture** or an **uploaded photo**. The system:

1. **Validates** the file (real type check, size limit, re-encodes the image and strips EXIF/GPS).
2. **Checks whether it is a mosquito**, and rejects look-alikes such as crane flies, midges and gnats.
3. **Identifies** the species, or the genus when the species can't be determined from a photo, using Claude's vision model
   (`claude-opus-5-5`), with a confidence score, the features it saw, and other possible species.
4. Shows **species information**: diseases, risk level, habitat, biting behavior and prevention. It uses the built-in
   catalog of 24 important species (Aedes, Anopheles, Culex, Mansonia, Armigeres, Toxorhynchites and others)
   and falls back to information from the AI for species not in the catalog.
5. Saves every check to a **history** (SQLite).

## Requirements
- XAMPP / PHP 8.1+ with `curl`, `gd`, `fileinfo`, `pdo_sqlite` (all enabled in default XAMPP)
- An Anthropic API key: https://console.anthropic.com

## Setup
```bash
php composer.phar install          # only if the vendor/ folder is missing
copy config.local.example.php config.local.php   # then paste your API key in it
```

### Run with XAMPP
Copy or link this folder into `C:\xampp\htdocs\MOSQUITO`, start Apache, and open
http://localhost/MOSQUITO/

### Or run with PHP's built-in server
```bash
C:\xampp\php\php.exe -S localhost:8000
```
Then open http://localhost:8000

> **Camera:** browsers only allow camera access on `localhost` or over **HTTPS**. To use a phone on your LAN,
> serve the site over HTTPS (for example with XAMPP's SSL vhost, or an ngrok/Cloudflare tunnel).

## Structure
| Path | Purpose |
|---|---|
| `index.php` | Identify page (upload and camera tabs, result card) |
| `species.php` | Searchable species guide |
| `history.php` | Past identifications |
| `api/identify.php` | POST endpoint: validate image → AI identification → catalog match → save |
| `lib/identifier.php` | Image normalization and the Claude API call (structured JSON output) |
| `lib/db.php`, `lib/species_seed.php` | SQLite schema, species catalog, history |
| `config.php` | Settings (model, effort, size limits) |

To add a species, add an entry to `lib/species_seed.php`, delete `data/mosquito.sqlite`, and reload. The catalog is
rebuilt on the next request. Deleting the database also clears the history.

## Accuracy note
Identifying mosquitoes from a photo has limits. Sibling species (for example the *Anopheles gambiae* complex, or *Culex pipiens*
vs *quinquefasciatus*) need a microscope or a DNA test to tell apart, and the system reports these at species-group or genus level.
Use sharp, close-up photos in good light.
