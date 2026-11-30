<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

render_head('AI Futsal Assistant');
render_navbar('assistant');
?>
<main class="container" style="max-width:960px; padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>AI Futsal Assistant</h1>
            <p class="text-muted">Connected directly to live database availability, pricing, Haversine distances, and FCFS booking confirmation.</p>
        </div>
        <a href="explore.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-compass"></i> Explore Venues</a>
    </div>

    <div class="surface-card" style="padding:0; overflow:hidden;">
        <div style="padding:1rem 1.25rem; background:var(--secondary); border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
            <div>
                <strong><i class="fa-solid fa-robot" style="color:var(--primary);"></i> FutsalPro Smart Assistant</strong>
                <div class="text-muted" style="font-size:0.82rem;">Real database facts only &bull; Asks confirmation before locking any slot</div>
            </div>
            <button type="button" class="btn btn-outline btn-sm" onclick="shareChatLocation()"><i class="fa-solid fa-location-crosshairs"></i> Share Location</button>
        </div>

        <div id="fullChatBox" style="height:430px; overflow-y:auto; padding:1.25rem; display:flex; flex-direction:column; gap:0.85rem; background:var(--background);">
            <div class="chat-msg bot">
                Hello! I can help you find nearby futsals, compare prices, check open courts for specific dates/hours, explain cancellation policies, or guide your booking. Try one of the quick questions below!
            </div>
        </div>

        <div style="padding:0.75rem 1.25rem; border-top:1px solid var(--border); display:flex; flex-wrap:wrap; gap:0.5rem; background:var(--surface);">
            <button type="button" class="chip chip-primary" style="cursor:pointer;" onclick="askFullChat('Find me a futsal near Kathmandu for Saturday evening')">Futsal near Kathmandu for Saturday evening</button>
            <button type="button" class="chip chip-primary" style="cursor:pointer;" onclick="askFullChat('Show me the cheapest futsal available today')">Show cheapest futsal</button>
            <button type="button" class="chip chip-primary" style="cursor:pointer;" onclick="askFullChat('Recommend the best futsal for me')">Recommend best futsal</button>
            <button type="button" class="chip chip-primary" style="cursor:pointer;" onclick="askFullChat('Book a futsal in Lalitpur tomorrow evening')">Book slot tomorrow evening</button>
            <button type="button" class="chip chip-primary" style="cursor:pointer;" onclick="askFullChat('Explain cancellation policy and loyalty points')">Cancellation &amp; Loyalty FAQ</button>
        </div>

        <form onsubmit="submitFullChat(event)" style="display:flex; gap:0.75rem; padding:1rem 1.25rem; border-top:1px solid var(--border); background:var(--surface);">
            <input type="text" id="fullChatInput" class="form-control" placeholder="Ask e.g. 'Find me a futsal near Kathmandu for Saturday evening'..." autocomplete="off">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send</button>
        </form>
    </div>
</main>

<script src="assets/js/location.js"></script>
<script>
const fullBox = document.getElementById('fullChatBox');

function addFullMessage(text, who, actions = []) {
    const wrap = document.createElement('div');
    wrap.className = 'chat-msg ' + who;
    wrap.textContent = text;
    if (actions && actions.length) {
        const actRow = document.createElement('div');
        actRow.style.cssText = 'display:flex; flex-wrap:wrap; gap:0.4rem; margin-top:0.6rem;';
        actions.forEach(a => {
            if (a.type === 'confirm_booking') {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn btn-primary btn-sm';
                b.textContent = a.label;
                b.onclick = () => confirmChatBooking();
                actRow.appendChild(b);
            } else if (a.url) {
                const lnk = document.createElement('a');
                lnk.href = a.url;
                lnk.className = 'btn btn-secondary btn-sm';
                lnk.textContent = a.label;
                actRow.appendChild(lnk);
            }
        });
        wrap.appendChild(actRow);
    }
    fullBox.appendChild(wrap);
    fullBox.scrollTop = fullBox.scrollHeight;
}

async function askFullChat(promptText) {
    document.getElementById('fullChatInput').value = promptText;
    await submitFullChat(new Event('submit'));
}

async function confirmChatBooking() {
    addFullMessage('Confirm & Lock Slot', 'user');
    const res = await fetch('api/chatbot.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify({ message: 'confirm', confirm_booking: true })
    });
    const data = await res.json();
    addFullMessage(data.reply || data.error, 'bot', data.actions || []);
}

async function submitFullChat(e) {
    e.preventDefault();
    const inp = document.getElementById('fullChatInput');
    const msg = inp.value.trim();
    if (!msg) return;
    addFullMessage(msg, 'user');
    inp.value = '';

    const payload = { message: msg };
    if (window.USER_COORDS) {
        payload.lat = window.USER_COORDS.lat;
        payload.lng = window.USER_COORDS.lng;
    }
    const res = await fetch('api/chatbot.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    addFullMessage(data.reply || data.error || 'Error contacting assistant.', 'bot', data.actions || []);
}

function shareChatLocation() {
    requestBrowserLocation(
        loc => addFullMessage(`Location shared (${loc.lat.toFixed(4)}, ${loc.lng.toFixed(4)}). Ask me for nearby futsals now!`, 'bot'),
        err => addFullMessage(err, 'bot')
    );
}
</script>
<?php render_footer(); ?>
