<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/partials/layout.php';

$q = trim($_GET['q'] ?? '');
$species = all_species($q);

page_header('Species Guide', 'species.php');
?>
<section class="hero">
    <h1>Species guide</h1>
    <p><?= count($species) ?> mosquito species of medical importance. Search by name, genus or disease.</p>
    <form class="search" method="get">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="e.g. dengue, Anopheles, tiger">
        <button class="btn primary">Search</button>
    </form>
</section>

<div class="species-grid">
    <?php foreach ($species as $s): ?>
        <article class="card species">
            <header>
                <h3><em><?= e($s['scientific_name']) ?></em></h3>
                <?= risk_badge($s['risk_level']) ?>
            </header>
            <p class="common"><?= e($s['common_name']) ?> · <?= e($s['genus']) ?> · <?= e($s['subfamily']) ?></p>
            <div class="field danger"><h4>Diseases</h4><p><?= e($s['diseases']) ?></p></div>
            <details>
                <summary>More information</summary>
                <div class="field"><h4>Identifying features</h4><p><?= e($s['identifying_features']) ?></p></div>
                <div class="field"><h4>Habitat</h4><p><?= e($s['habitat']) ?></p></div>
                <div class="field"><h4>Biting behavior</h4><p><?= e($s['biting_behavior']) ?></p></div>
                <div class="field"><h4>Distribution</h4><p><?= e($s['distribution']) ?></p></div>
                <div class="field"><h4>Prevention</h4><p><?= e($s['prevention']) ?></p></div>
            </details>
        </article>
    <?php endforeach; ?>
    <?php if (!$species): ?>
        <p class="muted">No species match “<?= e($q) ?>”.</p>
    <?php endif; ?>
</div>
<?php page_footer();
