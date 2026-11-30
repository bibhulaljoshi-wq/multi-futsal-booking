<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

$fStmt = $pdo->prepare("SELECT id, name FROM futsals WHERE owner_id = ? ORDER BY name ASC");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

$selectedFutsalId = isset($_REQUEST['futsal_id']) && is_numeric($_REQUEST['futsal_id'])
    ? (int)$_REQUEST['futsal_id']
    : (!empty($myFutsals) ? (int)$myFutsals[0]['id'] : 0);

if ($selectedFutsalId > 0) {
    require_futsal_ownership($pdo, $selectedFutsalId);
}

$courts = [];
if ($selectedFutsalId > 0) {
    $cStmt = $pdo->prepare("SELECT id, name, base_rate FROM courts WHERE futsal_id = ? ORDER BY name ASC");
    $cStmt->execute([$selectedFutsalId]);
    $courts = $cStmt->fetchAll();
}
$selectedCourtId = isset($_REQUEST['court_id']) && is_numeric($_REQUEST['court_id'])
    ? (int)$_REQUEST['court_id']
    : (!empty($courts) ? (int)$courts[0]['id'] : 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $selectedFutsalId > 0) {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_hours') {
        $updOh = $pdo->prepare("
            INSERT INTO operating_hours (futsal_id, day_of_week, open_time, close_time, is_closed)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE open_time = VALUES(open_time), close_time = VALUES(close_time), is_closed = VALUES(is_closed)
        ");
        for ($d = 1; $d <= 7; $d++) {
            $open = $_POST['open_time'][$d] ?? '06:00';
            $close = $_POST['close_time'][$d] ?? '22:00';
            if (strlen($open) === 5) $open .= ':00';
            if (strlen($close) === 5) $close .= ':00';
            $closed = !empty($_POST['is_closed'][$d]) ? 1 : 0;
            $updOh->execute([$selectedFutsalId, $d, $open, $close, $closed]);
        }
        flash_set('success', 'Weekly operating hours updated.');
        header('Location: manage_schedules.php?futsal_id=' . $selectedFutsalId . '&court_id=' . $selectedCourtId);
        exit();
    }

    if ($action === 'save_slots' && $selectedCourtId > 0) {
        $chkC = $pdo->prepare("SELECT id FROM courts WHERE id = ? AND futsal_id = ?");
        $chkC->execute([$selectedCourtId, $selectedFutsalId]);
        if ($chkC->fetch()) {
            $slotIds = (array)($_POST['slot_ids'] ?? []);
            $updSlot = $pdo->prepare("UPDATE time_slots SET is_active = ?, is_peak = ?, custom_rate = ? WHERE id = ? AND court_id = ?");
            foreach ($slotIds as $sid) {
                $sid = (int)$sid;
                $isActive = !empty($_POST['active'][$sid]) ? 1 : 0;
                $isPeak = !empty($_POST['peak'][$sid]) ? 1 : 0;
                $rawRate = trim((string)($_POST['custom_rate'][$sid] ?? ''));
                $customRate = ($rawRate !== '' && is_numeric($rawRate) && (float)$rawRate > 0) ? (float)$rawRate : null;
                $updSlot->execute([$isActive, $isPeak, $customRate, $sid, $selectedCourtId]);
            }
            flash_set('success', 'Court slot availability and custom rates updated.');
        }
        header('Location: manage_schedules.php?futsal_id=' . $selectedFutsalId . '&court_id=' . $selectedCourtId);
        exit();
    }
}

$dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$ohRows = [];
if ($selectedFutsalId > 0) {
    $ohStmt = $pdo->prepare("SELECT * FROM operating_hours WHERE futsal_id = ? ORDER BY day_of_week ASC");
    $ohStmt->execute([$selectedFutsalId]);
    foreach ($ohStmt->fetchAll() as $r) {
        $ohRows[(int)$r['day_of_week']] = $r;
    }
}

$slotRows = [];
if ($selectedCourtId > 0) {
    $sStmt = $pdo->prepare("SELECT * FROM time_slots WHERE court_id = ? ORDER BY start_time ASC");
    $sStmt->execute([$selectedCourtId]);
    $slotRows = $sStmt->fetchAll();
}

render_head('Schedules & Time Slots', '../');
render_navbar('owner_schedules', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Schedules &amp; Slot Rates</h1>
            <p class="text-muted">Control daily operating hours for each futsal and customize or block hourly court time slots.</p>
        </div>
        <form method="GET" style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <select name="futsal_id" class="form-control" style="width:auto;" onchange="this.form.submit()">
                <?php foreach ($myFutsals as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= $selectedFutsalId === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!empty($courts)): ?>
                <select name="court_id" class="form-control" style="width:auto;" onchange="this.form.submit()">
                    <?php foreach ($courts as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $selectedCourtId === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
        </form>
    </div>

    <?php render_flash_messages(); ?>

    <?php if ($selectedFutsalId === 0): ?>
        <div class="alert alert-warning"><span>Please register a futsal venue first. <a href="manage_futsals.php">Register Futsal</a></span></div>
    <?php else: ?>
    <div class="grid grid-2" style="align-items:start;">
        <!-- Operating Hours -->
        <div class="surface-card">
            <h3 style="margin-bottom:0.85rem;">Weekly Operating Hours</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_hours">
                <input type="hidden" name="futsal_id" value="<?= $selectedFutsalId ?>">
                <input type="hidden" name="court_id" value="<?= $selectedCourtId ?>">
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr><th>Day</th><th>Open</th><th>Close</th><th>Closed</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dayNames as $dNum => $dName):
                                $row = $ohRows[$dNum] ?? ['open_time' => '06:00:00', 'close_time' => '22:00:00', 'is_closed' => 0];
                            ?>
                                <tr>
                                    <td><strong><?= $dName ?></strong></td>
                                    <td><input type="time" name="open_time[<?= $dNum ?>]" class="form-control" value="<?= e(substr($row['open_time'], 0, 5)) ?>"></td>
                                    <td><input type="time" name="close_time[<?= $dNum ?>]" class="form-control" value="<?= e(substr($row['close_time'], 0, 5)) ?>"></td>
                                    <td><input type="checkbox" name="is_closed[<?= $dNum ?>]" value="1" <?= (int)$row['is_closed'] === 1 ? 'checked' : '' ?>></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button type="submit" class="btn btn-primary" style="margin-top:1rem;">Save Operating Hours</button>
            </form>
        </div>

        <!-- Hourly Court Slots -->
        <div class="surface-card">
            <h3 style="margin-bottom:0.85rem;">Court Time Slots &amp; Peak Overrides</h3>
            <?php if (empty($slotRows)): ?>
                <p class="text-muted">No courts found for this futsal. <a href="manage_courts.php?futsal_id=<?= $selectedFutsalId ?>">Add a court</a> to configure time slots.</p>
            <?php else: ?>
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save_slots">
                    <input type="hidden" name="futsal_id" value="<?= $selectedFutsalId ?>">
                    <input type="hidden" name="court_id" value="<?= $selectedCourtId ?>">
                    <div class="table-responsive" style="max-height:520px; overflow-y:auto;">
                        <table class="data-table">
                            <thead>
                                <tr><th>Slot Window</th><th>Open</th><th>Peak</th><th>Custom Base (Rs.)</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($slotRows as $sl): ?>
                                    <tr>
                                        <td>
                                            <input type="hidden" name="slot_ids[]" value="<?= (int)$sl['id'] ?>">
                                            <strong><?= e($sl['slot_label'] ?: (substr($sl['start_time'], 0, 5) . ' - ' . substr($sl['end_time'], 0, 5))) ?></strong>
                                        </td>
                                        <td><input type="checkbox" name="active[<?= (int)$sl['id'] ?>]" value="1" <?= (int)$sl['is_active'] === 1 ? 'checked' : '' ?>></td>
                                        <td><input type="checkbox" name="peak[<?= (int)$sl['id'] ?>]" value="1" <?= (int)$sl['is_peak'] === 1 ? 'checked' : '' ?>></td>
                                        <td><input type="number" step="50" min="0" name="custom_rate[<?= (int)$sl['id'] ?>]" class="form-control" placeholder="Default" value="<?= $sl['custom_rate'] !== null ? e((string)$sl['custom_rate']) : '' ?>"></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <button type="submit" class="btn btn-primary" style="margin-top:1rem;">Save Slot Configuration</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</main>
<?php render_footer('../'); ?>
