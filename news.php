<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$posts = $pdo->query("
    SELECT posts.*, admins.username AS author_name
    FROM posts
    JOIN admins ON posts.admin_id = admins.id
    ORDER BY posts.created_at DESC
")->fetchAll();

render_head('News & Announcements');
render_navbar('news');
?>
<main class="container" style="max-width:900px; padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>Latest News, Tournaments &amp; Offers</h1>
            <p class="text-muted">Platform announcements, seasonal discounts, and community updates.</p>
        </div>
    </div>

    <?php if (empty($posts)): ?>
        <div class="surface-card" style="text-align:center; padding:3rem;">
            <h3>No announcements right now</h3>
            <p class="text-muted">Check back soon for new futsal leagues and promos.</p>
        </div>
    <?php else: ?>
        <div style="display:flex; flex-direction:column; gap:1.25rem;">
            <?php foreach ($posts as $p): ?>
                <article class="surface-card">
                    <span class="badge badge-success" style="margin-bottom:0.5rem;"><?= date('M j, Y', strtotime($p['created_at'])) ?> &bull; <?= e($p['author_name']) ?></span>
                    <h2 style="font-size:1.35rem; margin-bottom:0.5rem;"><?= e($p['title']) ?></h2>
                    <p class="text-muted" style="white-space:pre-line;"><?= e($p['content']) ?></p>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php render_footer(); ?>
