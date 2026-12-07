<?php
declare(strict_types=1);

function e(?string $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function page_header(string $title, string $active): void
{
    $nav = ['index.php' => 'Identify', 'species.php' => 'Species Guide', 'history.php' => 'History', 'controls.php' => 'Controls'];
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> · MosquitoID</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="topbar">
    <a class="brand" href="index.php"><span class="logo">🦟</span> MosquitoID</a>
    <nav>
        <?php foreach ($nav as $href => $label): ?>
            <a href="<?= $href ?>" class="<?= $active === $href ? 'active' : '' ?>"><?= $label ?></a>
        <?php endforeach; ?>
    </nav>
</header>
<main class="container">
    <?php
}

function page_footer(): void
{
    ?>
</main>
<footer class="footer">
    For suspected disease cases, contact your local health office.
    <br><a href="docs/MosquitoID_System_Documentation.docx" download>Download system documentation (Word)</a>
</footer>
<script src="assets/alert.js"></script>
</body>
</html>
    <?php
}

function risk_badge(?string $risk): string
{
    $risk = $risk ?: 'Unknown';
    return '<span class="badge risk-' . strtolower(e($risk)) . '">' . e($risk) . ' risk</span>';
}
