<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/upload.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

$futsals = $pdo->query("
    SELECT f.id, f.name, fl.area, fl.city, fl.latitude, fl.longitude
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    ORDER BY f.name ASC
")->fetchAll();

$courtTypes = ['5v5', '6v6', '7v7', 'Indoor', 'Outdoor'];
$surfaceOptions = ['Artificial Turf', 'Synthetic Grass', 'Hybrid Turf', 'Indoor Hardwood'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'add');

    if ($action === 'delete') {
        $id = (int)($_POST['court_id'] ?? 0);
        $pdo->prepare("DELETE FROM courts WHERE id = ?")->execute([$id]);
        flash_set('success', 'Court deleted successfully.');
        header('Location: manage_courts.php');
        exit();
    }

    $courtId = (int)($_POST['court_id'] ?? 0);
    $futsalId = (int)($_POST['futsal_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $location = trim((string)($_POST['location'] ?? ''));
    $lat = is_numeric($_POST['latitude'] ?? '') ? (float)$_POST['latitude'] : 27.7172;
    $lng = is_numeric($_POST['longitude'] ?? '') ? (float)$_POST['longitude'] : 85.3240;
    $courtType = in_array($_POST['court_type'] ?? '', $courtTypes, true) ? $_POST['court_type'] : '5v5';
    $surface = in_array($_POST['surface_type'] ?? '', $surfaceOptions, true) ? $_POST['surface_type'] : 'Artificial Turf';
    $capacity = max(4, min(30, (int)($_POST['capacity'] ?? 10)));
    $baseRate = max(100, (float)($_POST['base_rate'] ?? 1200));
    $status = in_array($_POST['status'] ?? '', ['active', 'maintenance', 'inactive'], true) ? $_POST['status'] : 'active';
    $isIndoor = !empty($_POST['is_indoor']) ? 1 : 0;
    $desc = trim((string)($_POST['description'] ?? ''));

    $uploadRes = handle_image_uploads($_FILES['images'] ?? [], 'uploads/courts');
    $uploaded = $uploadRes['paths'];
    if (!empty($uploadRes['errors'])) {
        flash_set('error', implode(' ', $uploadRes['errors']));
    }

    if ($action === 'edit' && $courtId > 0) {
        if (!empty($uploaded)) {
            $pdo->prepare("
                UPDATE courts
                SET futsal_id=?, name=?, court_type=?, surface_type=?, capacity=?, location=?, latitude=?, longitude=?, images=?, base_rate=?, status=?, is_indoor=?, description=?
                WHERE id=?
            ")->execute([$futsalId, $name, $courtType, $surface, $capacity, $location, $lat, $lng, json_encode($uploaded), $baseRate, $status, $isIndoor, $desc, $courtId]);
        } else {
            $pdo->prepare("
                UPDATE courts
                SET futsal_id=?, name=?, court_type=?, surface_type=?, capacity=?, location=?, latitude=?, longitude=?, base_rate=?, status=?, is_indoor=?, description=?
                WHERE id=?
            ")->execute([$futsalId, $name, $courtType, $surface, $capacity, $location, $lat, $lng, $baseRate, $status, $isIndoor, $desc, $courtId]);
        }
        flash_set('success', 'Court updated successfully.');
    } else {
        $imgsJson = json_encode(!empty($uploaded) ? $uploaded : ['assets/images/futsals/arena-turf.jpg']);
        $pdo->beginTransaction();
        $pdo->prepare("
            INSERT INTO courts (futsal_id, name, court_type, surface_type, capacity, location, latitude, longitude, images, base_rate, status, is_indoor, description, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$futsalId, $name, $courtType, $surface, $capacity, $location, $lat, $lng, $imgsJson, $baseRate, $status, $isIndoor, $desc, $_SESSION['legacy_admin_id'] ?: null]);
        $newCid = (int)$pdo->lastInsertId();

        $tsStmt = $pdo->prepare("INSERT IGNORE INTO time_slots (court_id, start_time, end_time, slot_label, is_peak, is_active) VALUES (?, ?, ?, ?, ?, 1)");
        for ($h = 6; $h < 22; $h++) {
            $st = sprintf('%02d:00:00', $h);
            $et = sprintf('%02d:00:00', $h + 1);
            $tsStmt->execute([$newCid, $st, $et, date('g A', strtotime($st)) . ' - ' . date('g A', strtotime($et)), ($h >= 17 && $h <= 21) ? 1 : 0]);
        }
        $pdo->commit();
        flash_set('success', 'Court added with hourly slots.');
    }

    header('Location: manage_courts.php');
    exit();
}

$courts = $pdo->query("
    SELECT c.*, f.name AS futsal_name
    FROM courts c
    LEFT JOIN futsals f ON f.id = c.futsal_id
    ORDER BY f.name ASC, c.created_at DESC
")->fetchAll();

render_head('Manage All Courts', '../', true, false);
render_navbar('admin_courts', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage All Courts</h1>
            <p class="text-muted">Inspect and administer courts across all registered futsal businesses.</p>
        </div>
        <a href="manage_futsals.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-futbol"></i> View Parent Futsals</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card">
            <h3 id="form_title" style="margin-bottom:1rem;">Add New Court</h3>
            <form method="POST" enctype="multipart/form-data" id="courtForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" id="form_action" value="add">
                <input type="hidden" name="court_id" id="form_court_id" value="">

                <div class="form-group">
                    <label>Parent Futsal Business *</label>
                    <select name="futsal_id" id="form_futsal_id" class="form-control" required onchange="syncParentCoords()">
                        <?php foreach ($futsals as $f): ?>
                            <option value="<?= (int)$f['id'] ?>" data-lat="<?= $f['latitude'] ?>" data-lng="<?= $f['longitude'] ?>" data-loc="<?= e($f['area'] . ', ' . $f['city']) ?>">
                                <?= e($f['name']) ?> (<?= e($f['area']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Court Name *</label>
                    <input type="text" name="name" id="form_name" class="form-control" required placeholder="e.g. VIP Indoor Pitch">
                </div>

                <div class="grid grid-2" style="gap:0.65rem;">
                    <div class="form-group">
                        <label>Type</label>
                        <select name="court_type" id="form_court_type" class="form-control">
                            <?php foreach ($courtTypes as $ct): ?><option value="<?= e($ct) ?>"><?= e($ct) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Surface</label>
                        <select name="surface_type" id="form_surface_type" class="form-control">
                            <?php foreach ($surfaceOptions as $sf): ?><option value="<?= e($sf) ?>"><?= e($sf) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Base Rate (Rs.)</label>
                        <input type="number" step="50" name="base_rate" id="form_base_rate" class="form-control" required value="1200">
                    </div>
                    <div class="form-group">
                        <label>Capacity</label>
                        <input type="number" name="capacity" id="form_capacity" class="form-control" value="10">
                    </div>
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" id="form_status" class="form-control">
                            <option value="active">Active</option>
                            <option value="maintenance">Maintenance</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Indoor</label>
                        <select name="is_indoor" id="form_is_indoor" class="form-control">
                            <option value="1">Yes</option>
                            <option value="0">No</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Location Label *</label>
                    <input type="text" name="location" id="form_location" class="form-control" required>
                </div>

                <div class="form-group">
                    <label>Map Pin</label>
                    <div id="courtMap" style="height:210px; border-radius:8px; border:1px solid var(--border);"></div>
                    <input type="hidden" name="latitude" id="lat" value="27.7172">
                    <input type="hidden" name="longitude" id="lng" value="85.3240">
                </div>

                <div class="form-group">
                    <label>Description</label>
                    <textarea name="description" id="form_description" class="form-control" rows="2"></textarea>
                </div>
                <div class="form-group">
                    <label>Photos</label>
                    <input type="file" name="images[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp">
                </div>

                <div style="display:flex; gap:0.5rem;">
                    <button type="submit" id="form_submit_btn" class="btn btn-primary" style="flex:1;">Add Court</button>
                    <button type="button" id="form_cancel_btn" class="btn btn-outline" style="display:none;" onclick="resetCourtForm()">Cancel</button>
                </div>
            </form>
        </div>

        <div class="surface-card" style="grid-column: span 2;">
            <h3 style="margin-bottom:1rem;">All Platform Courts (<?= count($courts) ?>)</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr><th>Court &amp; Futsal</th><th>Specs</th><th>Rate/Hr</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courts as $c): ?>
                            <tr>
                                <td><strong><?= e($c['name']) ?></strong><br><small class="text-muted"><?= e($c['futsal_name'] ?? '-') ?> &bull; <?= e($c['location'] ?? '') ?></small></td>
                                <td><span class="chip"><?= e($c['court_type'] ?? '5v5') ?></span> <span class="chip"><?= e($c['surface_type'] ?? 'Turf') ?></span></td>
                                <td><strong>Rs. <?= number_format((float)$c['base_rate'], 0) ?></strong></td>
                                <td><span class="badge <?= ($c['status'] ?? 'active') === 'active' ? 'badge-success' : 'badge-warning' ?>"><?= ucfirst($c['status'] ?? 'active') ?></span></td>
                                <td>
                                    <div style="display:flex; gap:0.35rem;">
                                        <button type="button" class="btn btn-outline btn-sm" onclick='editCourt(<?= json_encode($c) ?>)'>Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Permanently delete this court?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="court_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<script>
const map = L.map('courtMap').setView([27.7172, 85.3240], 13);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
const marker = L.marker([27.7172, 85.3240], { draggable: true }).addTo(map);
map.on('click', e => { marker.setLatLng(e.latlng); document.getElementById('lat').value = e.latlng.lat; document.getElementById('lng').value = e.latlng.lng; });
marker.on('dragend', () => { const p = marker.getLatLng(); document.getElementById('lat').value = p.lat; document.getElementById('lng').value = p.lng; });

function syncParentCoords() {
    const opt = document.getElementById('form_futsal_id').selectedOptions[0];
    if (!opt) return;
    const lat = parseFloat(opt.dataset.lat) || 27.7172;
    const lng = parseFloat(opt.dataset.lng) || 85.3240;
    document.getElementById('lat').value = lat;
    document.getElementById('lng').value = lng;
    if (!document.getElementById('form_location').value) {
        document.getElementById('form_location').value = opt.dataset.loc || '';
    }
    marker.setLatLng([lat, lng]);
    map.setView([lat, lng], 13);
}
function editCourt(c) {
    document.getElementById('form_title').innerText = 'Edit Court';
    document.getElementById('form_action').value = 'edit';
    document.getElementById('form_court_id').value = c.id;
    document.getElementById('form_futsal_id').value = c.futsal_id;
    document.getElementById('form_name').value = c.name;
    document.getElementById('form_court_type').value = c.court_type || '5v5';
    document.getElementById('form_surface_type').value = c.surface_type || 'Artificial Turf';
    document.getElementById('form_base_rate').value = c.base_rate;
    document.getElementById('form_capacity').value = c.capacity || 10;
    document.getElementById('form_status').value = c.status || 'active';
    document.getElementById('form_is_indoor').value = c.is_indoor ?? 1;
    document.getElementById('form_location').value = c.location || '';
    document.getElementById('form_description').value = c.description || '';
    const lat = parseFloat(c.latitude) || 27.7172;
    const lng = parseFloat(c.longitude) || 85.3240;
    document.getElementById('lat').value = lat;
    document.getElementById('lng').value = lng;
    marker.setLatLng([lat, lng]);
    map.setView([lat, lng], 13);
    document.getElementById('form_submit_btn').innerText = 'Update Court';
    document.getElementById('form_cancel_btn').style.display = 'inline-block';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
function resetCourtForm() {
    document.getElementById('form_title').innerText = 'Add New Court';
    document.getElementById('form_action').value = 'add';
    document.getElementById('form_court_id').value = '';
    document.getElementById('courtForm').reset();
    document.getElementById('form_submit_btn').innerText = 'Add Court';
    document.getElementById('form_cancel_btn').style.display = 'none';
    syncParentCoords();
}
document.addEventListener('DOMContentLoaded', () => syncParentCoords());
</script>
<?php render_footer('../'); ?>
