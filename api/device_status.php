<?php
// Polled by the ESP32 every second. Returns what the relays should be right now
// and records that the device is online.
// Example: {"fan":true,"alarm":false,"mode":"auto"}

declare(strict_types=1);

require_once __DIR__ . '/../lib/device.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

device_set(['last_seen' => time(), 'device_ip' => $_SERVER['REMOTE_ADDR'] ?? '']);

$s = device_status();
echo json_encode(['fan' => $s['fan'], 'alarm' => $s['alarm'], 'mode' => $s['mode'], 'reason' => $s['reason']]);
