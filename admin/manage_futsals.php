<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);
$adminId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $futsalId = (int)($_POST['futsal_id'] ?? 0);

    if ($futsalId > 0) {
        if ($action === 'approve') {
            $pdo->prepare("
                UPDATE futsals
                SET verification_status = 'approved', verified_by = ?, verified_at = NOW(), rejection_reason = NULL, is_active = 1
                WHERE id = ?
            ")->execute([$adminId, $futsalId]);
            flash_set('success', 'Futsal venue approved and published to customers.');
        } elseif ($action === 'reject') {
            $reason = trim((string)($_POST['rejection_reason'] ?? 'Incomplete documentation or location coordinates.'));
            $pdo->prepare("
                UPDATE futsals
                SET verification_status = 'rejected', verified_by = ?, verified_at = NOW(), rejection_reason = ?
                WHERE id = ?
            ")->execute([$adminId, $reason, $futsalId]);
            flash_set('success', 'Futsal application marked as rejected.');
        } elseif ($action === 'toggle_featured') {
            $pdo->prepare("UPDATE futsals SET is_featured = 1 - is_featured WHERE id = ?")->execute([$futsalId]);
            flash_set('success', 'Featured badge updated.');
        } elseif ($action === 'toggle_active') {
            $pdo->prepare("UPDATE futsals SET is_active = 1 - is_active WHERE id = ?")->execute([$futsalId]);
            flash_set('success', 'Active visibility updated.');
        }
    }
    header('Location: manage_futsals.php' . (!empty($_GET['status']) ? '?status=' . urlencode($_GET['status']) : ''));
    exit();
}

$filterStatus = trim((string)($_GET['status'] ?? 'all'));
$sql = "
    SELECT f.*, fl.address_line, fl.area, fl.city, fl.latitude, fl.longitude,
           u.name AS owner_name, u.email AS owner_email, u.phone_number AS owner_phone,
           COUNT(DISTINCT c.id) AS court_count
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    JOIN users u ON u.id = f.owner_id
    LEFT JOIN courts c ON c.futsal_id = f.id
";
$params = [];
if (in_array($filterStatus, ['pending', 'approved', 'rejected'], true)) {
    $sql .= " WHERE f.verification_status = ?";
    $params[] = $filterStatus;
}
$sql .= " GROUP BY f.id ORDER BY FIELD(f.verification_status, 'pending', 'approved', 'rejected'), f.created_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$futsals = $stmt->fetchAll();

render_head('Manage & Approve Futsals', '../');
render_navbar('admin_futsals', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage Futsal Businesses</h1>
            <p class="text-muted">Verify owner futsal registrations, approve or reject venues, and manage featured listings.</p>
        </div>
        <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
            <?php foreach (['all' => 'All', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $stKey => $stLbl): ?>
                <a href="manage_futsals.php?status=<?= $stKey ?>" class="btn <?= $filterStatus === $stKey ? 'btn-primary' : 'btn-outline' ?> btn-sm"><?= $stLbl ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php render_flash_messages(); ?>

    <div class="surface-card">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Futsal &amp; Location</th>
                        <th>Owner</th>
                        <th>Courts &amp; Rating</th>
                        <th>Status</th>
                        <th>Visibility</th>
                        <th>Verification Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($futsals as $f): ?>
                        <tr>
                            <td>
                                <div style="display:flex; gap:0.75rem; align-items:center;">
                                    <img src="<?= e(get_futsal_cover($f, '../')) ?>" alt="" style="width:68px; height:48px; object-fit:cover; border-radius:6px; border:1px solid var(--border);" onerror="this.src='../assets/images/fallback-futsal.jpg'">
                                    <div>
                                        <strong><?= e($f['name']) ?></strong><br>
                                        <small class="text-muted"><?= e($f['area']) ?>, <?= e($f['city']) ?> (<?= round((float)$f['latitude'], 4) ?>, <?= round((float)$f['longitude'], 4) ?>)</small>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <strong><?= e($f['owner_name']) ?></strong><br>
                                <small class="text-muted"><?= e($f['owner_email']) ?><br><?= e($f['owner_phone']) ?></small>
                            </td>
                            <td>
                                <strong><?= (int)$f['court_count'] ?></strong> court(s)<br>
                                <small class="text-muted"><i class="fa-solid fa-star" style="color:var(--accent);"></i> <?= number_format((float)$f['avg_rating'], 1) ?> (<?= (int)$f['review_count'] ?>) &bull; <?= e($f['surface_type']) ?></small>
                            </td>
                            <td>
                                <?php if ($f['verification_status'] === 'approved'): ?>
                                    <span class="badge badge-success">Approved</span>
                                <?php elseif ($f['verification_status'] === 'pending'): ?>
                                    <span class="badge badge-warning">Pending</span>
                                <?php else: ?>
                                    <span class="badge badge-danger">Rejected</span>
                                    <?php if (!empty($f['rejection_reason'])): ?>
                                        <br><small class="text-muted"><?= e($f['rejection_reason']) ?></small>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display:flex; flex-direction:column; gap:0.3rem;">
                                    <form method="POST">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="futsal_id" value="<?= (int)$f['id'] ?>">
                                        <button type="submit" class="btn <?= (int)$f['is_active'] ? 'btn-secondary' : 'btn-outline' ?> btn-sm">
                                            <?= (int)$f['is_active'] ? 'Active' : 'Hidden' ?>
                                        </button>
                                    </form>
                                    <form method="POST">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_featured">
                                        <input type="hidden" name="futsal_id" value="<?= (int)$f['id'] ?>">
                                        <button type="submit" class="btn <?= (int)$f['is_featured'] ? 'btn-accent' : 'btn-outline' ?> btn-sm">
                                            <?= (int)$f['is_featured'] ? 'Featured' : 'Standard' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                            <td>
                                <div style="display:flex; flex-direction:column; gap:0.4rem;">
                                    <?php if ($f['verification_status'] !== 'approved'): ?>
                                        <form method="POST">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="approve">
                                            <input type="hidden" name="futsal_id" value="<?= (int)$f['id'] ?>">
                                            <button type="submit" class="btn btn-primary btn-sm" style="width:100%;">
                                                <i class="fa-solid fa-check"></i> Approve Futsal
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($f['verification_status'] !== 'rejected'): ?>
                                        <form method="POST" style="display:flex; gap:0.25rem;" onsubmit="return confirm('Reject this futsal verification?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="reject">
                                            <input type="hidden" name="futsal_id" value="<?= (int)$f['id'] ?>">
                                            <input type="text" name="rejection_reason" class="form-control" style="padding:0.28rem 0.45rem; font-size:0.78rem; min-width:120px;" placeholder="Reason...">
                                            <button type="submit" class="btn btn-danger btn-sm">Reject</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($futsals)): ?>
                        <tr><td colspan="6" style="text-align:center;" class="text-muted">No futsal venues found for this filter.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
