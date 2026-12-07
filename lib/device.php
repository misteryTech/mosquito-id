<?php
// ESP32 relay control: stores the mode and manual relay states, and computes what the relays
// should be doing right now. The ESP32 only applies what this returns.
declare(strict_types=1);

require_once __DIR__ . '/db.php';

const DEVICE_DEFAULTS = [
    'mode'      => 'auto',   // auto | manual
    'fan'       => '1',      // manual fan state
    'alarm'     => '0',      // manual alarm state
    'last_seen' => '',       // last time the ESP32 checked in (unix time)
    'device_ip' => '',
];

function device_table(): PDO
{
    $pdo = db();
    $pdo->exec('CREATE TABLE IF NOT EXISTS device_state (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    return $pdo;
}

function device_get(): array
{
    $rows = device_table()->query('SELECT key, value FROM device_state')->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_merge(DEVICE_DEFAULTS, $rows);
}

function device_set(array $values): void
{
    $stmt = device_table()->prepare('INSERT INTO device_state (key, value) VALUES (:k, :v)
        ON CONFLICT(key) DO UPDATE SET value = excluded.value');
    foreach ($values as $k => $v) {
        if (array_key_exists($k, DEVICE_DEFAULTS)) {
            $stmt->execute([':k' => $k, ':v' => (string) $v]);
        }
    }
}

/** Dengue vector if the AI listed dengue, the catalog species lists dengue, or the genus is Aedes. */
function is_dengue_vector(bool $isMosquito, array $result, string $name, string $catalogDiseases): bool
{
    if (!$isMosquito) {
        return false;
    }
    $genus = strtolower(trim((string) ($result['genus'] ?? '')));
    $diseaseText = strtolower(implode(' ', (array) ($result['diseases'] ?? [])) . ' ' . $catalogDiseases);
    return str_contains($diseaseText, 'dengue')
        || $genus === 'aedes'
        || str_starts_with(strtolower($name), 'aedes ');
}

/** Latest identification, with mosquito / dengue flags and its age in seconds. */
function latest_detection(): ?array
{
    $row = db()->query('SELECT i.id, i.created_at, i.image_path, i.is_mosquito, i.scientific_name, i.confidence, i.result_json,
            s.diseases AS catalog_diseases
        FROM identifications i LEFT JOIN species s ON s.id = i.species_id
        ORDER BY i.id DESC LIMIT 1')->fetch();
    if (!$row) {
        return null;
    }

    $result   = json_decode((string) $row['result_json'], true) ?: [];
    $name     = (string) ($row['scientific_name'] ?: ($result['scientific_name'] ?? ''));
    $mosquito = (bool) $row['is_mosquito'];
    $dengue   = is_dengue_vector($mosquito, $result, $name, (string) $row['catalog_diseases']);

    return [
        'id'          => (int) $row['id'],
        'mosquito'    => $mosquito,
        'dengue'      => $dengue,
        'species'     => $name !== '' ? $name : (string) ($result['genus'] ?? ''),
        'confidence'  => (int) $row['confidence'],
        'created_at'  => (string) $row['created_at'],
        'image'       => (string) $row['image_path'],
        'common_name' => (string) ($result['common_name'] ?? ''),
        'age_seconds' => max(0, time() - (int) strtotime((string) $row['created_at'])),
    ];
}

/** Full status: mode, what the relays should be right now, latest detection, ESP32 online state. */
function device_status(): array
{
    $config = require __DIR__ . '/../config.php';
    $state  = device_get();
    $det    = latest_detection();

    if ($state['mode'] === 'manual') {
        $fan   = $state['fan'] === '1';
        $alarm = $state['alarm'] === '1';
        $reason = 'Manual control';
    } else {
        // Auto: fan on standby; off for a while after a mosquito; diffuser (alarm relay) on for a while for dengue.
        $fanOffFor = (int) $config['fan_off_seconds'];
        $alarmFor  = (int) $config['alarm_seconds'];
        $recentMosquito = $det && $det['mosquito'] && $det['age_seconds'] < $fanOffFor;
        $recentDengue   = $det && $det['dengue'] && $det['age_seconds'] < $alarmFor;
        $fan   = !$recentMosquito;
        $alarm = $recentDengue;
        $reason = $recentDengue ? 'Dengue mosquito detected'
            : ($recentMosquito ? 'Mosquito detected, fan paused' : 'Standby');
    }

    $lastSeen = (int) $state['last_seen'];

    return [
        'mode'       => $state['mode'],
        'fan'        => $fan,
        'alarm'      => $alarm,
        'reason'     => $reason,
        'detection'  => $det,
        'device'     => [
            'online'       => $lastSeen > 0 && time() - $lastSeen <= 10,
            'last_seen'    => $lastSeen > 0 ? date('c', $lastSeen) : '',
            'ip'           => $state['device_ip'],
        ],
        'settings'   => [
            'fan_off_seconds' => (int) $config['fan_off_seconds'],
            'alarm_seconds'   => (int) $config['alarm_seconds'],
        ],
    ];
}
