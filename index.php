<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/futsal_repository.php';
require_once __DIR__ . '/includes/recommendations.php';
require_once __DIR__ . '/includes/layout.php';

$allFutsals = fetch_approved_futsals($pdo, ['sort' => 'featured']);
$featuredFutsals = array_slice(array_values(array_filter($allFutsals, fn($f) => (int)$f['is_featured'] === 1)), 0, 3);
if (empty($featuredFutsals)) {
    $featuredFutsals = array_slice($allFutsals, 0, 3);
}
$cities = fetch_distinct_cities($pdo);
$areas = fetch_distinct_areas($pdo);
$recommendations = get_personalized_recommendations($pdo, current_user_id(), [], 3);

$recentReviews = $pdo->query("
    SELECT r.*, u.name AS customer_name, f.name AS futsal_name, fl.area, fl.city
    FROM reviews r
    JOIN users u ON u.id = r.user_id
    JOIN futsals f ON f.id = r.futsal_id
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    ORDER BY r.created_at DESC
    LIMIT 3
")->fetchAll();

$mapData = [];
foreach ($allFutsals as $f) {
    $mapData[] = [
        'id' => (int)$f['id'],
        'name' => $f['name'],
        'area' => $f['area'],
        'city' => $f['city'],
        'lat' => (float)$f['latitude'],
        'lng' => (float)$f['longitude'],
        'min_price' => (float)$f['min_price'],
        'court_count' => (int)$f['court_count'],
        'cover' => get_futsal_cover($f),
    ];
}

render_head('Book Futsal Courts Across Multiple Venues', '', true);
render_navbar('home');
?>

<section class="hero-section">
    <div class="container hero-grid">
        <div class="hero-content animate-fade-up">
            <div class="hero-eyebrow"><i class="fa-solid fa-bolt"></i> Multi-Futsal Discovery &amp; Instant FCFS Booking</div>
            <h1 class="hero-title">Discover &amp; Book <span>Top Futsal Courts</span> Near You.</h1>
            <p class="hero-desc">Compare verified indoor and artificial turf venues across Kathmandu Valley, check real-time court slots, get AI-powered recommendations, and lock your match fairly.</p>

            <form action="explore.php" method="GET" class="hero-search-bar">
                <div class="hero-field">
                    <label for="heroSearchQ"><i class="fa-solid fa-magnifying-glass"></i> Location or Futsal</label>
                    <input type="text" id="heroSearchQ" name="q" class="form-control" placeholder="City, area, or arena..." aria-label="Search location or futsal">
                </div>
                <div class="hero-field">
                    <label for="heroSearchDate"><i class="fa-regular fa-calendar"></i> Date</label>
                    <input type="date" id="heroSearchDate" name="date" class="form-control" value="<?= date('Y-m-d') ?>" min="<?= date('Y-m-d') ?>" aria-label="Match date">
                </div>
                <div class="hero-field">
                    <label for="heroSearchTime"><i class="fa-regular fa-clock"></i> Time Slot</label>
                    <select id="heroSearchTime" name="time_pref" class="form-control" aria-label="Preferred time">
                        <option value="">Any Time</option>
                        <option value="morning">Morning (6–11 AM)</option>
                        <option value="afternoon">Afternoon (12–4 PM)</option>
                        <option value="evening">Evening (5–9 PM)</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary hero-search-btn"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
            </form>

            <div class="hero-geo-bar">
                <button type="button" class="btn btn-secondary btn-sm" onclick="detectHomeLocation()">
                    <i class="fa-solid fa-location-crosshairs"></i> Find Nearest Futsals
                </button>
                <select id="fallbackAreaSelect" class="form-control hero-area-select" onchange="applyFallbackArea(this)" aria-label="Pick fallback area">
                    <option value="">Or pick fallback area...</option>
                    <?php foreach ($areas as $ar): ?>
                        <option value="<?= e($ar['lat']) ?>,<?= e($ar['lng']) ?>"><?= e($ar['area']) ?>, <?= e($ar['city']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span id="geoStatusText" class="geo-status-pill" aria-live="polite"></span>
            </div>

            <div class="hero-highlights">
                <span><i class="fa-solid fa-circle-check"></i> <?= count($allFutsals) ?> Approved Futsals</span>
                <span><i class="fa-solid fa-circle-check"></i> Fair FCFS Slot Locking</span>
                <span><i class="fa-solid fa-circle-check"></i> Haversine Nearest Route</span>
            </div>
        </div>

        <div class="hero-media animate-fade-up">
            <img src="assets/images/hero-futsal.jpg" alt="Modern indoor artificial turf futsal pitch with goalposts and football" onerror="this.src='assets/images/fallback-futsal.jpg'">
            <div class="hero-media-caption">
                <div>
                    <strong>Verified Multi-Court Arenas</strong>
                    <small>Live slot availability across <?= count($cities) ?> city hub(s)</small>
                </div>
                <a href="explore.php" class="btn btn-primary btn-sm">Explore <i class="fa-solid fa-arrow-right"></i></a>
            </div>
        </div>
    </div>
</section>

<!-- Nearby Futsals (Haversine Powered) -->
<section class="section" id="nearbySection">
    <div class="container">
        <div class="section-header">
            <div>
                <h2 class="section-title">Nearby Futsals</h2>
                <p class="section-subtitle" id="nearbySubtitle">Ranked dynamically using the Haversine geographical distance algorithm.</p>
            </div>
            <a href="explore.php?sort=nearest" class="btn btn-outline btn-sm">View All Nearby <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <div id="nearbyGrid" class="grid grid-3">
            <?php foreach (array_slice($allFutsals, 0, 3) as $f): ?>
                <article class="futsal-card">
                    <div class="futsal-thumb">
                        <img src="<?= e(get_futsal_cover($f)) ?>" alt="<?= e($f['name']) ?>" onerror="this.src='assets/images/fallback-futsal.jpg'">
                        <span class="thumb-badge-top"><?= e($f['surface_type']) ?></span>
                        <span class="thumb-badge-right"><?= (int)$f['court_count'] ?> Courts</span>
                    </div>
                    <div class="futsal-body">
                        <div class="futsal-title-row">
                            <h3 class="futsal-title"><a href="futsal_details.php?id=<?= (int)$f['id'] ?>"><?= e($f['name']) ?></a></h3>
                            <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$f['review_count'] > 0 ? number_format($f['avg_rating'], 1) : 'New' ?></span>
                        </div>
                        <div class="futsal-meta">
                            <span><i class="fa-solid fa-location-dot"></i> <?= e($f['area']) ?>, <?= e($f['city']) ?></span>
                        </div>
                        <div class="futsal-footer">
                            <div class="price-tag"><strong>Rs. <?= number_format($f['min_price'], 0) ?></strong><span>/hr</span></div>
                            <a href="futsal_details.php?id=<?= (int)$f['id'] ?>" class="btn btn-primary btn-sm">View &amp; Book</a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Content-Based Recommendations -->
<section class="section section-muted">
    <div class="container">
        <div class="section-header">
            <div>
                <h2 class="section-title">Recommended Futsals For You</h2>
                <p class="section-subtitle">Scored via Content-Based Filtering (Location 35%, Rating 25%, Price 20%, Availability 20%).</p>
            </div>
            <a href="<?= is_logged_in() ? 'dashboard.php#preferences' : 'explore.php' ?>" class="btn btn-outline btn-sm">Customize Preferences</a>
        </div>
        <div id="recommendedGrid" class="grid grid-3">
            <?php foreach ($recommendations as $rec): ?>
                <article class="futsal-card">
                    <div class="futsal-thumb">
                        <img src="<?= e(get_futsal_cover($rec)) ?>" alt="<?= e($rec['name']) ?>" onerror="this.src='assets/images/fallback-futsal.jpg'">
                        <span class="thumb-badge-top"><i class="fa-solid fa-wand-magic-sparkles"></i> <?= $rec['recommendation_score'] ?>% Match</span>
                        <span class="thumb-badge-right"><?= (int)$rec['open_slots_count'] ?> Slots Today</span>
                    </div>
                    <div class="futsal-body">
                        <div class="futsal-title-row">
                            <h3 class="futsal-title"><a href="futsal_details.php?id=<?= (int)$rec['id'] ?>"><?= e($rec['name']) ?></a></h3>
                            <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$rec['review_count'] > 0 ? number_format($rec['avg_rating'], 1) : 'New' ?></span>
                        </div>
                        <div class="futsal-meta">
                            <span><i class="fa-solid fa-location-dot"></i> <?= e($rec['area']) ?>, <?= e($rec['city']) ?></span>
                            <?php if ($rec['distance_km'] !== null): ?>
                                <span><i class="fa-solid fa-route"></i> <?= e((string)$rec['distance_km']) ?> km</span>
                            <?php endif; ?>
                        </div>
                        <div class="chip-row">
                            <?php foreach ($rec['reasons'] as $reason): ?>
                                <span class="chip chip-primary"><?= e($reason) ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="score-bar-wrap">
                            <div>Location <?= $rec['score_breakdown']['location'] ?>%<div class="score-bar-track"><div class="score-bar-fill" style="width:<?= $rec['score_breakdown']['location'] ?>%"></div></div></div>
                            <div>Price <?= $rec['score_breakdown']['price'] ?>%<div class="score-bar-track"><div class="score-bar-fill" style="width:<?= $rec['score_breakdown']['price'] ?>%"></div></div></div>
                        </div>
                        <div class="futsal-footer">
                            <div class="price-tag"><strong>Rs. <?= number_format($rec['min_price'], 0) ?></strong><span>/hr</span></div>
                            <a href="book.php?futsal_id=<?= (int)$rec['id'] ?>" class="btn btn-primary btn-sm">Book Slot</a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Featured Futsals -->
<section class="section">
    <div class="container">
        <div class="section-header">
            <div>
                <h2 class="section-title">Featured Futsals</h2>
                <p class="section-subtitle">Verified multi-court arenas with top facilities across cities.</p>
            </div>
            <a href="explore.php" class="btn btn-outline btn-sm">Explore All <?= count($allFutsals) ?> Venues</a>
        </div>
        <div class="grid grid-3">
            <?php foreach ($featuredFutsals as $f): ?>
                <article class="futsal-card">
                    <div class="futsal-thumb">
                        <img src="<?= e(get_futsal_cover($f)) ?>" alt="<?= e($f['name']) ?>" onerror="this.src='assets/images/fallback-futsal.jpg'">
                        <span class="thumb-badge-top">Verified Venue</span>
                        <span class="thumb-badge-right"><?= (int)$f['court_count'] ?> Courts</span>
                    </div>
                    <div class="futsal-body">
                        <div class="futsal-title-row">
                            <h3 class="futsal-title"><a href="futsal_details.php?id=<?= (int)$f['id'] ?>"><?= e($f['name']) ?></a></h3>
                            <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$f['review_count'] > 0 ? number_format($f['avg_rating'], 1) : 'New' ?></span>
                        </div>
                        <p class="text-muted" style="font-size:0.88rem;"><?= e(mb_strimwidth((string)$f['description'], 0, 110, '...')) ?></p>
                        <div class="chip-row">
                            <?php foreach (array_slice($f['facilities_list'], 0, 3) as $fac): ?>
                                <span class="chip"><?= e($fac) ?></span>
                            <?php endforeach; ?>
                        </div>
                        <div class="futsal-footer">
                            <div class="price-tag"><strong>Rs. <?= number_format($f['min_price'], 0) ?></strong><span>/hr+</span></div>
                            <div style="display:flex; gap:0.4rem;">
                                <a href="futsal_details.php?id=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Details</a>
                                <a href="book.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-primary btn-sm">Book</a>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- Popular Locations & Interactive Map -->
<section class="section section-muted">
    <div class="container">
        <div class="section-header">
            <div>
                <h2 class="section-title">Popular Locations &amp; Venue Map</h2>
                <p class="section-subtitle">Explore verified futsal businesses pinned across Kathmandu, Lalitpur, and Bhaktapur.</p>
            </div>
        </div>

        <div class="grid grid-3" style="margin-bottom:1.5rem;">
            <?php foreach ($cities as $c): ?>
                <a href="explore.php?city=<?= urlencode($c['city']) ?>" class="surface-card surface-card-link">
                    <div>
                        <h3 style="font-size:1.08rem;"><i class="fa-solid fa-location-dot text-primary"></i> <?= e($c['city']) ?></h3>
                        <span class="text-muted" style="font-size:0.86rem;"><?= (int)$c['venue_count'] ?> Verified Futsal(s)</span>
                    </div>
                    <i class="fa-solid fa-chevron-right text-muted"></i>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="surface-card" style="padding:0.75rem;">
            <div id="homeVenuesMap" class="map-box"></div>
        </div>
    </div>
</section>

<!-- How It Works & Why Choose Us -->
<section class="section">
    <div class="container">
        <div class="grid grid-2" style="align-items:center; gap:2.5rem;">
            <div>
                <h2 class="section-title" style="margin-bottom:0.75rem;">How It Works</h2>
                <p class="text-muted" style="margin-bottom:1.5rem;">Book any futsal court in four transparent steps backed by database-enforced FCFS allocation.</p>
                <div class="grid" style="gap:0.9rem;">
                    <div class="surface-card step-card">
                        <span class="step-num">1</span>
                        <div><strong>Discover Nearby Venues</strong><p class="text-muted" style="font-size:0.88rem;">Use geolocation or area search to sort arenas by Haversine distance and facilities.</p></div>
                    </div>
                    <div class="surface-card step-card">
                        <span class="step-num">2</span>
                        <div><strong>Compare Courts &amp; Live Slots</strong><p class="text-muted" style="font-size:0.88rem;">Pick a specific 5v5, 6v6, or 7v7 court and see real-time available, held, or booked hours.</p></div>
                    </div>
                    <div class="surface-card step-card">
                        <span class="step-num">3</span>
                        <div><strong>Fair FCFS Reservation Hold</strong><p class="text-muted" style="font-size:0.88rem;">The earliest confirmed request locks the slot with a 10-minute payment window—zero double bookings.</p></div>
                    </div>
                    <div class="surface-card step-card">
                        <span class="step-num">4</span>
                        <div><strong>Pay &amp; Earn Loyalty Rewards</strong><p class="text-muted" style="font-size:0.88rem;">Complete payment via eSewa or quick checkout and earn 100 points per match toward 50% reward coupons.</p></div>
                    </div>
                </div>
            </div>
            <div>
                <img src="assets/images/futsals/match-action.jpg" alt="Players competing in an energetic 5v5 futsal match" class="gallery-img" style="aspect-ratio:4/3; border-radius:var(--radius-xl);" onerror="this.src='assets/images/fallback-futsal.jpg'">
                <div class="grid grid-2" style="margin-top:1rem; gap:1rem;">
                    <div class="surface-card" style="padding:1.05rem;">
                        <h4 class="text-primary"><i class="fa-solid fa-shield-halved"></i> Zero Double Bookings</h4>
                        <p class="text-muted" style="font-size:0.85rem;">MySQL transactions, row locks, and unique slot constraints protect every kick-off.</p>
                    </div>
                    <div class="surface-card" style="padding:1.05rem;">
                        <h4 class="text-primary"><i class="fa-solid fa-robot"></i> AI Smart Assistant</h4>
                        <p class="text-muted" style="font-size:0.85rem;">Ask our assistant for cheapest courts, Saturday evening slots, or nearby turf.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Player Reviews / Testimonials -->
<section class="section section-muted">
    <div class="container">
        <div class="section-header">
            <div>
                <h2 class="section-title">What Players Say</h2>
                <p class="section-subtitle">Verified player reviews tied directly to completed futsal bookings.</p>
            </div>
            <a href="explore.php" class="btn btn-outline btn-sm">Browse All Venues</a>
        </div>
        <?php if (!empty($recentReviews)): ?>
            <div class="grid grid-3">
                <?php foreach ($recentReviews as $rv): ?>
                    <div class="surface-card">
                        <div style="display:flex; justify-content:space-between; margin-bottom:0.5rem;">
                            <strong><?= e($rv['customer_name']) ?></strong>
                            <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$rv['rating'] ?>/5</span>
                        </div>
                        <p class="text-muted" style="font-size:0.9rem; margin-bottom:0.75rem;">"<?= e($rv['comment']) ?>"</p>
                        <small style="color:var(--primary); font-weight:600;"><?= e($rv['futsal_name']) ?> &bull; <?= e($rv['area']) ?></small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="surface-card" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
                <div>
                    <h4>Be the First to Review Your Match</h4>
                    <p class="text-muted">Reviews are strictly verified from completed bookings—log in after your match to rate your futsal experience.</p>
                </div>
                <a href="explore.php" class="btn btn-primary btn-sm">Find a Court</a>
            </div>
        <?php endif; ?>
    </div>
</section>

<script src="assets/js/location.js"></script>
<script>
const HOME_VENUES = <?= json_encode($mapData) ?>;
const map = L.map('homeVenuesMap').setView([27.7172, 85.3240], 12);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
const bounds = [];
HOME_VENUES.forEach(v => {
    const m = L.marker([v.lat, v.lng]).addTo(map);
    m.bindPopup(`
        <div style="min-width:200px;">
            <img src="${v.cover}" alt="${v.name}" style="width:100%;height:95px;object-fit:cover;border-radius:6px;margin-bottom:6px;">
            <strong>${v.name}</strong><br>
            <small>${v.area}, ${v.city}</small><br>
            <strong style="color:#76543D;">From Rs. ${v.min_price}/hr</strong> (${v.court_count} courts)<br>
            <div style="margin-top:6px;display:flex;gap:6px;">
                <a href="futsal_details.php?id=${v.id}" style="color:#76543D;font-weight:700;">Details</a> &bull;
                <a href="https://www.google.com/maps/dir/?api=1&destination=${v.lat},${v.lng}" target="_blank">Navigate</a>
            </div>
        </div>
    `);
    bounds.push([v.lat, v.lng]);
});
if (bounds.length) map.fitBounds(bounds, { padding: [40, 40] });

async function refreshHomeByLocation(lat, lng, label) {
    document.getElementById('geoStatusText').textContent = 'Showing distances from: ' + label;
    document.getElementById('nearbySubtitle').textContent = 'Sorted by Haversine distance from ' + label;

    const [nearRes, recRes] = await Promise.all([
        fetch(`api/futsals.php?lat=${lat}&lng=${lng}&sort=nearest`),
        fetch(`api/recommendations.php?lat=${lat}&lng=${lng}&limit=3`)
    ]);
    const nearData = await nearRes.json();
    const recData = await recRes.json();

    if (nearData.ok && nearData.futsals.length) {
        document.getElementById('nearbyGrid').innerHTML = nearData.futsals.slice(0, 3).map(f => `
            <article class="futsal-card">
                <div class="futsal-thumb">
                    <img src="${f.cover_url}" alt="${f.name}" onerror="this.src='assets/images/fallback-futsal.jpg'">
                    <span class="thumb-badge-top"><i class="fa-solid fa-route"></i> ${f.distance_km} km away</span>
                    <span class="thumb-badge-right">${f.court_count} Courts</span>
                </div>
                <div class="futsal-body">
                    <div class="futsal-title-row">
                        <h3 class="futsal-title"><a href="futsal_details.php?id=${f.id}">${f.name}</a></h3>
                        <span class="rating-pill"><i class="fa-solid fa-star"></i> ${f.review_count > 0 ? Number(f.avg_rating).toFixed(1) : 'New'}</span>
                    </div>
                    <div class="futsal-meta">
                        <span><i class="fa-solid fa-location-dot"></i> ${f.area}, ${f.city}</span>
                        <a href="https://www.google.com/maps/dir/?api=1&destination=${f.latitude},${f.longitude}" target="_blank"><i class="fa-solid fa-diamond-turn-right"></i> Directions</a>
                    </div>
                    <div class="futsal-footer">
                        <div class="price-tag"><strong>Rs. ${Math.round(f.min_price)}</strong><span>/hr</span></div>
                        <a href="futsal_details.php?id=${f.id}" class="btn btn-primary btn-sm">View &amp; Book</a>
                    </div>
                </div>
            </article>
        `).join('');
    }
    if (recData.ok && recData.recommendations.length) {
        document.getElementById('recommendedGrid').innerHTML = recData.recommendations.map(r => `
            <article class="futsal-card">
                <div class="futsal-thumb">
                    <img src="${r.cover_url}" alt="${r.name}" onerror="this.src='assets/images/fallback-futsal.jpg'">
                    <span class="thumb-badge-top"><i class="fa-solid fa-wand-magic-sparkles"></i> ${r.recommendation_score}% Match</span>
                    <span class="thumb-badge-right">${r.open_slots_count} Slots Today</span>
                </div>
                <div class="futsal-body">
                    <div class="futsal-title-row">
                        <h3 class="futsal-title"><a href="futsal_details.php?id=${r.id}">${r.name}</a></h3>
                        <span class="rating-pill"><i class="fa-solid fa-star"></i> ${r.review_count > 0 ? Number(r.avg_rating).toFixed(1) : 'New'}</span>
                    </div>
                    <div class="futsal-meta">
                        <span><i class="fa-solid fa-location-dot"></i> ${r.area}, ${r.city}</span>
                        ${r.distance_km !== null ? `<span><i class="fa-solid fa-route"></i> ${r.distance_km} km</span>` : ''}
                    </div>
                    <div class="chip-row">${r.reasons.map(rs => `<span class="chip chip-primary">${rs}</span>`).join('')}</div>
                    <div class="futsal-footer">
                        <div class="price-tag"><strong>Rs. ${Math.round(r.min_price)}</strong><span>/hr</span></div>
                        <a href="book.php?futsal_id=${r.id}" class="btn btn-primary btn-sm">Book Slot</a>
                    </div>
                </div>
            </article>
        `).join('');
    }
}

function detectHomeLocation() {
    document.getElementById('geoStatusText').textContent = 'Detecting your GPS location...';
    requestBrowserLocation(
        loc => refreshHomeByLocation(loc.lat, loc.lng, loc.label),
        err => { document.getElementById('geoStatusText').textContent = err; }
    );
}
function applyFallbackArea(sel) {
    if (!sel.value) return;
    const [lat, lng] = sel.value.split(',').map(Number);
    const label = sel.options[sel.selectedIndex].text;
    saveUserLocation(lat, lng, label);
    refreshHomeByLocation(lat, lng, label);
}

if (window.USER_COORDS) {
    refreshHomeByLocation(window.USER_COORDS.lat, window.USER_COORDS.lng, window.USER_COORDS.label);
}
</script>
<?php render_footer(); ?>
