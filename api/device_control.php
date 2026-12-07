<?php
// Used by the Controls page.
//   GET  -> full status (mode, relay states, latest detection, ESP32 online)
//   POST mode=auto|manual        -> switch mode
//   POST relay=fan|alarm on=0|1  -> set a relay (manual mode only)

declare(strict_types=1);

require_once __DIR__ . '/../lib/device.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode  = $_POST['mode'] ?? null;
    $relay = $_POST['relay'] ?? null;

    if ($mode !== null) {
        if (!in_array($mode, ['auto', 'manual'], true)) {
            reply(400, ['error' => 'mode must be auto or manual']);
        }
        if ($mode === 'manual') {
            // Start manual mode from whatever the relays are doing right now, so nothing jumps.
            $now = device_status();
            device_set(['mode' => 'manual', 'fan' => $now['fan'] ? '1' : '0', 'alarm' => $now['alarm'] ? '1' : '0']);
        } else {
            device_set(['mode' => 'auto']);
        }
    } elseif ($relay !== null) {
        if (!in_array($relay, ['fan', 'alarm'], true)) {
            reply(400, ['error' => 'relay must be fan or alarm']);
        }
        if (device_get()['mode'] !== 'manual') {
            reply(409, ['error' => 'Switch to Manual mode first.']);
        }
        device_set([$relay => ($_POST['on'] ?? '0') === '1' ? '1' : '0']);
    } else {
        reply(400, ['error' => 'Nothing to change.']);
    }
} elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    reply(405, ['error' => 'Use GET or POST.']);
}

reply(200, device_status());
