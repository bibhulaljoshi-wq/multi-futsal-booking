/**
 * Multi-Futsal Side-by-Side Comparison Helper (max 4 venues)
 */
function getCompareIds() {
    try {
        const list = JSON.parse(localStorage.getItem('futsalpro_compare_ids') || '[]');
        return Array.isArray(list) ? list.map(Number).filter(Boolean) : [];
    } catch (e) {
        return [];
    }
}

function toggleCompareFutsal(futsalId, btnEl) {
    futsalId = Number(futsalId);
    let ids = getCompareIds();
    if (ids.includes(futsalId)) {
        ids = ids.filter(id => id !== futsalId);
    } else {
        if (ids.length >= 4) {
            alert('You can compare up to 4 futsals at once.');
            return;
        }
        ids.push(futsalId);
    }
    localStorage.setItem('futsalpro_compare_ids', JSON.stringify(ids));
    updateCompareButtons();
}

function updateCompareButtons() {
    const ids = getCompareIds();
    document.querySelectorAll('[data-compare-id]').forEach(btn => {
        const fid = Number(btn.getAttribute('data-compare-id'));
        if (ids.includes(fid)) {
            btn.classList.add('btn-primary');
            btn.classList.remove('btn-outline');
            btn.innerHTML = '<i class="fa-solid fa-check"></i> Comparing';
        } else {
            btn.classList.remove('btn-primary');
            btn.classList.add('btn-outline');
            btn.innerHTML = '<i class="fa-solid fa-scale-balanced"></i> Compare';
        }
    });
    const bar = document.getElementById('compareFloatingBar');
    if (bar) {
        bar.style.display = ids.length > 0 ? 'flex' : 'none';
        const cnt = document.getElementById('compareCount');
        if (cnt) cnt.textContent = ids.length;
        const link = document.getElementById('compareLink');
        if (link) link.href = 'compare.php?ids=' + ids.join(',');
    }
}

document.addEventListener('DOMContentLoaded', updateCompareButtons);
