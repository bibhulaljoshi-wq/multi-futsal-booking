<?php
/**
 * Shared Responsive Layout Components (Head, Navbar, Flash Banner, Footer, AI Assistant Widget)
 */

function render_head(string $title, string $prefix = '', bool $withLeaflet = false, bool $withCharts = false): void
{
    $csrf = e(csrf_token());
    $cssVer = @filemtime(dirname(__DIR__) . '/css/style.css') ?: time();
    echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{$csrf}">
    <title>{$title} | FutsalPro</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="{$prefix}css/style.css?v={$cssVer}">
HTML;
    if ($withLeaflet) {
        echo <<<HTML
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
HTML;
    }
    if ($withCharts) {
        echo <<<HTML
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
HTML;
    }
    echo "\n</head>\n<body>\n";
}

function render_navbar(string $active = 'home', string $prefix = ''): void
{
    $role = current_role();
    $loggedIn = is_logged_in();
    $userName = e($_SESSION['name'] ?? 'Account');

    $navItems = [];
    if ($role === 'super_admin') {
        $navItems = [
            ['id' => 'admin_dash', 'href' => $prefix . 'admin/index.php', 'label' => 'Overview', 'icon' => 'fa-chart-line'],
            ['id' => 'admin_futsals', 'href' => $prefix . 'admin/manage_futsals.php', 'label' => 'Futsals', 'icon' => 'fa-futbol'],
            ['id' => 'admin_owners', 'href' => $prefix . 'admin/manage_owners.php', 'label' => 'Owners', 'icon' => 'fa-user-tie'],
            ['id' => 'admin_users', 'href' => $prefix . 'admin/manage_users.php', 'label' => 'Customers', 'icon' => 'fa-users'],
            ['id' => 'admin_courts', 'href' => $prefix . 'admin/manage_courts.php', 'label' => 'Courts', 'icon' => 'fa-table-cells'],
            ['id' => 'admin_bookings', 'href' => $prefix . 'admin/manage_bookings.php', 'label' => 'Bookings', 'icon' => 'fa-calendar-check'],
            ['id' => 'admin_analytics', 'href' => $prefix . 'admin/analytics.php', 'label' => 'ML & Reports', 'icon' => 'fa-brain'],
            ['id' => 'admin_coupons', 'href' => $prefix . 'admin/manage_coupons.php', 'label' => 'Coupons', 'icon' => 'fa-ticket'],
            ['id' => 'admin_posts', 'href' => $prefix . 'admin/manage_posts.php', 'label' => 'News', 'icon' => 'fa-newspaper'],
            ['id' => 'admin_settings', 'href' => $prefix . 'admin/settings.php', 'label' => 'Settings', 'icon' => 'fa-sliders'],
        ];
    } elseif ($role === 'owner') {
        $navItems = [
            ['id' => 'owner_dash', 'href' => $prefix . 'owner/index.php', 'label' => 'Dashboard', 'icon' => 'fa-gauge'],
            ['id' => 'owner_futsals', 'href' => $prefix . 'owner/manage_futsals.php', 'label' => 'My Futsals', 'icon' => 'fa-building'],
            ['id' => 'owner_courts', 'href' => $prefix . 'owner/manage_courts.php', 'label' => 'Courts', 'icon' => 'fa-table-cells'],
            ['id' => 'owner_schedules', 'href' => $prefix . 'owner/manage_schedules.php', 'label' => 'Schedules', 'icon' => 'fa-clock'],
            ['id' => 'owner_bookings', 'href' => $prefix . 'owner/manage_bookings.php', 'label' => 'Bookings', 'icon' => 'fa-calendar-check'],
            ['id' => 'owner_reviews', 'href' => $prefix . 'owner/reviews.php', 'label' => 'Reviews', 'icon' => 'fa-star'],
            ['id' => 'owner_analytics', 'href' => $prefix . 'owner/analytics.php', 'label' => 'AI Analytics', 'icon' => 'fa-brain'],
        ];
    } else {
        $navItems = [
            ['id' => 'home', 'href' => $prefix . 'index.php', 'label' => 'Home', 'icon' => 'fa-house'],
            ['id' => 'explore', 'href' => $prefix . 'explore.php', 'label' => 'Explore Futsals', 'icon' => 'fa-compass'],
            ['id' => 'compare', 'href' => $prefix . 'compare.php', 'label' => 'Compare', 'icon' => 'fa-scale-balanced'],
            ['id' => 'book', 'href' => $prefix . 'book.php', 'label' => 'Book Court', 'icon' => 'fa-calendar-plus'],
            ['id' => 'assistant', 'href' => $prefix . 'assistant.php', 'label' => 'AI Assistant', 'icon' => 'fa-robot'],
            ['id' => 'news', 'href' => $prefix . 'news.php', 'label' => 'News', 'icon' => 'fa-newspaper'],
            ['id' => 'about', 'href' => $prefix . 'about.php', 'label' => 'About', 'icon' => 'fa-circle-info'],
        ];
        if ($loggedIn) {
            array_splice($navItems, 3, 0, [[
                'id' => 'dashboard',
                'href' => $prefix . 'dashboard.php',
                'label' => 'Dashboard',
                'icon' => 'fa-table-columns',
            ]]);
        }
    }

    $homeHref = $role ? role_home_url($role, $prefix) : ($prefix . 'index.php');
    $brandTag = match ($role) {
        'super_admin' => 'SuperAdmin',
        'owner'       => 'Owner',
        default       => 'Pro',
    };
    $headerClass = 'site-header' . ($role === 'super_admin' ? ' nav-admin' : '');
    ?>
    <header class="<?= $headerClass ?>" id="siteHeader">
        <div class="container nav-inner">
            <a href="<?= e($homeHref) ?>" class="brand-logo">
                <span class="brand-badge"><i class="fa-solid fa-futbol"></i></span>
                <span>Futsal<strong><?= $brandTag ?></strong></span>
            </a>

            <button type="button" class="nav-toggle" id="navToggleBtn" aria-label="Toggle navigation" aria-expanded="false" aria-controls="mainNavMenu">
                <i class="fa-solid fa-bars"></i>
            </button>

            <nav class="nav-menu" id="mainNavMenu">
                <div class="nav-links-group">
                    <?php foreach ($navItems as $item): ?>
                        <a href="<?= e($item['href']) ?>" class="nav-item <?= $active === $item['id'] ? 'active' : '' ?>">
                            <i class="fa-solid <?= e($item['icon']) ?>"></i>
                            <span><?= e($item['label']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div class="nav-actions">
                    <?php if ($loggedIn): ?>
                        <?php if ($role === 'customer'): ?>
                            <a href="<?= e($prefix) ?>profile.php" class="user-pill">
                                <i class="fa-solid fa-circle-user"></i>
                                <span><?= $userName ?></span>
                            </a>
                        <?php else: ?>
                            <span class="user-pill">
                                <i class="fa-solid fa-shield-halved"></i>
                                <span><?= $userName ?></span>
                            </span>
                        <?php endif; ?>
                        <a href="<?= e($prefix) ?>logout.php" class="btn btn-outline btn-sm">Logout</a>
                    <?php else: ?>
                        <a href="<?= e($prefix) ?>login.php" class="btn btn-outline btn-sm">Log In</a>
                        <a href="<?= e($prefix) ?>register.php" class="btn btn-primary btn-sm">Sign Up</a>
                    <?php endif; ?>
                </div>
            </nav>
        </div>
    </header>
    <script>
    (function () {
        const header = document.getElementById('siteHeader');
        const toggleBtn = document.getElementById('navToggleBtn');
        const menu = document.getElementById('mainNavMenu');
        if (toggleBtn && menu) {
            const setOpen = (open) => {
                menu.classList.toggle('open', open);
                toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                const icon = toggleBtn.querySelector('i');
                if (icon) icon.className = open ? 'fa-solid fa-xmark' : 'fa-solid fa-bars';
            };
            toggleBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                setOpen(!menu.classList.contains('open'));
            });
            document.addEventListener('click', (e) => {
                if (menu.classList.contains('open') && !menu.contains(e.target) && !toggleBtn.contains(e.target)) {
                    setOpen(false);
                }
            });
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && menu.classList.contains('open')) setOpen(false);
            });
        }
        if (header) {
            window.addEventListener('scroll', () => {
                header.classList.toggle('scrolled', window.scrollY > 8);
            }, { passive: true });
        }
    })();
    </script>
    <?php
}

function render_flash_messages(): void
{
    if (!empty($_SESSION['flash_success'])) {
        echo '<div class="alert alert-success"><i class="fa-solid fa-circle-check"></i><span>' . e($_SESSION['flash_success']) . '</span></div>';
        unset($_SESSION['flash_success']);
    }
    if (!empty($_SESSION['flash_error'])) {
        echo '<div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span>' . e($_SESSION['flash_error']) . '</span></div>';
        unset($_SESSION['flash_error']);
    }
}

function render_footer(string $prefix = ''): void
{
    $role = current_role();
    $showChatWidget = ($role === null || $role === 'customer');
    $year = date('Y');
    ?>
    <footer class="site-footer">
        <div class="container footer-grid">
            <div>
                <div class="brand-logo" style="margin-bottom: 0.75rem;">
                    <span class="brand-badge"><i class="fa-solid fa-futbol"></i></span>
                    <span>Futsal<strong>Pro</strong></span>
                </div>
                <p class="text-muted">Discover, compare, and book verified futsal courts across multiple venues with live FCFS slot protection, smart recommendations, and AI assistance.</p>
            </div>
            <div>
                <h4>Platform</h4>
                <ul class="footer-links">
                    <li><a href="<?= e($prefix) ?>explore.php">Explore Futsals</a></li>
                    <li><a href="<?= e($prefix) ?>compare.php">Compare Venues</a></li>
                    <li><a href="<?= e($prefix) ?>book.php">Book a Court</a></li>
                    <li><a href="<?= e($prefix) ?>assistant.php">AI Futsal Assistant</a></li>
                </ul>
            </div>
            <div>
                <h4>Partners & Info</h4>
                <ul class="footer-links">
                    <li><a href="<?= e($prefix) ?>register.php?role=owner">Register Your Futsal</a></li>
                    <li><a href="<?= e($prefix) ?>about.php">About Platform</a></li>
                    <li><a href="<?= e($prefix) ?>news.php">News & Tournaments</a></li>
                </ul>
            </div>
            <div>
                <h4>Contact & Support</h4>
                <ul class="footer-links">
                    <li><i class="fa-solid fa-phone"></i> +977-9840404524</li>
                    <li><i class="fa-solid fa-envelope"></i> bibhulaljoshi@gmail.com</li>
                    <li><i class="fa-solid fa-location-dot"></i> Kathmandu Valley, Nepal</li>
                </ul>
            </div>
        </div>
        <div class="container footer-bottom">
            <span>&copy; <?= $year ?> FutsalPro Multi-Futsal Booking Platform. All rights reserved.</span>
            <span>FCFS Concurrency Protected &bull; AI Powered</span>
        </div>
    </footer>

    <?php if ($showChatWidget): ?>
    <div id="aiChatLauncher" class="chat-launcher">
        <button type="button" class="chat-fab" onclick="toggleChatWidget()" title="Ask AI Futsal Assistant">
            <i class="fa-solid fa-robot"></i>
            <span>AI Futsal Help</span>
        </button>
        <div id="aiChatDrawer" class="chat-drawer">
            <div class="chat-drawer-header">
                <div>
                    <strong><i class="fa-solid fa-robot"></i> FutsalPro AI Assistant</strong>
                    <small>Live DB Availability &amp; Recommendations</small>
                </div>
                <div class="chat-drawer-actions">
                    <a href="<?= e($prefix) ?>assistant.php" title="Full Screen" class="chat-drawer-iconbtn"><i class="fa-solid fa-up-right-and-down-left-from-center"></i></a>
                    <button type="button" onclick="toggleChatWidget()" aria-label="Close AI assistant" class="chat-drawer-iconbtn"><i class="fa-solid fa-xmark"></i></button>
                </div>
            </div>
            <div id="widgetChatMessages" class="chat-drawer-body">
                <div class="chat-msg bot">
                    Hi! Ask me to find nearby futsals, compare prices, check available courts, or guide your booking.
                </div>
            </div>
            <div class="chat-drawer-quick">
                <button type="button" onclick="sendWidgetPrompt('Find futsals in Kathmandu')">Kathmandu futsals</button>
                <button type="button" onclick="sendWidgetPrompt('Show cheapest futsal')">Cheapest futsal</button>
                <button type="button" onclick="sendWidgetPrompt('Explain cancellation policy')">Policy</button>
            </div>
            <form class="chat-drawer-form" onsubmit="submitWidgetChat(event)">
                <input type="text" id="widgetChatInput" placeholder="Ask about courts, prices, slots..." autocomplete="off">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i></button>
            </form>
        </div>
    </div>
    <script>
    const CHAT_API_URL = <?= json_encode($prefix . 'api/chatbot.php') ?>;
    const CSRF_TOKEN = document.querySelector('meta[name="csrf-token"]')?.content || '';

    function toggleChatWidget() {
        const d = document.getElementById('aiChatDrawer');
        if (d) d.classList.toggle('is-open');
    }
    function appendWidgetMsg(text, who) {
        const box = document.getElementById('widgetChatMessages');
        const div = document.createElement('div');
        div.className = 'chat-msg ' + who;
        div.textContent = text;
        box.appendChild(div);
        box.scrollTop = box.scrollHeight;
    }
    async function sendWidgetPrompt(text) {
        document.getElementById('widgetChatInput').value = text;
        await submitWidgetChat(new Event('submit'));
    }
    async function submitWidgetChat(e) {
        e.preventDefault();
        const input = document.getElementById('widgetChatInput');
        const msg = input.value.trim();
        if (!msg) return;
        appendWidgetMsg(msg, 'user');
        input.value = '';
        try {
            const payload = { message: msg };
            if (window.USER_COORDS) {
                payload.lat = window.USER_COORDS.lat;
                payload.lng = window.USER_COORDS.lng;
            }
            const res = await fetch(CHAT_API_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            appendWidgetMsg(data.reply || data.error || 'Could not reach assistant.', 'bot');
        } catch (err) {
            appendWidgetMsg('Unable to reach AI assistant right now.', 'bot');
        }
    }
    </script>
    <?php endif; ?>
</body>
</html>
    <?php
}
