<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/futsal_repository.php';
require_once __DIR__ . '/includes/booking_service.php';
require_once __DIR__ . '/includes/layout.php';

$futsalId = (int)($_GET['id'] ?? 0);
if ($futsalId <= 0) {
    header('Location: explore.php');
    exit();
}

$futsal = fetch_futsal_detail($pdo, $futsalId);
if (!$futsal || ($futsal['verification_status'] !== 'approved' && current_role() !== 'super_admin' && (int)$futsal['owner_id'] !== current_user_id())) {
    flash_set('error', 'Futsal venue not found or pending verification.');
    header('Location: explore.php');
    exit();
}

$gallery = get_futsal_gallery($futsal);
$dayNames = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$today = date('Y-m-d');

$isFav = false;
$canReview = false;
if (is_logged_in() && current_role() === 'customer') {
    $fChk = $pdo->prepare("SELECT 1 FROM favorites WHERE user_id = ? AND futsal_id = ?");
    $fChk->execute([current_user_id(), $futsalId]);
    $isFav = (bool)$fChk->fetchColumn();

    $rChk = $pdo->prepare("SELECT 1 FROM bookings WHERE user_id = ? AND futsal_id = ? AND status IN ('paid','confirmed','completed') LIMIT 1");
    $rChk->execute([current_user_id(), $futsalId]);
    $canReview = (bool)$rChk->fetchColumn();
}

render_head($futsal['name'], '', true);
render_navbar('explore');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <a href="explore.php" class="text-muted" style="font-size:0.9rem;"><i class="fa-solid fa-arrow-left"></i> Back to Explore</a>
            <h1 style="margin-top:0.25rem;"><?= e($futsal['name']) ?></h1>
            <div class="futsal-meta" style="margin-top:0.35rem;">
                <span><i class="fa-solid fa-location-dot"></i> <?= e($futsal['address_line']) ?>, <?= e($futsal['area']) ?>, <?= e($futsal['city']) ?></span>
                <span id="detailDistanceBadge"></span>
                <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$futsal['review_count'] > 0 ? number_format((float)$futsal['avg_rating'], 1) . ' (' . (int)$futsal['review_count'] . ' reviews)' : 'New Venue' ?></span>
            </div>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <?php if (current_role() === 'customer'): ?>
                <button type="button" class="btn btn-outline btn-sm" onclick="toggleDetailFav(<?= (int)$futsal['id'] ?>, this)">
                    <i class="<?= $isFav ? 'fa-solid text-danger' : 'fa-regular' ?> fa-heart"></i> <?= $isFav ? 'Saved' : 'Save' ?>
                </button>
            <?php endif; ?>
            <a href="https://www.google.com/maps/dir/?api=1&destination=<?= e((string)$futsal['latitude']) ?>,<?= e((string)$futsal['longitude']) ?>" target="_blank" class="btn btn-outline btn-sm">
                <i class="fa-solid fa-diamond-turn-right"></i> Get Directions
            </a>
            <a href="book.php?futsal_id=<?= (int)$futsal['id'] ?>" class="btn btn-primary btn-sm">
                <i class="fa-solid fa-calendar-plus"></i> Book Now
            </a>
        </div>
    </div>

    <div class="gallery-grid" style="margin-bottom:1.75rem;">
        <?php foreach ($gallery as $img): ?>
            <img src="<?= e($img) ?>" alt="<?= e($futsal['name']) ?> photo" class="gallery-img" onerror="this.src='assets/images/fallback-futsal.jpg'">
        <?php endforeach; ?>
    </div>

    <div class="grid grid-3" style="align-items:start;">
        <div style="grid-column: span 2; display:flex; flex-direction:column; gap:1.5rem;">
            <div class="surface-card">
                <h2 style="font-size:1.3rem; margin-bottom:0.75rem;">About This Venue</h2>
                <p class="text-muted"><?= nl2br(e($futsal['description'])) ?></p>
                <div class="chip-row" style="margin-top:1rem;">
                    <span class="chip chip-primary"><?= e($futsal['surface_type']) ?></span>
                    <?php foreach ($futsal['facilities_list'] as $fac): ?>
                        <span class="chip"><?= e($fac) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Courts & Live Slots -->
            <div class="surface-card">
                <h2 style="font-size:1.3rem; margin-bottom:0.4rem;">Available Courts &amp; Pricing</h2>
                <p class="text-muted" style="font-size:0.9rem; margin-bottom:1rem;">Choose a specific court below to check today's FCFS availability or proceed directly to booking.</p>

                <div style="display:flex; flex-direction:column; gap:1rem;">
                    <?php foreach ($futsal['courts'] as $court): ?>
                        <?php $todaySlots = get_court_slots_for_date($pdo, (int)$court['id'], $today, 1); ?>
                        <div style="border:1px solid var(--border); border-radius:var(--radius-md); padding:1.1rem; background:var(--background);">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:0.75rem; margin-bottom:0.65rem;">
                                <div>
                                    <h3 style="font-size:1.08rem;"><?= e($court['name']) ?></h3>
                                    <div class="futsal-meta" style="margin-top:0.2rem;">
                                        <span><?= e($court['court_type']) ?></span>
                                        <span><?= e($court['surface_type']) ?></span>
                                        <span>Capacity: <?= (int)$court['capacity'] ?> players</span>
                                        <span><?= (int)$court['is_indoor'] === 1 ? 'Indoor' : 'Outdoor' ?></span>
                                    </div>
                                </div>
                                <div style="text-align:right;">
                                    <div class="price-tag"><strong>Rs. <?= number_format((float)$court['base_rate'], 0) ?></strong><span>/hr base</span></div>
                                    <a href="book.php?futsal_id=<?= (int)$futsal['id'] ?>&court_id=<?= (int)$court['id'] ?>" class="btn btn-primary btn-sm" style="margin-top:0.4rem;">Select Court</a>
                                </div>
                            </div>
                            <?php if (!empty($court['description'])): ?>
                                <p class="text-muted" style="font-size:0.86rem; margin-bottom:0.75rem;"><?= e($court['description']) ?></p>
                            <?php endif; ?>

                            <div style="font-size:0.82rem; font-weight:600; margin-bottom:0.4rem;">Today's Available Slots:</div>
                            <div style="display:flex; flex-wrap:wrap; gap:0.35rem;">
                                <?php $shown = 0; foreach ($todaySlots as $sl): if (!$sl['available']) continue; $shown++; ?>
                                    <a href="book.php?futsal_id=<?= (int)$futsal['id'] ?>&court_id=<?= (int)$court['id'] ?>&date=<?= e($today) ?>&time=<?= e($sl['start_time']) ?>" class="badge badge-success" style="text-decoration:none;">
                                        <?= e($sl['label']) ?> &bull; Rs. <?= number_format($sl['dynamic_rate'], 0) ?>
                                    </a>
                                <?php endforeach; ?>
                                <?php if ($shown === 0): ?>
                                    <span class="badge badge-neutral">No remaining slots today — try tomorrow on Booking page</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Reviews Section -->
            <div class="surface-card" id="reviews">
                <h2 style="font-size:1.3rem; margin-bottom:1rem;">Player Reviews (<?= count($futsal['reviews']) ?>)</h2>
                <?php if ($canReview): ?>
                    <form onsubmit="submitFutsalReview(event)" style="border:1px solid var(--border); padding:1rem; border-radius:var(--radius-sm); background:var(--background); margin-bottom:1.25rem;">
                        <strong style="display:block; margin-bottom:0.5rem;">Rate Your Experience</strong>
                        <div class="grid grid-2" style="gap:0.75rem;">
                            <div class="form-group" style="margin:0;">
                                <label>Rating</label>
                                <select id="revRating" class="form-control" required>
                                    <option value="5">5 - Excellent</option>
                                    <option value="4">4 - Very Good</option>
                                    <option value="3">3 - Good</option>
                                    <option value="2">2 - Fair</option>
                                    <option value="1">1 - Poor</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin:0;">
                                <label>Your Comment</label>
                                <input type="text" id="revComment" class="form-control" required minlength="5" placeholder="Share turf quality, lighting, service...">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm" style="margin-top:0.75rem;">Submit Verified Review</button>
                        <span id="revMsg" style="margin-left:0.75rem; font-size:0.86rem;"></span>
                    </form>
                <?php elseif (is_logged_in() && current_role() === 'customer'): ?>
                    <p class="text-muted" style="font-size:0.86rem; margin-bottom:1rem;">Complete a paid booking at this futsal to submit a verified player review.</p>
                <?php endif; ?>

                <?php if (empty($futsal['reviews'])): ?>
                    <p class="text-muted">No player reviews yet for this venue.</p>
                <?php else: ?>
                    <div style="display:flex; flex-direction:column; gap:0.85rem;">
                        <?php foreach ($futsal['reviews'] as $rv): ?>
                            <div style="border-bottom:1px solid var(--border); padding-bottom:0.85rem;">
                                <div style="display:flex; justify-content:space-between; align-items:center;">
                                    <strong><?= e($rv['customer_name']) ?></strong>
                                    <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$rv['rating'] ?>/5</span>
                                </div>
                                <p style="margin-top:0.35rem; font-size:0.92rem;"><?= e($rv['comment']) ?></p>
                                <small class="text-muted"><?= date('M j, Y', strtotime($rv['created_at'])) ?></small>
                                <?php if (!empty($rv['owner_reply'])): ?>
                                    <div style="margin-top:0.5rem; padding:0.55rem 0.75rem; background:var(--secondary); border-radius:6px; font-size:0.86rem;">
                                        <strong>Owner Reply:</strong> <?= e($rv['owner_reply']) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <aside style="display:flex; flex-direction:column; gap:1.25rem;">
            <div class="surface-card">
                <h3 style="font-size:1.1rem; margin-bottom:0.75rem;">Location &amp; Map</h3>
                <div id="detailMap" class="map-box" style="height:260px; margin-bottom:0.75rem;"></div>
                <p style="font-size:0.88rem;"><strong>Address:</strong> <?= e($futsal['address_line']) ?></p>
                <?php if (!empty($futsal['landmark'])): ?>
                    <p style="font-size:0.86rem;" class="text-muted"><strong>Landmark:</strong> <?= e($futsal['landmark']) ?></p>
                <?php endif; ?>
                <p style="font-size:0.86rem; margin-top:0.35rem;"><strong>Contact:</strong> <?= e($futsal['contact_phone']) ?></p>
            </div>

            <div class="surface-card">
                <h3 style="font-size:1.1rem; margin-bottom:0.75rem;">Operating Hours</h3>
                <table class="data-table" style="font-size:0.84rem;">
                    <tbody>
                        <?php foreach ($futsal['operating_hours'] as $oh): ?>
                            <tr>
                                <td><strong><?= e($dayNames[(int)$oh['day_of_week']] ?? 'Day') ?></strong></td>
                                <td><?= (int)$oh['is_closed'] ? '<span class="text-danger">Closed</span>' : date('g:i A', strtotime($oh['open_time'])) . ' – ' . date('g:i A', strtotime($oh['close_time'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="surface-card">
                <h3 style="font-size:1.1rem; margin-bottom:0.5rem;">Cancellation Policy</h3>
                <p class="text-muted" style="font-size:0.88rem;">
                    Cancel paid bookings at least <strong><?= (int)$futsal['cancellation_policy_hours'] ?> hours</strong> before match time for a <strong><?= (float)$futsal['refund_percentage'] ?>%</strong> refund. Unpaid holds expire automatically after 10 minutes.
                </p>
            </div>
        </aside>
    </div>
</main>

<script src="assets/js/location.js"></script>
<script>
const lat = <?= (float)$futsal['latitude'] ?>;
const lng = <?= (float)$futsal['longitude'] ?>;
const dMap = L.map('detailMap').setView([lat, lng], 14);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(dMap);
L.marker([lat, lng]).addTo(dMap).bindPopup(<?= json_encode($futsal['name']) ?>).openPopup();

if (window.USER_COORDS) {
    const dist = haversineKm(window.USER_COORDS.lat, window.USER_COORDS.lng, lat, lng);
    document.getElementById('detailDistanceBadge').innerHTML = `<i class="fa-solid fa-route"></i> ${dist} km from you`;
}

async function toggleDetailFav(fid, btn) {
    const res = await fetch('api/favorites.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({ futsal_id: fid })
    });
    const data = await res.json();
    if (data.ok) {
        btn.innerHTML = data.favorited
            ? '<i class="fa-solid fa-heart text-danger"></i> Saved'
            : '<i class="fa-regular fa-heart"></i> Save';
    }
}

async function submitFutsalReview(e) {
    e.preventDefault();
    const res = await fetch('api/reviews.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({
            futsal_id: <?= (int)$futsalId ?>,
            rating: document.getElementById('revRating').value,
            comment: document.getElementById('revComment').value
        })
    });
    const data = await res.json();
    document.getElementById('revMsg').textContent = data.message || data.error;
    if (data.ok) setTimeout(() => location.reload(), 700);
}
</script>
<?php render_footer(); ?>
