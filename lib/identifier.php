<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/db.php';

use Anthropic\Client;

/**
 * Normalize any uploaded image (JPEG/PNG/WebP/GIF) into a downscaled JPEG.
 * Re-encoding with GD also strips EXIF/GPS metadata and anything that is not real pixel data.
 */
function normalize_image(string $bytes, int $maxSide): string
{
    $img = @imagecreatefromstring($bytes);
    if ($img === false) {
        throw new InvalidArgumentException('The file is not a valid image.');
    }

    $w = imagesx($img);
    $h = imagesy($img);
    $scale = min(1.0, $maxSide / max($w, $h));
    if ($scale < 1.0) {
        $nw = (int) round($w * $scale);
        $nh = (int) round($h * $scale);
        $resized = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        $img = $resized;
    }

    ob_start();
    imagejpeg($img, null, 90);
    imagedestroy($img);
    return (string) ob_get_clean();
}

function identification_schema(): array
{
    return [
        'type' => 'object',
        'properties' => [
            'is_mosquito' => ['type' => 'boolean', 'description' => 'True only if the image clearly shows a mosquito (Culicidae) at any life stage.'],
            'detected_subject' => ['type' => 'string', 'description' => 'What the image actually shows, e.g. "adult female mosquito", "crane fly", "mosquito larvae", "no insect".'],
            'life_stage' => ['type' => 'string', 'enum' => ['adult', 'larva', 'pupa', 'egg', 'unknown', 'not_applicable']],
            'sex' => ['type' => 'string', 'enum' => ['female', 'male', 'unknown', 'not_applicable']],
            'subfamily' => ['type' => 'string', 'description' => 'Anophelinae, Culicinae, Toxorhynchitinae, or empty string.'],
            'genus' => ['type' => 'string', 'description' => 'Genus name or empty string if undeterminable.'],
            'scientific_name' => ['type' => 'string', 'description' => 'Binomial name of the most likely species, or empty string if only genus-level identification is possible.'],
            'common_name' => ['type' => 'string'],
            'confidence' => ['type' => 'integer', 'description' => 'Confidence 0-100 in the species-level (or genus-level if no species) identification.'],
            'identification_level' => ['type' => 'string', 'enum' => ['species', 'species_group', 'genus', 'family', 'none']],
            'observed_features' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Diagnostic features actually visible in this image.'],
            'alternatives' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'scientific_name' => ['type' => 'string'],
                        'confidence' => ['type' => 'integer'],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['scientific_name', 'confidence', 'reason'],
                    'additionalProperties' => false,
                ],
            ],
            'diseases' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Diseases this species/genus is known to transmit.'],
            'risk_level' => ['type' => 'string', 'enum' => ['High', 'Moderate', 'Low', 'None', 'Unknown']],
            'habitat' => ['type' => 'string'],
            'biting_behavior' => ['type' => 'string'],
            'prevention' => ['type' => 'string'],
            'image_quality' => ['type' => 'string', 'enum' => ['good', 'fair', 'poor']],
            'photo_tips' => ['type' => 'string', 'description' => 'How to take a better photo for a more certain ID, or empty string.'],
            'notes' => ['type' => 'string', 'description' => 'Caveats, e.g. look-alike species that need microscopy or molecular confirmation.'],
        ],
        'required' => [
            'is_mosquito', 'detected_subject', 'life_stage', 'sex', 'subfamily', 'genus', 'scientific_name',
            'common_name', 'confidence', 'identification_level', 'observed_features', 'alternatives', 'diseases',
            'risk_level', 'habitat', 'biting_behavior', 'prevention', 'image_quality', 'photo_tips', 'notes',
        ],
        'additionalProperties' => false,
    ];
}

function system_prompt(): string
{
    $catalog = implode("\n", array_map(
        fn ($s) => "- {$s['scientific_name']} ({$s['common_name']}): {$s['identifying_features']}",
        all_species()
    ));

    return <<<PROMPT
You are an expert medical entomologist who identifies mosquitoes (family Culicidae) from photographs.

First decide whether the image shows a mosquito at all. Common look-alikes include crane flies,
midges, gnats, drain flies, and mayflies; if the subject is one of these or not an insect, set
is_mosquito to false and explain what it is in detected_subject.

If it is a mosquito, identify it as precisely as the visible evidence allows. Base the identification on
features you can actually see (resting posture, palp length, scutum pattern, leg and abdominal banding,
wing scale spotting, proboscis shape, larval siphon, and so on) and list them in observed_features.
Many species can't be told apart from a photo (for example members of the Anopheles gambiae complex,
or Culex pipiens versus Culex quinquefasciatus). In those cases, report the species group or genus level,
lower the confidence, and name the look-alikes in alternatives and notes. Never invent features
that aren't visible. Phone photos of a squashed or blurry specimen usually only support a genus-level ID.

Prefer the reference catalog's exact scientific names when one of these species matches, but identify any
mosquito species worldwide, including ones not in this list:
{$catalog}

Fill the diseases, risk_level, habitat, biting_behavior and prevention fields with accurate public-health
information for the identified species (or genus if species is uncertain). Use empty strings and empty arrays
for fields that don't apply.
PROMPT;
}

/**
 * Send the image to Claude and return the parsed identification array.
 */
function identify_mosquito(string $jpegBytes): array
{
    $config = require __DIR__ . '/../config.php';
    if ($config['anthropic_api_key'] === '') {
        throw new RuntimeException('Anthropic API key is not configured. Copy config.local.example.php to config.local.php and set your key.');
    }

    $client = new Client(apiKey: $config['anthropic_api_key']);

    $message = $client->beta->messages->create(
        model: $config['model'],
        maxTokens: 16000,
        system: system_prompt(),
        messages: [[
            'role' => 'user',
            'content' => [
                [
                    'type' => 'image',
                    'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpegBytes)],
                ],
                ['type' => 'text', 'text' => 'Validate and identify the mosquito in this photo.'],
            ],
        ]],
        outputConfig: [
            'effort' => $config['effort'],
            'format' => ['type' => 'json_schema', 'schema' => identification_schema()],
        ],
        // If a safety classifier declines, the server retries on a suitable fallback model.
        fallbacks: 'default',
        betas: ['server-side-fallback-2026-07-01'],
    );

    if ($message->stopReason === 'refusal') {
        throw new RuntimeException('The image could not be analyzed. Please try a different photo.');
    }
    if ($message->stopReason === 'max_tokens') {
        throw new RuntimeException('The analysis was cut off. Please try again.');
    }

    foreach ($message->content as $block) {
        if ($block->type === 'text') {
            $data = json_decode($block->text, true);
            if (is_array($data)) {
                return $data;
            }
        }
    }

    throw new RuntimeException('Unexpected response from the identification service.');
}
