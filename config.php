<?php
// Central configuration. Put your API key in config.local.php (see config.local.example.php)
// or set the ANTHROPIC_API_KEY environment variable.

declare(strict_types=1);

$local = __DIR__ . '/config.local.php';
$localConfig = is_file($local) ? (require $local) : [];

return array_merge([
    'provider'          => 'kindwise',        // kindwise (insect.id) | claude
    'kindwise_api_key'  => getenv('KINDWISE_API_KEY') ?: '',
    'anthropic_api_key' => getenv('ANTHROPIC_API_KEY') ?: '',
    'model'             => 'claude-opus-5-5',
    'effort'            => 'high',            // low | medium | high | xhigh | max
    'db_path'           => __DIR__ . '/data/mosquito.sqlite',
    'upload_dir'        => __DIR__ . '/uploads',
    'max_upload_bytes'  => 8 * 1024 * 1024,   // 8 MB
    'max_image_side'    => 1568,              // images are downscaled to this before analysis
    'fan_off_seconds'   => 30,                // Auto mode: fan stays OFF this long after a mosquito is detected
    'alarm_seconds'     => 10,                // Auto mode: diffuser (relay 1) stays ON this long after a dengue mosquito
], $localConfig);
