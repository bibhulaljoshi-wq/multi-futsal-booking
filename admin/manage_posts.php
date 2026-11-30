<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $title = trim((string)($_POST['title'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        // posts.admin_id references legacy admins(id)
        $legacyAdminId = !empty($_SESSION['legacy_admin_id'])
            ? (int)$_SESSION['legacy_admin_id']
            : (int)($pdo->query("SELECT id FROM admins ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);

        if ($title === '' || $content === '') {
            flash_set('error', 'Title and content are required.');
        } else {
            $pdo->prepare("INSERT INTO posts (title, content, admin_id) VALUES (?, ?, ?)")
                ->execute([$title, $content, $legacyAdminId]);
            flash_set('success', 'News announcement published.');
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['post_id'] ?? 0);
        $pdo->prepare("DELETE FROM posts WHERE id = ?")->execute([$id]);
        flash_set('success', 'Post deleted.');
    }

    header('Location: manage_posts.php');
    exit();
}

$posts = $pdo->query("SELECT * FROM posts ORDER BY created_at DESC")->fetchAll();

render_head('Manage News & Posts', '../');
render_navbar('admin_posts', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage News &amp; Announcements</h1>
            <p class="text-muted">Publish tournaments, promotional offers, and platform updates shown on the public News page.</p>
        </div>
        <a href="../news.php" class="btn btn-outline btn-sm" target="_blank"><i class="fa-solid fa-up-right-from-square"></i> Preview Public News</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Publish New Post</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <div class="form-group">
                    <label>Post Title *</label>
                    <input type="text" name="title" class="form-control" required placeholder="e.g. Weekend Cup Registration Open!">
                </div>
                <div class="form-group">
                    <label>Content *</label>
                    <textarea name="content" class="form-control" rows="6" required placeholder="Write announcement details..."></textarea>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Publish Post</button>
            </form>
        </div>

        <div class="surface-card" style="grid-column: span 2;">
            <h3 style="margin-bottom:1rem;">Published Announcements (<?= count($posts) ?>)</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr><th>Date</th><th>Title &amp; Excerpt</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($posts as $p): ?>
                            <tr>
                                <td style="white-space:nowrap;"><?= date('M j, Y', strtotime($p['created_at'])) ?></td>
                                <td>
                                    <strong><?= e($p['title']) ?></strong><br>
                                    <small class="text-muted"><?= e(mb_strimwidth($p['content'], 0, 120, '...')) ?></small>
                                </td>
                                <td>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this news post permanently?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($posts)): ?>
                            <tr><td colspan="3" style="text-align:center;" class="text-muted">No posts published yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
