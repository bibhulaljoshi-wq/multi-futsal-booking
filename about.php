<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

render_head('About FutsalPro');
render_navbar('about');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>About FutsalPro Multi-Futsal Platform</h1>
            <p class="text-muted">Connecting players with verified indoor and turf futsal courts across Nepal.</p>
        </div>
        <a href="explore.php" class="btn btn-primary btn-sm">Explore Futsals</a>
    </div>

    <div class="grid grid-2" style="align-items:center; gap:2rem; margin-bottom:2rem;">
        <div>
            <img src="assets/images/futsals/hybrid-complex.jpg" alt="Indoor hybrid turf futsal arena with spectator stand" class="gallery-img" style="aspect-ratio:16/10; border-radius:var(--radius-lg);" onerror="this.src='assets/images/fallback-futsal.jpg'">
        </div>
        <div class="surface-card">
            <h2 style="margin-bottom:0.75rem;">From Single Venue to Multi-Futsal Network</h2>
            <p class="text-muted" style="margin-bottom:1rem;">Built originally for local 5v5 indoor matches, FutsalPro has expanded into an intelligent multi-venue booking platform where futsal businesses register multiple courts, set custom pricing and schedules, and players discover the best courts nearby.</p>
            <ul style="padding-left:1.25rem; display:flex; flex-direction:column; gap:0.5rem;" class="text-muted">
                <li><strong>Haversine Distance Discovery:</strong> Locate closest futsals accurately from GPS or area selection.</li>
                <li><strong>Content-Based Recommendations:</strong> Match venues by distance, ratings, budget, surface, and open slots.</li>
                <li><strong>FCFS Slot Protection:</strong> Transactional MySQL locks prevent overlapping double bookings.</li>
                <li><strong>Python ML Insights:</strong> Random Forest demand forecasting and K-Means customer segmentation for owners.</li>
            </ul>
        </div>
    </div>
</main>
<?php render_footer(); ?>
