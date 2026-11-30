/**
 * Browser Geolocation & Client-Side Haversine Helpers
 */
window.USER_COORDS = null;

function haversineKm(lat1, lon1, lat2, lon2) {
    const R = 6371;
    const toRad = d => (d * Math.PI) / 180;
    const dLat = toRad(lat2 - lat1);
    const dLon = toRad(lon2 - lon1);
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLon / 2) ** 2;
    return Math.round(R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)) * 100) / 100;
}

function getSavedLocation() {
    try {
        const raw = localStorage.getItem('futsalpro_user_location');
        if (raw) {
            const parsed = JSON.parse(raw);
            if (typeof parsed.lat === 'number' && typeof parsed.lng === 'number') {
                window.USER_COORDS = parsed;
                return parsed;
            }
        }
    } catch (e) {}
    return null;
}

function saveUserLocation(lat, lng, label) {
    const loc = { lat: Number(lat), lng: Number(lng), label: label || 'Current Location' };
    window.USER_COORDS = loc;
    try {
        localStorage.setItem('futsalpro_user_location', JSON.stringify(loc));
    } catch (e) {}
    return loc;
}

function requestBrowserLocation(onSuccess, onError) {
    if (!navigator.geolocation) {
        if (onError) onError('Geolocation is not supported by your browser. Please select a fallback area.');
        return;
    }
    navigator.geolocation.getCurrentPosition(
        pos => {
            const loc = saveUserLocation(pos.coords.latitude, pos.coords.longitude, 'Your GPS Location');
            if (onSuccess) onSuccess(loc);
        },
        err => {
            if (onError) {
                onError('Location permission denied or unavailable. Choose an area from the fallback selector.');
            }
        },
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 300000 }
    );
}

getSavedLocation();
