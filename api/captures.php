<?php
// GET: every saved photo that was identified as a mosquito, newest first (for the gallery).

declare(strict_types=1);

require_once __DIR__ . '/../lib/device.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$rows = db()->query('SELECT i.id, i.created_at, i.image_path, i.source, i.scientific_name, i.confidence, i.result_json,
        s.common_name, s.diseases AS catalog_diseases
    FROM identifications i LEFT JOIN species s ON s.id = i.species_id
    WHERE i.is_mosquito = 1
    ORDER BY i.id DESC LIMIT 300')->fetchAll();

$items = array_map(function (array $r): array {
    $res  = json_decode((string) $r['result_json'], true) ?: [];
    $name = (string) ($r['scientific_name'] ?: ($res['scientific_name'] ?? ''));
    if ($name === '' && !empty($res['genus'])) {
        $name = $res['genus'] . ' sp.';
    }
    return [
        'id'          => (int) $r['id'],
        'image'       => $r['image_path'],
        'name'        => $name !== '' ? $name : 'Unidentified mosquito',
        'common_name' => (string) ($r['common_name'] ?: ($res['common_name'] ?? '')),
        'confidence'  => (int) $r['confidence'],
        'dengue'      => is_dengue_vector(true, $res, $name, (string) $r['catalog_diseases']),
        'source'      => $r['source'],
        'created_at'  => $r['created_at'],
    ];
}, $rows);

echo json_encode(['count' => count($items), 'items' => $items], JSON_UNESCAPED_UNICODE);
