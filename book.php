<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/futsal_repository.php';
require_once __DIR__ . '/includes/booking_service.php';
require_once __DIR__ . '/includes/layout.php';

require_role(['customer']);

$futsals = fetch_approved_futsals($pdo, ['sort' => 'featured']);
$courts = $pdo->query("
    SELECT c.*, f.name AS futsal_name
    FROM courts c
    JOIN futsals f ON f.id = c.futsal_id
    WHERE c.status = 'active' AND f.verification_status = 'approved' AND f.is_active = 1
    ORDER BY f.name ASC, c.base_rate ASC
")->fetchAll();

// Support ?futsal_id=X, ?court_id=Y, or legacy ?id=Y
$preCourtId = (int)($_GET['court_id'] ?? $_GET['id'] ?? 0);
$preFutsalId = (int)($_GET['futsal_id'] ?? 0);
$preDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date'] ?? '')) ? $_GET['date'] : date('Y-m-d');
$preTime = trim((string)($_GET['time'] ?? ''));

if ($preCourtId > 0 && $preFutsalId === 0) {
    foreach ($courts as $ct) {
        if ((int)$ct['id'] === $preCourtId) {
            $preFutsalId = (int)$ct['futsal_id'];
            break;
        }
    }
}
if ($preFutsalId === 0 && !empty($futsals)) {
    $preFutsalId = (int)$futsals[0]['id'];
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $courtId = (int)($_POST['court_id'] ?? 0);
    $date = trim((string)($_POST['booking_date'] ?? ''));
    $startTime = trim((string)($_POST['start_time'] ?? ''));
    $hours = max(1, min(4, (int)($_POST['hours'] ?? 1)));
    $couponCode = trim((string)($_POST['coupon_code'] ?? ''));
    $actionType = (string)($_POST['action_type'] ?? 'pay_now');

    if ($startTime === '') {
        $error = 'Please select an available time slot from the grid.';
    } else {
        $res = create_fcfs_booking($pdo, current_user_id(), $courtId, $date, $startTime, $hours, $couponCode);
        if (!$res['ok']) {
            $error = $res['error'];
        } else {
            if ($actionType === 'pay_now') {
                header('Location: pay.php?ids=' . $res['booking_id']);
                exit();
            }
            flash_set('success', "Slot {$res['booking_code']} held for {$res['hold_minutes']} minutes under FCFS! Complete payment before the timer expires.");
            header('Location: dashboard.php');
            exit();
        }
    }
}

$holdMinutes = (int)get_setting($pdo, 'pending_hold_minutes', env('PENDING_BOOKING_TTL_MINUTES', '10'));

render_head('Book a Futsal Court');
render_navbar('book');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>Book a Futsal Court</h1>
            <p class="text-muted">First-Come-First-Served (FCFS) concurrency protection locks your selected slot for <?= $holdMinutes ?> minutes during checkout.</p>
        </div>
        <a href="explore.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-compass"></i> Browse Futsals</a>
    </div>

    <?php render_flash_messages(); ?>
    <?php if ($error): ?>
        <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div>
    <?php endif; ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card" style="grid-column: span 2;">
            <form method="POST" id="bookingForm">
                <?= csrf_field() ?>
                <div class="grid grid-2" style="gap:1rem;">
                    <div class="form-group">
                        <label for="futsal_id">1. Select Futsal Venue</label>
                        <select id="futsal_id" class="form-control" onchange="filterCourtsByFutsal()">
                            <?php foreach ($futsals as $f): ?>
                                <option value="<?= (int)$f['id'] ?>" <?= (int)$f['id'] === $preFutsalId ? 'selected' : '' ?>>
                                    <?= e($f['name']) ?> (<?= e($f['area']) ?>, <?= e($f['city']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="court_id">2. Select Specific Court</label>
                        <select name="court_id" id="court_id" class="form-control" required onchange="loadCourtSlots()"></select>
                    </div>
                </div>

                <div class="grid grid-2" style="gap:1rem;">
                    <div class="form-group">
                        <label for="booking_date">3. Match Date</label>
                        <input type="date" name="booking_date" id="booking_date" class="form-control" value="<?= e($preDate) ?>" min="<?= date('Y-m-d') ?>" required onchange="loadCourtSlots()">
                    </div>
                    <div class="form-group">
                        <label for="hours">4. Duration</label>
                        <select name="hours" id="hours" class="form-control" onchange="loadCourtSlots()">
                            <option value="1">1 Hour</option>
                            <option value="2">2 Hours</option>
                            <option value="3">3 Hours</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>5. Select Available Time Slot</label>
                    <div style="display:flex; gap:1rem; font-size:0.8rem; margin-bottom:0.5rem; flex-wrap:wrap;">
                        <span><span class="badge badge-success">Available</span> Open</span>
                        <span><span class="badge badge-warning">On Hold</span> Temporary FCFS Lock</span>
                        <span><span class="badge badge-neutral">Booked</span> Unavailable</span>
                    </div>
                    <div id="slotGrid" class="slot-grid">
                        <p class="text-muted">Loading slots...</p>
                    </div>
                    <input type="hidden" name="start_time" id="start_time" value="">
                </div>

                <div class="form-group" style="margin-top:1rem;">
                    <label for="coupon_code">Promo / Reward Coupon (Optional, requires 1,000+ loyalty points)</label>
                    <input type="text" name="coupon_code" id="coupon_code" class="form-control" placeholder="e.g. WELCOME20">
                </div>

                <div style="display:flex; gap:0.75rem; flex-wrap:wrap; margin-top:1.25rem;">
                    <button type="submit" name="action_type" value="book_now" class="btn btn-secondary" style="flex:1;">
                        <i class="fa-solid fa-clock"></i> Hold Slot (Book Now)
                    </button>
                    <button type="submit" name="action_type" value="pay_now" class="btn btn-primary" style="flex:1;">
                        <i class="fa-solid fa-credit-card"></i> Lock &amp; Pay Now
                    </button>
                </div>
            </form>
        </div>

        <aside class="surface-card">
            <h3 style="margin-bottom:0.75rem;">Booking &amp; Pricing Summary</h3>
            <p class="text-muted" style="font-size:0.88rem; margin-bottom:1rem;">Rates adjust automatically for court base rate, weekend matches, and evening peak hours.</p>
            <div style="background:var(--background); border:1px solid var(--border); border-radius:var(--radius-sm); padding:1rem; display:flex; flex-direction:column; gap:0.6rem;">
                <div style="display:flex; justify-content:space-between;"><span class="text-muted">Court</span><strong id="sumCourt">-</strong></div>
                <div style="display:flex; justify-content:space-between;"><span class="text-muted">Selected Time</span><strong id="sumTime">-</strong></div>
                <div style="display:flex; justify-content:space-between;"><span class="text-muted">Rate / Hour</span><strong id="sumRate">Rs. 0</strong></div>
                <div style="display:flex; justify-content:space-between;"><span class="text-muted">Pricing Tier</span><span id="sumConditions" class="badge badge-neutral">-</span></div>
                <hr style="border:none; border-top:1px dashed var(--border);">
                <div style="display:flex; justify-content:space-between; font-size:1.15rem;"><strong>Total</strong><strong style="color:var(--primary);" id="sumTotal">Rs. 0.00</strong></div>
            </div>
            <div class="alert alert-warning" style="margin-top:1rem; margin-bottom:0; font-size:0.84rem;">
                <i class="fa-solid fa-shield-halved"></i>
                <span>Backed by MySQL row-level locking &amp; unique slot constraints so no two players can book the same court &amp; hour.</span>
            </div>
        </aside>
    </div>
</main>

<script>
const ALL_COURTS = <?= json_encode($courts) ?>;
const INITIAL_COURT_ID = <?= (int)$preCourtId ?>;
const INITIAL_TIME = <?= json_encode($preTime) ?>;
let currentSlots = [];

function filterCourtsByFutsal(preferCourtId = 0) {
    const fid = Number(document.getElementById('futsal_id').value);
    const sel = document.getElementById('court_id');
    const filtered = ALL_COURTS.filter(c => Number(c.futsal_id) === fid);
    sel.innerHTML = filtered.map(c =>
        `<option value="${c.id}">${c.name} (${c.court_type}, ${c.surface_type}) — Rs. ${Math.round(c.base_rate)}/hr</option>`
    ).join('');
    if (preferCourtId && filtered.some(c => Number(c.id) === preferCourtId)) {
        sel.value = preferCourtId;
    }
    loadCourtSlots();
}

async function loadCourtSlots() {
    const courtId = document.getElementById('court_id').value;
    const dateVal = document.getElementById('booking_date').value;
    const hours = document.getElementById('hours').value;
    const grid = document.getElementById('slotGrid');

    document.getElementById('start_time').value = '';
    updateSummary(null);

    if (!courtId || !dateVal) {
        grid.innerHTML = '<p class="text-muted">Select a court and date to view slots.</p>';
        return;
    }

    grid.innerHTML = '<p class="text-muted">Checking real-time FCFS slots...</p>';
    const res = await fetch(`api/slots.php?court_id=${courtId}&date=${dateVal}&hours=${hours}`);
    const data = await res.json();
    currentSlots = data.slots || [];

    if (!currentSlots.length) {
        grid.innerHTML = '<p class="text-danger">Venue is closed or no slots configured for this day.</p>';
        return;
    }

    grid.innerHTML = currentSlots.map(sl => {
        const cls = sl.available ? 'available' : sl.state;
        const sub = sl.available
            ? `Rs. ${Math.round(sl.dynamic_rate)}/hr`
            : (sl.state === 'held' ? 'On Hold' : (sl.state === 'booked' ? 'Booked' : 'Unavailable'));
        return `<button type="button" class="time-slot ${cls}" ${sl.available ? '' : 'disabled'} data-time="${sl.start_time}" onclick="pickSlot('${sl.start_time}', this)">
            <span>${sl.label}</span>
            <small>${sub}</small>
        </button>`;
    }).join('');

    if (INITIAL_TIME) {
        const btn = grid.querySelector(`[data-time="${INITIAL_TIME}"]:not([disabled])`);
        if (btn) btn.click();
    }
}

function pickSlot(timeVal, btnEl) {
    document.querySelectorAll('#slotGrid .time-slot.selected').forEach(b => b.classList.remove('selected'));
    btnEl.classList.add('selected');
    document.getElementById('start_time').value = timeVal;
    const slotObj = currentSlots.find(s => s.start_time === timeVal);
    updateSummary(slotObj);
}

function updateSummary(slotObj) {
    const courtId = Number(document.getElementById('court_id').value);
    const court = ALL_COURTS.find(c => Number(c.id) === courtId);
    document.getElementById('sumCourt').textContent = court ? court.name : '-';
    if (!slotObj) {
        document.getElementById('sumTime').textContent = '-';
        document.getElementById('sumRate').textContent = 'Rs. 0';
        document.getElementById('sumConditions').textContent = '-';
        document.getElementById('sumTotal').textContent = 'Rs. 0.00';
        return;
    }
    document.getElementById('sumTime').textContent = slotObj.label;
    document.getElementById('sumRate').textContent = 'Rs. ' + Number(slotObj.dynamic_rate).toFixed(2);
    document.getElementById('sumConditions').textContent = (slotObj.conditions || []).join(', ');
    document.getElementById('sumTotal').textContent = 'Rs. ' + Number(slotObj.total_amount).toFixed(2);
}

document.addEventListener('DOMContentLoaded', () => filterCourtsByFutsal(INITIAL_COURT_ID));
</script>
<?php render_footer(); ?>
