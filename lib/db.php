<?php
declare(strict_types=1);

require_once __DIR__ . '/species_seed.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $config = require __DIR__ . '/../config.php';
    $dir = dirname($config['db_path']);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $config['db_path']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $pdo->exec('CREATE TABLE IF NOT EXISTS species (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        scientific_name TEXT NOT NULL UNIQUE,
        common_name TEXT NOT NULL,
        genus TEXT NOT NULL,
        subfamily TEXT NOT NULL,
        risk_level TEXT NOT NULL,
        diseases TEXT NOT NULL,
        identifying_features TEXT NOT NULL,
        habitat TEXT NOT NULL,
        biting_behavior TEXT NOT NULL,
        distribution TEXT NOT NULL,
        prevention TEXT NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS identifications (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        created_at TEXT NOT NULL,
        image_path TEXT NOT NULL,
        source TEXT NOT NULL,
        is_mosquito INTEGER NOT NULL,
        scientific_name TEXT,
        species_id INTEGER,
        confidence INTEGER NOT NULL,
        result_json TEXT NOT NULL
    )');

    if ((int) $pdo->query('SELECT COUNT(*) FROM species')->fetchColumn() === 0) {
        seed_species($pdo);
    }

    return $pdo;
}

function seed_species(PDO $pdo): void
{
    $stmt = $pdo->prepare('INSERT INTO species
        (scientific_name, common_name, genus, subfamily, risk_level, diseases, identifying_features,
         habitat, biting_behavior, distribution, prevention)
        VALUES (:scientific_name, :common_name, :genus, :subfamily, :risk_level, :diseases,
         :identifying_features, :habitat, :biting_behavior, :distribution, :prevention)');

    $pdo->beginTransaction();
    foreach (species_seed() as $row) {
        $stmt->execute($row);
    }
    $pdo->commit();
}

function all_species(?string $search = null): array
{
    if ($search === null || $search === '') {
        return db()->query('SELECT * FROM species ORDER BY genus, scientific_name')->fetchAll();
    }
    $stmt = db()->prepare('SELECT * FROM species
        WHERE scientific_name LIKE :q OR common_name LIKE :q OR genus LIKE :q OR diseases LIKE :q
        ORDER BY genus, scientific_name');
    $stmt->execute([':q' => '%' . $search . '%']);
    return $stmt->fetchAll();
}

function find_species_by_name(string $scientificName): ?array
{
    $stmt = db()->prepare('SELECT * FROM species WHERE LOWER(scientific_name) = LOWER(:n)');
    $stmt->execute([':n' => trim($scientificName)]);
    return $stmt->fetch() ?: null;
}

function find_species_by_genus(string $genus): ?array
{
    // Genus-level fallback: return the first catalog entry of that genus for general info.
    $stmt = db()->prepare('SELECT * FROM species WHERE LOWER(genus) = LOWER(:g) ORDER BY id LIMIT 1');
    $stmt->execute([':g' => trim($genus)]);
    return $stmt->fetch() ?: null;
}

function save_identification(string $imagePath, string $source, array $result, ?int $speciesId): int
{
    $stmt = db()->prepare('INSERT INTO identifications
        (created_at, image_path, source, is_mosquito, scientific_name, species_id, confidence, result_json)
        VALUES (:created_at, :image_path, :source, :is_mosquito, :scientific_name, :species_id, :confidence, :result_json)');
    $stmt->execute([
        ':created_at'      => date('c'),
        ':image_path'      => $imagePath,
        ':source'          => $source,
        ':is_mosquito'     => $result['is_mosquito'] ? 1 : 0,
        ':scientific_name' => $result['scientific_name'] ?: null,
        ':species_id'      => $speciesId,
        ':confidence'      => (int) $result['confidence'],
        ':result_json'     => json_encode($result, JSON_UNESCAPED_UNICODE),
    ]);
    return (int) db()->lastInsertId();
}

function recent_identifications(int $limit = 50): array
{
    $stmt = db()->prepare('SELECT i.*, s.common_name, s.risk_level
        FROM identifications i LEFT JOIN species s ON s.id = i.species_id
        ORDER BY i.id DESC LIMIT :l');
    $stmt->bindValue(':l', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function delete_identification(int $id): void
{
    $stmt = db()->prepare('SELECT image_path FROM identifications WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $path = $stmt->fetchColumn();
    if ($path) {
        $file = __DIR__ . '/../' . $path;
        if (is_file($file)) {
            unlink($file);
        }
    }
    db()->prepare('DELETE FROM identifications WHERE id = :id')->execute([':id' => $id]);
}
