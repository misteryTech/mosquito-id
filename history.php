<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/partials/layout.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete'])) {
    delete_identification((int) $_POST['delete']);
    header('Location: history.php');
    exit;
}

$rows = recent_identifications(100);

page_header('History', 'history.php');
?>
<section class="hero">
    <h1>Identification history</h1>
    <p>The last <?= count($rows) ?> photos checked on this system.</p>
</section>

<?php if (!$rows): ?>
    <div class="card empty-state"><p>No identifications yet. <a href="index.php">Identify a mosquito</a>.</p></div>
<?php else: ?>
<div class="history">
    <?php foreach ($rows as $r):
        $res = json_decode($r['result_json'], true);
        $name = $res['scientific_name'] ?: ($res['genus'] ? $res['genus'] . ' sp.' : '');
        ?>
        <article class="card history-item">
            <img src="<?= e($r['image_path']) ?>" alt="" loading="lazy">
            <div class="body">
                <?php if ($r['is_mosquito']): ?>
                    <h3><em><?= e($name ?: 'Unidentified mosquito') ?></em></h3>
                    <p class="common"><?= e($res['common_name'] ?? '') ?></p>
                    <div class="chips">
                        <?= risk_badge($r['risk_level'] ?? $res['risk_level']) ?>
                        <span class="chip"><?= (int) $r['confidence'] ?>% confidence</span>
                    </div>
                <?php else: ?>
                    <h3>Not a mosquito</h3>
                    <p class="common"><?= e($res['detected_subject']) ?></p>
                <?php endif; ?>
                <p class="muted small">
                    <?= e(date('M j, Y g:i A', strtotime($r['created_at']))) ?> · <?= e($r['source']) ?>
                </p>
                <form method="post" onsubmit="return confirm('Delete this record?')">
                    <button class="btn small" name="delete" value="<?= (int) $r['id'] ?>">Delete</button>
                </form>
            </div>
        </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>
<?php page_footer();
