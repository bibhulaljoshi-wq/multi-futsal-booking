<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/upload.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

$fStmt = $pdo->prepare("
    SELECT f.id, f.name, fl.area, fl.city, fl.latitude, fl.longitude
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    WHERE f.owner_id = ?
    ORDER BY f.name ASC
");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

$courtTypes = ['5v5', '6v6', '7v7', 'Indoor', 'Outdoor'];
$surfaceOptions = ['Artificial Turf', 'Synthetic Grass', 'Hybrid Turf', 'Indoor Hardwood'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'delete') {
        $courtId = (int)($_POST['court_id'] ?? 0);
        $chk = $pdo->prepare("SELECT c.id FROM courts c JOIN futsals f ON f.id = c.futsal_id WHERE c.id = ? AND f.owner_id = ?");
        $chk->execute([$courtId, $ownerId]);
        if (!$chk->fetch()) {
            flash_set('error', 'Unauthorized court delete attempt.');
        } else {
            $pdo->prepare("DELETE FROM courts WHERE id = ?")->execute([$courtId]);
            flash_set('success', 'Court removed successfully.');
        }
        header('Location: manage_courts.php');
        exit();
    }

    $futsalId = (int)($_POST['futsal_id'] ?? 0);
    $futsal = require_futsal_ownership($pdo, $futsalId);
    $locStmt = $pdo->prepare("SELECT * FROM futsal_locations WHERE futsal_id = ?");
    $locStmt->execute([$futsalId]);
    $loc = $locStmt->fetch();

    $courtId = (int)($_POST['court_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $courtType = in_array($_POST['court_type'] ?? '', $courtTypes, true) ? $_POST['court_type'] : '5v5';
    $surface = in_array($_POST['surface_type'] ?? '', $surfaceOptions, true) ? $_POST['surface_type'] : 'Artificial Turf';
    $capacity = max(4, min(30, (int)($_POST['capacity'] ?? 10)));
    $baseRate = max(100, (float)($_POST['base_rate'] ?? 1200));
    $peakMult = max(1.0, min(3.0, (float)($_POST['peak_multiplier'] ?? 1.50)));
    $weekendMult = max(1.0, min(3.0, (float)($_POST['weekend_multiplier'] ?? 1.25)));
    $isIndoor = !empty($_POST['is_indoor']) ? 1 : 0;
    $status = in_array($_POST['status'] ?? '', ['active', 'maintenance', 'inactive'], true) ? $_POST['status'] : 'active';
    $description = trim((string)($_POST['description'] ?? ''));

    if ($name === '') {
        flash_set('error', 'Court name is required.');
        header('Location: manage_courts.php?futsal_id=' . $futsalId);
        exit();
    }

    $uploadRes = handle_image_uploads($_FILES['photos'] ?? [], 'uploads/courts');
    $uploadedPaths = $uploadRes['paths'];
    if (!empty($uploadRes['errors'])) {
        flash_set('error', implode(' ', $uploadRes['errors']));
    }

    $locationLabel = ($loc['area'] ?? '') . ', ' . ($loc['city'] ?? 'Kathmandu');
    $lat = $loc['latitude'] ?? 27.7172;
    $lng = $loc['longitude'] ?? 85.3240;

    if ($courtId > 0) {
        $chk = $pdo->prepare("SELECT c.* FROM courts c JOIN futsals f ON f.id = c.futsal_id WHERE c.id = ? AND f.owner_id = ?");
        $chk->execute([$courtId, $ownerId]);
        $existingCourt = $chk->fetch();
        if (!$existingCourt) {
            flash_set('error', 'Court not found or unauthorized.');
            header('Location: manage_courts.php');
            exit();
        }
        $oldImages = json_decode((string)($existingCourt['images'] ?? '[]'), true);
        if (!is_array($oldImages)) $oldImages = [];
        $finalImages = !empty($uploadedPaths) ? array_values(array_unique(array_merge($uploadedPaths, $oldImages))) : $oldImages;

        $pdo->prepare("
            UPDATE courts
            SET futsal_id = ?, name = ?, court_type = ?, surface_type = ?, capacity = ?,
                location = ?, latitude = ?, longitude = ?, images = ?,
                base_rate = ?, status = ?, is_indoor = ?, peak_multiplier = ?, weekend_multiplier = ?, description = ?
            WHERE id = ?
        ")->execute([
            $futsalId, $name, $courtType, $surface, $capacity,
            $locationLabel, $lat, $lng, json_encode($finalImages),
            $baseRate, $status, $isIndoor, $peakMult, $weekendMult, $description, $courtId
        ]);
        flash_set('success', 'Court updated successfully.');
    } else {
        $finalImages = !empty($uploadedPaths) ? $uploadedPaths : ['assets/images/futsals/arena-turf.jpg'];
        $pdo->beginTransaction();
        $pdo->prepare("
            INSERT INTO courts (futsal_id, name, court_type, surface_type, capacity, location, latitude, longitude, images, base_rate, status, is_indoor, peak_multiplier, weekend_multiplier, description)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $futsalId, $name, $courtType, $surface, $capacity,
            $locationLabel, $lat, $lng, json_encode($finalImages),
            $baseRate, $status, $isIndoor, $peakMult, $weekendMult, $description
        ]);
        $newCid = (int)$pdo->lastInsertId();

        // Seed 16 hourly slots (06:00-22:00) for new court
        $tsStmt = $pdo->prepare("INSERT IGNORE INTO time_slots (court_id, start_time, end_time, slot_label, is_peak, is_active) VALUES (?, ?, ?, ?, ?, 1)");
        for ($h = 6; $h < 22; $h++) {
            $st = sprintf('%02d:00:00', $h);
            $et = sprintf('%02d:00:00', $h + 1);
            $tsStmt->execute([$newCid, $st, $et, date('g A', strtotime($st)) . ' - ' . date('g A', strtotime($et)), ($h >= 17 && $h <= 21) ? 1 : 0]);
        }
        $pdo->commit();
        flash_set('success', 'New court added with default time slots!');
    }

    header('Location: manage_courts.php?futsal_id=' . $futsalId);
    exit();
}

$filterFutsalId = isset($_GET['futsal_id']) && is_numeric($_GET['futsal_id']) ? (int)$_GET['futsal_id'] : 0;

$cSql = "
    SELECT c.*, f.name AS futsal_name
    FROM courts c
    JOIN futsals f ON f.id = c.futsal_id
    WHERE f.owner_id = ?
";
$cParams = [$ownerId];
if ($filterFutsalId > 0) {
    $cSql .= " AND c.futsal_id = ?";
    $cParams[] = $filterFutsalId;
}
$cSql .= " ORDER BY f.name ASC, c.base_rate ASC";
$cStmt = $pdo->prepare($cSql);
$cStmt->execute($cParams);
$courts = $cStmt->fetchAll();

$editCourt = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    foreach ($courts as $ct) {
        if ((int)$ct['id'] === (int)$_GET['edit']) {
            $editCourt = $ct;
            break;
        }
    }
}

render_head('Manage Courts', '../');
render_navbar('owner_courts', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage Courts</h1>
            <p class="text-muted">Add and configure multiple courts per futsal with independent rates, surface types, and availability status.</p>
        </div>
        <a href="manage_schedules.php" class="btn btn-secondary btn-sm"><i class="fa-solid fa-clock"></i> Configure Slot Schedules</a>
    </div>

    <?php render_flash_messages(); ?>

    <?php if (empty($myFutsals)): ?>
        <div class="alert alert-warning">
            <i class="fa-solid fa-triangle-exclamation"></i>
            <span>Register a futsal business first before adding courts. <a href="manage_futsals.php">Register Futsal</a></span>
        </div>
    <?php else: ?>
    <div class="grid grid-3" style="align-items:start;">
        <!-- Form -->
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;"><?= $editCourt ? 'Edit Court: ' . e($editCourt['name']) : 'Add Court' ?></h3>
            <form method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="court_id" value="<?= (int)($editCourt['id'] ?? 0) ?>">

                <div class="form-group">
                    <label>Futsal Venue *</label>
                    <select name="futsal_id" class="form-control" required>
                        <?php foreach ($myFutsals as $f): ?>
                            <option value="<?= (int)$f['id'] ?>" <?= ((int)($editCourt['futsal_id'] ?? $filterFutsalId) === (int)$f['id']) ? 'selected' : '' ?>>
                                <?= e($f['name']) ?> (<?= e($f['area']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Court Name *</label>
                    <input type="text" name="name" class="form-control" required value="<?= e($editCourt['name'] ?? '') ?>" placeholder="e.g. Court A (5v5 Indoor)">
                </div>

                <div class="grid grid-2" style="gap:0.75rem;">
                    <div class="form-group">
                        <label>Court Type</label>
                        <select name="court_type" class="form-control">
                            <?php foreach ($courtTypes as $ct): ?>
                                <option value="<?= e($ct) ?>" <?= ($editCourt['court_type'] ?? '5v5') === $ct ? 'selected' : '' ?>><?= e($ct) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Surface</label>
                        <select name="surface_type" class="form-control">
                            <?php foreach ($surfaceOptions as $sf): ?>
                                <option value="<?= e($sf) ?>" <?= ($editCourt['surface_type'] ?? '') === $sf ? 'selected' : '' ?>><?= e($sf) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Base Hourly Rate (Rs.) *</label>
                        <input type="number" step="50" min="100" name="base_rate" class="form-control" required value="<?= e((string)($editCourt['base_rate'] ?? '1200')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Player Capacity</label>
                        <input type="number" min="4" max="30" name="capacity" class="form-control" value="<?= (int)($editCourt['capacity'] ?? 10) ?>">
                    </div>
                    <div class="form-group">
                        <label>Peak Multiplier</label>
                        <input type="number" step="0.05" min="1" max="3" name="peak_multiplier" class="form-control" value="<?= e((string)($editCourt['peak_multiplier'] ?? '1.50')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Weekend Multiplier</label>
                        <input type="number" step="0.05" min="1" max="3" name="weekend_multiplier" class="form-control" value="<?= e((string)($editCourt['weekend_multiplier'] ?? '1.25')) ?>">
                    </div>
                </div>

                <div class="grid grid-2" style="gap:0.75rem;">
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" class="form-control">
                            <?php foreach (['active' => 'Active', 'maintenance' => 'Maintenance', 'inactive' => 'Inactive'] as $k => $v): ?>
                                <option value="<?= $k ?>" <?= ($editCourt['status'] ?? 'active') === $k ? 'selected' : '' ?>><?= $v ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Environment</label>
                        <select name="is_indoor" class="form-control">
                            <option value="1" <?= ((int)($editCourt['is_indoor'] ?? 1) === 1) ? 'selected' : '' ?>>Indoor / Covered</option>
                            <option value="0" <?= (isset($editCourt['is_indoor']) && (int)$editCourt['is_indoor'] === 0) ? 'selected' : '' ?>>Outdoor / Open-Air</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" class="form-control" rows="2" placeholder="Dimensions, turf details..."><?= e($editCourt['description'] ?? '') ?></textarea>
                </div>

                <div class="form-group">
                    <label>Court Photos</label>
                    <input type="file" name="photos[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp">
                </div>

                <div style="display:flex; gap:0.5rem;">
                    <button type="submit" class="btn btn-primary" style="flex:1;"><?= $editCourt ? 'Update Court' : 'Add Court' ?></button>
                    <?php if ($editCourt): ?>
                        <a href="manage_courts.php" class="btn btn-outline">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Table -->
        <div class="surface-card" style="grid-column: span 2;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; flex-wrap:wrap; gap:0.5rem;">
                <h3>Your Courts (<?= count($courts) ?>)</h3>
                <form method="GET" style="display:flex; gap:0.4rem;">
                    <select name="futsal_id" class="form-control" onchange="this.form.submit()" style="width:auto;">
                        <option value="">All My Futsals</option>
                        <?php foreach ($myFutsals as $f): ?>
                            <option value="<?= (int)$f['id'] ?>" <?= $filterFutsalId === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Court &amp; Futsal</th>
                            <th>Specs</th>
                            <th>Base Rate</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courts as $c): ?>
                            <tr>
                                <td>
                                    <strong><?= e($c['name']) ?></strong><br>
                                    <small class="text-muted"><?= e($c['futsal_name']) ?></small>
                                </td>
                                <td>
                                    <span class="chip"><?= e($c['court_type']) ?></span>
                                    <span class="chip"><?= e($c['surface_type']) ?></span>
                                    <span class="chip"><?= (int)$c['is_indoor'] ? 'Indoor' : 'Outdoor' ?></span>
                                </td>
                                <td>
                                    <strong>Rs. <?= number_format((float)$c['base_rate'], 0) ?>/hr</strong><br>
                                    <small class="text-muted">Peak x<?= $c['peak_multiplier'] ?> &bull; Wknd x<?= $c['weekend_multiplier'] ?></small>
                                </td>
                                <td>
                                    <span class="badge <?= $c['status'] === 'active' ? 'badge-success' : ($c['status'] === 'maintenance' ? 'badge-warning' : 'badge-neutral') ?>">
                                        <?= ucfirst($c['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div style="display:flex; gap:0.35rem;">
                                        <a href="manage_courts.php?edit=<?= (int)$c['id'] ?>" class="btn btn-outline btn-sm">Edit</a>
                                        <a href="manage_schedules.php?futsal_id=<?= (int)$c['futsal_id'] ?>&court_id=<?= (int)$c['id'] ?>" class="btn btn-secondary btn-sm">Slots</a>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this court and its slot schedule?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="court_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($courts)): ?>
                            <tr><td colspan="5" style="text-align:center;" class="text-muted">No courts added yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</main>
<?php render_footer('../'); ?>
