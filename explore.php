<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/futsal_repository.php';
require_once __DIR__ . '/includes/layout.php';

$cities = fetch_distinct_cities($pdo);
$areas = fetch_distinct_areas($pdo);

$filters = [
    'q' => trim((string)($_GET['q'] ?? '')),
    'city' => trim((string)($_GET['city'] ?? '')),
    'area' => trim((string)($_GET['area'] ?? '')),
    'min_price' => $_GET['min_price'] ?? '',
    'max_price' => $_GET['max_price'] ?? '',
    'min_rating' => $_GET['min_rating'] ?? '',
    'max_distance' => $_GET['max_distance'] ?? '',
    'surface' => trim((string)($_GET['surface'] ?? '')),
    'facility' => trim((string)($_GET['facility'] ?? '')),
    'sort' => trim((string)($_GET['sort'] ?? 'featured')),
    'lat' => $_GET['lat'] ?? '',
    'lng' => $_GET['lng'] ?? '',
];

$futsals = fetch_approved_futsals($pdo, $filters);

$favIds = [];
if (is_logged_in() && current_role() === 'customer') {
    $favIds = $pdo->prepare("SELECT futsal_id FROM favorites WHERE user_id = ?");
    $favIds->execute([current_user_id()]);
    $favIds = array_map('intval', $favIds->fetchAll(PDO::FETCH_COLUMN));
}

render_head('Explore Futsals', '', true);
render_navbar('explore');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>Explore Futsal Venues</h1>
            <p class="text-muted">Search by city or area, filter by Haversine distance, price, facilities, and compare side-by-side.</p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <button type="button" class="btn btn-secondary btn-sm" onclick="useExploreGPS()"><i class="fa-solid fa-location-crosshairs"></i> Use My Location</button>
            <button type="button" class="btn btn-outline btn-sm" id="toggleViewBtn" onclick="toggleExploreView()"><i class="fa-solid fa-map"></i> Map View</button>
        </div>
    </div>

    <form method="GET" id="exploreFilterForm" class="surface-card" style="margin-bottom:1.5rem;">
        <input type="hidden" name="lat" id="filterLat" value="<?= e((string)$filters['lat']) ?>">
        <input type="hidden" name="lng" id="filterLng" value="<?= e((string)$filters['lng']) ?>">

        <div class="grid grid-4" style="gap:0.85rem;">
            <div class="form-group" style="margin:0;">
                <label>Search Name / Area</label>
                <input type="text" name="q" class="form-control" value="<?= e($filters['q']) ?>" placeholder="e.g. Thamel, Patan, Turf...">
            </div>
            <div class="form-group" style="margin:0;">
                <label>City</label>
                <select name="city" class="form-control">
                    <option value="">All Cities</option>
                    <?php foreach ($cities as $c): ?>
                        <option value="<?= e($c['city']) ?>" <?= $filters['city'] === $c['city'] ? 'selected' : '' ?>><?= e($c['city']) ?> (<?= (int)$c['venue_count'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <label>Fallback Location (If GPS Denied)</label>
                <select id="fallbackPoint" class="form-control" onchange="setFallbackCoords(this)">
                    <option value="">Select Area Reference...</option>
                    <?php foreach ($areas as $ar): ?>
                        <option value="<?= e($ar['lat']) ?>,<?= e($ar['lng']) ?>"><?= e($ar['area']) ?>, <?= e($ar['city']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <label>Sort By</label>
                <select name="sort" class="form-control">
                    <option value="featured" <?= $filters['sort'] === 'featured' ? 'selected' : '' ?>>Featured</option>
                    <option value="nearest" <?= $filters['sort'] === 'nearest' ? 'selected' : '' ?>>Nearest (Haversine km)</option>
                    <option value="cheapest" <?= $filters['sort'] === 'cheapest' ? 'selected' : '' ?>>Cheapest First</option>
                    <option value="highest_rated" <?= $filters['sort'] === 'highest_rated' ? 'selected' : '' ?>>Highest Rated</option>
                </select>
            </div>

            <div class="form-group" style="margin:0;">
                <label>Max Price (Rs./hr)</label>
                <input type="number" name="max_price" class="form-control" value="<?= e((string)$filters['max_price']) ?>" placeholder="e.g. 1500">
            </div>
            <div class="form-group" style="margin:0;">
                <label>Max Distance (km)</label>
                <input type="number" step="0.5" name="max_distance" class="form-control" value="<?= e((string)$filters['max_distance']) ?>" placeholder="e.g. 5">
            </div>
            <div class="form-group" style="margin:0;">
                <label>Min Rating</label>
                <select name="min_rating" class="form-control">
                    <option value="">Any Rating</option>
                    <option value="4" <?= $filters['min_rating'] === '4' ? 'selected' : '' ?>>4.0+ Stars</option>
                    <option value="3" <?= $filters['min_rating'] === '3' ? 'selected' : '' ?>>3.0+ Stars</option>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <label>Facility / Surface</label>
                <select name="facility" class="form-control">
                    <option value="">All Facilities</option>
                    <?php foreach (['Parking', 'Floodlights', 'Showers', 'Changing Rooms', 'Cafeteria', 'WiFi'] as $fac): ?>
                        <option value="<?= e($fac) ?>" <?= $filters['facility'] === $fac ? 'selected' : '' ?>><?= e($fac) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem; margin-top:1rem;">
            <span id="exploreLocationStatus" class="text-muted" style="font-size:0.85rem;">
                <?= ($filters['lat'] !== '' && $filters['lng'] !== '') ? 'Haversine distance active from coordinates (' . e($filters['lat']) . ', ' . e($filters['lng']) . ')' : 'Tip: Click "Use My Location" or pick a fallback area to calculate exact distances.' ?>
            </span>
            <div style="display:flex; gap:0.5rem;">
                <a href="explore.php" class="btn btn-outline btn-sm">Reset</a>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Apply Filters</button>
            </div>
        </div>
    </form>

    <div id="exploreMapWrap" class="surface-card" style="display:none; padding:0.75rem; margin-bottom:1.5rem;">
        <div id="exploreMap" class="map-box" style="height:500px;"></div>
    </div>

    <div id="exploreListWrap">
        <?php if (empty($futsals)): ?>
            <div class="surface-card" style="text-align:center; padding:3rem;">
                <h3>No matching futsal venues found</h3>
                <p class="text-muted" style="margin:0.5rem 0 1rem;">Try widening your maximum distance, price filter, or clearing search terms.</p>
                <a href="explore.php" class="btn btn-primary">Show All Venues</a>
            </div>
        <?php else: ?>
            <div class="grid grid-3">
                <?php foreach ($futsals as $f): ?>
                    <article class="futsal-card">
                        <div class="futsal-thumb">
                            <img src="<?= e(get_futsal_cover($f)) ?>" alt="<?= e($f['name']) ?>" onerror="this.src='assets/images/fallback-futsal.jpg'">
                            <?php if ($f['distance_km'] !== null): ?>
                                <span class="thumb-badge-top"><i class="fa-solid fa-route"></i> <?= e((string)$f['distance_km']) ?> km away</span>
                            <?php else: ?>
                                <span class="thumb-badge-top"><?= e($f['surface_type']) ?></span>
                            <?php endif; ?>
                            <span class="thumb-badge-right"><?= (int)$f['court_count'] ?> Courts</span>
                        </div>
                        <div class="futsal-body">
                            <div class="futsal-title-row">
                                <h3 class="futsal-title"><a href="futsal_details.php?id=<?= (int)$f['id'] ?>"><?= e($f['name']) ?></a></h3>
                                <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$f['review_count'] > 0 ? number_format($f['avg_rating'], 1) : 'New' ?></span>
                            </div>
                            <div class="futsal-meta">
                                <span><i class="fa-solid fa-location-dot"></i> <?= e($f['area']) ?>, <?= e($f['city']) ?></span>
                                <a href="https://www.google.com/maps/dir/?api=1&destination=<?= e((string)$f['latitude']) ?>,<?= e((string)$f['longitude']) ?>" target="_blank">
                                    <i class="fa-solid fa-diamond-turn-right"></i> Navigate
                                </a>
                            </div>
                            <div class="chip-row">
                                <?php foreach (array_slice($f['facilities_list'], 0, 3) as $fac): ?>
                                    <span class="chip"><?= e($fac) ?></span>
                                <?php endforeach; ?>
                            </div>
                            <div class="futsal-footer">
                                <div class="price-tag"><strong>Rs. <?= number_format($f['min_price'], 0) ?></strong><span>–<?= number_format($f['max_price'], 0) ?>/hr</span></div>
                                <div style="display:flex; gap:0.35rem;">
                                    <?php if (current_role() === 'customer'): ?>
                                        <button type="button" class="btn btn-outline btn-sm" onclick="toggleFav(<?= (int)$f['id'] ?>, this)" title="Save Favorite">
                                            <i class="<?= in_array((int)$f['id'], $favIds, true) ? 'fa-solid text-danger' : 'fa-regular' ?> fa-heart"></i>
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-outline btn-sm" data-compare-id="<?= (int)$f['id'] ?>" onclick="toggleCompareFutsal(<?= (int)$f['id'] ?>, this)">Compare</button>
                                    <a href="futsal_details.php?id=<?= (int)$f['id'] ?>" class="btn btn-primary btn-sm">Details</a>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</main>

<!-- Floating Compare Bar -->
<div id="compareFloatingBar" style="display:none; position:fixed; left:1.25rem; bottom:1.25rem; z-index:1100; background:var(--surface); border:1px solid var(--primary); padding:0.75rem 1.1rem; border-radius:999px; box-shadow:var(--shadow-md); align-items:center; gap:0.85rem;">
    <span><strong id="compareCount">0</strong> venues selected</span>
    <a id="compareLink" href="compare.php" class="btn btn-primary btn-sm">Compare Now</a>
</div>

<script src="assets/js/location.js"></script>
<script src="assets/js/compare.js"></script>
<script>
const EXPLORE_VENUES = <?= json_encode(array_map(fn($f) => [
    'id' => (int)$f['id'],
    'name' => $f['name'],
    'area' => $f['area'],
    'city' => $f['city'],
    'lat' => (float)$f['latitude'],
    'lng' => (float)$f['longitude'],
    'min_price' => (float)$f['min_price'],
    'distance_km' => $f['distance_km'],
    'cover' => get_futsal_cover($f),
], $futsals)) ?>;

let exploreMapInstance = null;
let showingMap = false;

function toggleExploreView() {
    showingMap = !showingMap;
    document.getElementById('exploreMapWrap').style.display = showingMap ? 'block' : 'none';
    document.getElementById('exploreListWrap').style.display = showingMap ? 'none' : 'block';
    document.getElementById('toggleViewBtn').innerHTML = showingMap
        ? '<i class="fa-solid fa-list"></i> List View'
        : '<i class="fa-solid fa-map"></i> Map View';

    if (showingMap && !exploreMapInstance) {
        exploreMapInstance = L.map('exploreMap').setView([27.7172, 85.3240], 12);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(exploreMapInstance);
        const bounds = [];
        EXPLORE_VENUES.forEach(v => {
            const distTxt = v.distance_km !== null ? `<br><small>${v.distance_km} km away</small>` : '';
            const marker = L.marker([v.lat, v.lng]).addTo(exploreMapInstance);
            marker.bindPopup(`
                <div style="min-width:190px;">
                    <img src="${v.cover}" style="width:100%;height:85px;object-fit:cover;border-radius:6px;margin-bottom:5px;">
                    <strong>${v.name}</strong><br><small>${v.area}, ${v.city}</small>${distTxt}<br>
                    <strong style="color:#238B57;">From Rs. ${v.min_price}/hr</strong><br>
                    <a href="futsal_details.php?id=${v.id}">View Courts</a> &bull;
                    <a href="https://www.google.com/maps/dir/?api=1&destination=${v.lat},${v.lng}" target="_blank">Directions</a>
                </div>
            `);
            bounds.push([v.lat, v.lng]);
        });
        if (bounds.length) exploreMapInstance.fitBounds(bounds, { padding: [40, 40] });
    }
    if (showingMap && exploreMapInstance) {
        setTimeout(() => exploreMapInstance.invalidateSize(), 120);
    }
}

function useExploreGPS() {
    document.getElementById('exploreLocationStatus').textContent = 'Requesting GPS location...';
    requestBrowserLocation(
        loc => {
            document.getElementById('filterLat').value = loc.lat;
            document.getElementById('filterLng').value = loc.lng;
            document.querySelector('select[name="sort"]').value = 'nearest';
            document.getElementById('exploreFilterForm').submit();
        },
        err => {
            document.getElementById('exploreLocationStatus').textContent = err;
        }
    );
}

function setFallbackCoords(sel) {
    if (!sel.value) return;
    const [lat, lng] = sel.value.split(',');
    saveUserLocation(Number(lat), Number(lng), sel.options[sel.selectedIndex].text);
    document.getElementById('filterLat').value = lat;
    document.getElementById('filterLng').value = lng;
    document.querySelector('select[name="sort"]').value = 'nearest';
    document.getElementById('exploreFilterForm').submit();
}

async function toggleFav(futsalId, btn) {
    const res = await fetch('api/favorites.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({ futsal_id: futsalId })
    });
    const data = await res.json();
    if (data.ok) {
        const icon = btn.querySelector('i');
        icon.className = data.favorited ? 'fa-solid fa-heart text-danger' : 'fa-regular fa-heart';
    }
}
</script>
<?php render_footer(); ?>
