<?php
declare(strict_types=1);

/**
 * Kindwise insect.id integration (https://insect.kindwise.com).
 * Returns the same array shape as identify_mosquito() so the rest of the app works unchanged.
 */
function identify_with_kindwise(string $jpegBytes, array $config): array
{
    $apiKey = $config['kindwise_api_key'];
    if ($apiKey === '') {
        throw new RuntimeException('Kindwise insect.id API key is not configured. Set kindwise_api_key in config.local.php.');
    }

    $url = 'https://insect.kindwise.com/api/v1/identification?' . http_build_query([
        'details'  => 'common_names,url,description,taxonomy,rank',
        'language' => 'en',
    ]);
    $payload = json_encode([
        'images' => ['data:image/jpeg;base64,' . base64_encode($jpegBytes)],
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Api-Key: ' . $apiKey, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('Could not reach insect.id: ' . $curlError);
    }
    if ($status === 401) {
        throw new RuntimeException('Invalid Kindwise insect.id API key. Check config.local.php.');
    }
    if ($status === 429) {
        throw new RuntimeException('insect.id credits or rate limit exhausted. Please try again later.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("insect.id error (HTTP $status): " . substr((string) $body, 0, 300));
    }

    $data = json_decode((string) $body, true);
    if (!is_array($data) || !isset($data['result'])) {
        throw new RuntimeException('Unexpected response from insect.id.');
    }

    return map_kindwise_result($data['result']);
}

function map_kindwise_result(array $r): array
{
    $isInsect     = (bool) ($r['is_insect']['binary'] ?? false);
    $suggestions  = $r['classification']['suggestions'] ?? [];
    $top          = $suggestions[0] ?? null;

    $base = [
        'is_mosquito' => false, 'detected_subject' => 'no insect', 'life_stage' => 'unknown',
        'sex' => 'unknown', 'subfamily' => '', 'genus' => '', 'scientific_name' => '', 'common_name' => '',
        'confidence' => 0, 'identification_level' => 'none', 'observed_features' => [], 'alternatives' => [],
        'diseases' => [], 'risk_level' => 'Unknown', 'habitat' => '', 'biting_behavior' => '', 'prevention' => '',
        'image_quality' => 'fair', 'photo_tips' => '', 'notes' => 'Identified by Kindwise insect.id.',
    ];

    if (!$isInsect || $top === null) {
        $base['photo_tips'] = 'Take a sharp close-up of the insect in good light, filling most of the frame.';
        return $base;
    }

    $details = $top['details'] ?? [];
    $family  = $details['taxonomy']['family'] ?? '';
    $genus   = $details['taxonomy']['genus'] ?? explode(' ', (string) $top['name'])[0];
    $commonName = $details['common_names'][0] ?? '';

    if (strcasecmp($family, 'Culicidae') !== 0) {
        $base['detected_subject'] = trim($commonName !== '' ? "$commonName ({$top['name']})" : $top['name'])
            . ($family !== '' ? " — family $family" : '');
        $base['notes'] = 'insect.id says this is not a mosquito (Culicidae).';
        return $base;
    }

    $rank  = strtolower($details['rank'] ?? (str_contains($top['name'], ' ') ? 'species' : 'genus'));
    $level = in_array($rank, ['species', 'genus', 'family'], true) ? $rank : 'species';

    $alternatives = [];
    foreach (array_slice($suggestions, 1, 4) as $s) {
        $alternatives[] = [
            'scientific_name' => $s['name'],
            'confidence'      => (int) round(($s['probability'] ?? 0) * 100),
            'reason'          => 'insect.id alternative suggestion',
        ];
    }

    $description = $details['description']['value'] ?? '';
    $confidence  = (int) round(($top['probability'] ?? 0) * 100);

    return array_merge($base, [
        'is_mosquito'          => true,
        'detected_subject'     => 'mosquito',
        'genus'                => $genus,
        'scientific_name'      => $level === 'species' ? $top['name'] : '',
        'common_name'          => $commonName,
        'confidence'           => $confidence,
        'identification_level' => $level,
        'alternatives'         => $alternatives,
        'image_quality'        => $confidence >= 60 ? 'good' : 'fair',
        'photo_tips'           => $confidence < 50 ? 'Low confidence. Try a sharper close-up showing the legs, back and wings.' : '',
        'notes'                => trim($description . ' (Identified by Kindwise insect.id.)'),
    ]);
}
