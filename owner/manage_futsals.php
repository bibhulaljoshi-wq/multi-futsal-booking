<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/upload.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

$availableFacilities = [
    'Parking', 'Floodlights', 'Changing Rooms', 'Showers',
    'Drinking Water', 'First Aid', 'Cafeteria', 'WiFi',
    'Spectator Stand', 'Bibs & Ball Rental'
];
$surfaceOptions = ['Artificial Turf', 'Synthetic Grass', 'Hybrid Turf', 'Indoor Hardwood'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'toggle_active') {
        $fid = (int)($_POST['futsal_id'] ?? 0);
        $owned = require_futsal_ownership($pdo, $fid);
        $newState = ((int)$owned['is_active'] === 1) ? 0 : 1;
        $pdo->prepare("UPDATE futsals SET is_active = ? WHERE id = ?")->execute([$newState, $fid]);
        flash_set('success', $newState ? 'Futsal visibility enabled.' : 'Futsal paused from public listings.');
        header('Location: manage_futsals.php');
        exit();
    }

    $futsalId = (int)($_POST['futsal_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));
    $phone = trim((string)($_POST['contact_phone'] ?? ''));
    $email = trim((string)($_POST['contact_email'] ?? ''));
    $website = trim((string)($_POST['website_or_social'] ?? ''));
    $surface = in_array($_POST['surface_type'] ?? '', $surfaceOptions, true) ? $_POST['surface_type'] : 'Artificial Turf';
    $facilities = array_values(array_intersect($availableFacilities, (array)($_POST['facilities'] ?? [])));
    $cancelHrs = max(1, min(72, (int)($_POST['cancellation_policy_hours'] ?? 6)));
    $refundPct = max(0, min(100, (float)($_POST['refund_percentage'] ?? 80)));

    $addressLine = trim((string)($_POST['address_line'] ?? ''));
    $area = trim((string)($_POST['area'] ?? ''));
    $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
    $district = trim((string)($_POST['district'] ?? $city));
    $landmark = trim((string)($_POST['landmark'] ?? ''));
    $lat = is_numeric($_POST['latitude'] ?? '') ? (float)$_POST['latitude'] : 27.7172;
    $lng = is_numeric($_POST['longitude'] ?? '') ? (float)$_POST['longitude'] : 85.3240;

    if ($name === '' || $addressLine === '' || $area === '' || $city === '') {
        flash_set('error', 'Futsal name, address, area, and city are required.');
        header('Location: manage_futsals.php');
        exit();
    }

    $uploadRes = handle_image_uploads($_FILES['photos'] ?? [], 'uploads/futsals');
    if (!empty($uploadRes['errors'])) {
        flash_set('error', implode(' ', $uploadRes['errors']));
    }
    $uploadedPaths = $uploadRes['paths'];

    if ($futsalId > 0) {
        $existing = require_futsal_ownership($pdo, $futsalId);
        $oldImages = json_decode((string)($existing['images'] ?? '[]'), true);
        if (!is_array($oldImages)) {
            $oldImages = [];
        }
        $mergedImages = !empty($uploadedPaths) ? array_values(array_unique(array_merge($uploadedPaths, $oldImages))) : $oldImages;
        $cover = !empty($uploadedPaths) ? $uploadedPaths[0] : ($existing['cover_image'] ?: ($mergedImages[0] ?? 'assets/images/fallback-futsal.jpg'));

        // Re-submit for review if previously rejected
        $newStatus = $existing['verification_status'] === 'rejected' ? 'pending' : $existing['verification_status'];

        $pdo->beginTransaction();
        $pdo->prepare("
            UPDATE futsals
            SET name = ?, description = ?, contact_phone = ?, contact_email = ?, website_or_social = ?,
                cover_image = ?, images = ?, facilities = ?, surface_type = ?,
                cancellation_policy_hours = ?, refund_percentage = ?, verification_status = ?,
                rejection_reason = CASE WHEN ? = 'pending' THEN NULL ELSE rejection_reason END
            WHERE id = ? AND owner_id = ?
        ")->execute([
            $name, $description, $phone, $email, $website,
            $cover, json_encode($mergedImages), json_encode($facilities), $surface,
            $cancelHrs, $refundPct, $newStatus, $newStatus,
            $futsalId, $ownerId
        ]);

        $pdo->prepare("
            UPDATE futsal_locations
            SET address_line = ?, area = ?, city = ?, district = ?, latitude = ?, longitude = ?, landmark = ?
            WHERE futsal_id = ?
        ")->execute([$addressLine, $area, $city, $district, $lat, $lng, $landmark, $futsalId]);

        $pdo->prepare("UPDATE courts SET location = ?, latitude = ?, longitude = ? WHERE futsal_id = ?")
            ->execute([$area . ', ' . $city, $lat, $lng, $futsalId]);

        $pdo->commit();
        flash_set('success', 'Futsal venue updated successfully.');
    } else {
        $slugBase = slugify($name);
        $slug = $slugBase;
        $chkSlug = $pdo->prepare("SELECT COUNT(*) FROM futsals WHERE slug = ?");
        $chkSlug->execute([$slug]);
        if ((int)$chkSlug->fetchColumn() > 0) {
            $slug = $slugBase . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        }

        $cover = !empty($uploadedPaths) ? $uploadedPaths[0] : 'assets/images/fallback-futsal.jpg';
        $gallery = !empty($uploadedPaths) ? $uploadedPaths : ['assets/images/fallback-futsal.jpg'];

        $pdo->beginTransaction();
        $pdo->prepare("
            INSERT INTO futsals (owner_id, name, slug, description, contact_phone, contact_email, website_or_social, cover_image, images, facilities, surface_type, cancellation_policy_hours, refund_percentage, verification_status, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 1)
        ")->execute([
            $ownerId, $name, $slug, $description, $phone, $email, $website,
            $cover, json_encode($gallery), json_encode($facilities), $surface,
            $cancelHrs, $refundPct
        ]);
        $newFid = (int)$pdo->lastInsertId();

        $pdo->prepare("
            INSERT INTO futsal_locations (futsal_id, address_line, area, city, district, latitude, longitude, landmark)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$newFid, $addressLine, $area, $city, $district, $lat, $lng, $landmark]);

        $ohStmt = $pdo->prepare("INSERT INTO operating_hours (futsal_id, day_of_week, open_time, close_time, is_closed) VALUES (?, ?, '06:00:00', '22:00:00', 0)");
        for ($d = 1; $d <= 7; $d++) {
            $ohStmt->execute([$newFid, $d]);
        }

        $pdo->commit();
        flash_set('success', 'Futsal registered! Submitted for Super Admin verification — you can already add courts and schedules.');
    }

    header('Location: manage_futsals.php');
    exit();
}

$fStmt = $pdo->prepare("
    SELECT f.*, fl.address_line, fl.area, fl.city, fl.district, fl.latitude, fl.longitude, fl.landmark,
           COUNT(c.id) AS court_count
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    LEFT JOIN courts c ON c.futsal_id = f.id
    WHERE f.owner_id = ?
    GROUP BY f.id
    ORDER BY f.created_at DESC
");
$fStmt->execute([$ownerId]);
$futsals = $fStmt->fetchAll();

$editFutsal = null;
if (isset($_GET['edit']) && is_numeric($_GET['edit'])) {
    foreach ($futsals as $f) {
        if ((int)$f['id'] === (int)$_GET['edit']) {
            $editFutsal = $f;
            break;
        }
    }
}
$selectedFacs = $editFutsal ? parse_facilities($editFutsal['facilities'] ?? '') : ['Parking', 'Floodlights', 'Changing Rooms', 'Drinking Water'];

render_head('Manage My Futsals', '../', true, false);
render_navbar('owner_futsals', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage My Futsals</h1>
            <p class="text-muted">Register new futsal locations, update facilities, upload venue photos, and pin exact map coordinates.</p>
        </div>
        <a href="index.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Owner Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <!-- Form Column -->
        <div class="surface-card" style="grid-column: span 2;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3><?= $editFutsal ? 'Edit Futsal: ' . e($editFutsal['name']) : 'Register New Futsal Business' ?></h3>
                <?php if ($editFutsal): ?>
                    <a href="manage_futsals.php" class="btn btn-outline btn-sm">Cancel Edit</a>
                <?php endif; ?>
            </div>

            <form method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="futsal_id" value="<?= (int)($editFutsal['id'] ?? 0) ?>">

                <div class="grid grid-2" style="gap:0.85rem;">
                    <div class="form-group">
                        <label>Futsal Name *</label>
                        <input type="text" name="name" class="form-control" required value="<?= e($editFutsal['name'] ?? '') ?>" placeholder="e.g. Lalitpur Turf Arena">
                    </div>
                    <div class="form-group">
                        <label>Primary Surface Type *</label>
                        <select name="surface_type" class="form-control">
                            <?php foreach ($surfaceOptions as $sf): ?>
                                <option value="<?= e($sf) ?>" <?= ($editFutsal['surface_type'] ?? '') === $sf ? 'selected' : '' ?>><?= e($sf) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Contact Phone *</label>
                        <input type="tel" name="contact_phone" class="form-control" required value="<?= e($editFutsal['contact_phone'] ?? '') ?>" placeholder="98XXXXXXXX">
                    </div>
                    <div class="form-group">
                        <label>Contact Email *</label>
                        <input type="email" name="contact_email" class="form-control" required value="<?= e($editFutsal['contact_email'] ?? ($_SESSION['email'] ?? '')) ?>" placeholder="arena@example.com">
                    </div>
                </div>

                <div class="form-group">
                    <label>Futsal Description</label>
                    <textarea name="description" class="form-control" rows="3" placeholder="Highlight your courts, turf quality, floodlights, and parking..."><?= e($editFutsal['description'] ?? '') ?></textarea>
                </div>

                <div class="grid grid-2" style="gap:0.85rem;">
                    <div class="form-group">
                        <label>Street Address *</label>
                        <input type="text" name="address_line" class="form-control" required value="<?= e($editFutsal['address_line'] ?? '') ?>" placeholder="Street / Ward No.">
                    </div>
                    <div class="form-group">
                        <label>Area / Locality *</label>
                        <input type="text" name="area" class="form-control" required value="<?= e($editFutsal['area'] ?? '') ?>" placeholder="e.g. Jhamsikhel, Baneshwor">
                    </div>
                    <div class="form-group">
                        <label>City *</label>
                        <input type="text" name="city" class="form-control" required value="<?= e($editFutsal['city'] ?? 'Kathmandu') ?>" placeholder="Kathmandu">
                    </div>
                    <div class="form-group">
                        <label>District &amp; Landmark</label>
                        <input type="text" name="landmark" class="form-control" value="<?= e($editFutsal['landmark'] ?? '') ?>" placeholder="Near XYZ Chowk">
                        <input type="hidden" name="district" value="<?= e($editFutsal['district'] ?? 'Kathmandu') ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label>Pin Geographical Coordinates (Used by Haversine Nearest-Futsal Search)</label>
                    <p class="text-muted" style="font-size:0.82rem; margin-bottom:0.4rem;">Click anywhere on the map or drag the green marker.</p>
                    <div id="ownerFutsalMap" style="height:260px; border-radius:var(--radius-sm); border:1px solid var(--border); margin-bottom:0.65rem;"></div>
                    <div class="grid grid-2" style="gap:0.75rem;">
                        <div><small class="text-muted">Latitude</small><input type="number" step="0.000001" name="latitude" id="futsalLat" class="form-control" required value="<?= e((string)($editFutsal['latitude'] ?? '27.717200')) ?>"></div>
                        <div><small class="text-muted">Longitude</small><input type="number" step="0.000001" name="longitude" id="futsalLng" class="form-control" required value="<?= e((string)($editFutsal['longitude'] ?? '85.324000')) ?>"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Available Facilities</label>
                    <div style="display:flex; flex-wrap:wrap; gap:0.5rem;">
                        <?php foreach ($availableFacilities as $fac): ?>
                            <label class="chip" style="cursor:pointer;">
                                <input type="checkbox" name="facilities[]" value="<?= e($fac) ?>" <?= in_array($fac, $selectedFacs, true) ? 'checked' : '' ?>> <?= e($fac) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="grid grid-3" style="gap:0.75rem;">
                    <div class="form-group">
                        <label>Cancellation Notice (Hours)</label>
                        <input type="number" min="1" max="72" name="cancellation_policy_hours" class="form-control" value="<?= (int)($editFutsal['cancellation_policy_hours'] ?? 6) ?>">
                    </div>
                    <div class="form-group">
                        <label>Policy Refund (%)</label>
                        <input type="number" min="0" max="100" step="5" name="refund_percentage" class="form-control" value="<?= (float)($editFutsal['refund_percentage'] ?? 80) ?>">
                    </div>
                    <div class="form-group">
                        <label>Website / Social Link</label>
                        <input type="text" name="website_or_social" class="form-control" value="<?= e($editFutsal['website_or_social'] ?? '') ?>" placeholder="https://...">
                    </div>
                </div>

                <div class="form-group">
                    <label>Upload Venue Photos (JPG / PNG / WebP, max 5MB each)</label>
                    <input type="file" name="photos[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp">
                </div>

                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-save"></i> <?= $editFutsal ? 'Save Futsal Changes' : 'Register Futsal Venue' ?>
                </button>
            </form>
        </div>

        <!-- Existing Futsals List Column -->
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Your Registered Futsals (<?= count($futsals) ?>)</h3>
            <?php if (empty($futsals)): ?>
                <p class="text-muted">No futsal venues registered yet.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:1rem;">
                    <?php foreach ($futsals as $f): ?>
                        <div style="border:1px solid var(--border); border-radius:var(--radius-sm); overflow:hidden; background:var(--background);">
                            <img src="<?= e(get_futsal_cover($f, '../')) ?>" alt="<?= e($f['name']) ?>" style="width:100%; height:130px; object-fit:cover;" onerror="this.src='../assets/images/fallback-futsal.jpg'">
                            <div style="padding:0.85rem;">
                                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:0.5rem;">
                                    <strong><?= e($f['name']) ?></strong>
                                    <?php if ($f['verification_status'] === 'approved'): ?>
                                        <span class="badge badge-success">Approved</span>
                                    <?php elseif ($f['verification_status'] === 'pending'): ?>
                                        <span class="badge badge-warning">Pending</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Rejected</span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-muted" style="font-size:0.82rem; margin:0.35rem 0;">
                                    <?= e($f['area']) ?>, <?= e($f['city']) ?> &bull; <?= (int)$f['court_count'] ?> court(s)
                                </div>
                                <?php if ($f['verification_status'] === 'rejected' && !empty($f['rejection_reason'])): ?>
                                    <div class="text-danger" style="font-size:0.8rem; margin-bottom:0.4rem;">Reason: <?= e($f['rejection_reason']) ?></div>
                                <?php endif; ?>
                                <div style="display:flex; flex-wrap:wrap; gap:0.4rem; margin-top:0.5rem;">
                                    <a href="manage_futsals.php?edit=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Edit</a>
                                    <a href="manage_courts.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-secondary btn-sm">Courts</a>
                                    <a href="manage_schedules.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Hours</a>
                                    <form method="POST" style="display:inline;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="futsal_id" value="<?= (int)$f['id'] ?>">
                                        <button type="submit" class="btn <?= (int)$f['is_active'] === 1 ? 'btn-danger' : 'btn-primary' ?> btn-sm">
                                            <?= (int)$f['is_active'] === 1 ? 'Pause' : 'Activate' ?>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<script>
const initLat = parseFloat(document.getElementById('futsalLat').value) || 27.7172;
const initLng = parseFloat(document.getElementById('futsalLng').value) || 85.3240;
const fMap = L.map('ownerFutsalMap').setView([initLat, initLng], 13);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(fMap);
const fMarker = L.marker([initLat, initLng], { draggable: true }).addTo(fMap);

function syncInputs(ll) {
    document.getElementById('futsalLat').value = ll.lat.toFixed(6);
    document.getElementById('futsalLng').value = ll.lng.toFixed(6);
}
fMap.on('click', e => { fMarker.setLatLng(e.latlng); syncInputs(e.latlng); });
fMarker.on('dragend', () => syncInputs(fMarker.getLatLng()));
</script>
<?php render_footer('../'); ?>
