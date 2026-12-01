/**
 * Browser Geolocation, Client-Side Haversine Helpers, & Route Geometry Loader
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

/**
 * Fetches shortest road route via OSRM GeoJSON API, with automatic Haversine straight-line fallback.
 */
async function fetchShortestRoute(fromLat, fromLng, toLat, toLng, signal = null) {
    const directKm = haversineKm(fromLat, fromLng, toLat, toLng);
    const fallback = {
        coords: [[fromLat, fromLng], [toLat, toLng]],
        distanceKm: directKm,
        durationMin: null,
        mode: 'direct'
    };

    try {
        const url = `https://router.project-osrm.org/route/v1/driving/${fromLng},${fromLat};${toLng},${toLat}?overview=full&geometries=geojson`;
        const timerCtrl = new AbortController();
        const tid = setTimeout(() => timerCtrl.abort(), 3500);
        if (signal) {
            signal.addEventListener('abort', () => timerCtrl.abort(), { once: true });
        }
        const res = await fetch(url, { signal: timerCtrl.signal });
        clearTimeout(tid);
        if (!res.ok) return fallback;

        const data = await res.json();
        const route = data.routes && data.routes[0];
        if (!route || !route.geometry || !Array.isArray(route.geometry.coordinates) || !route.geometry.coordinates.length) {
            return fallback;
        }
        const latLngCoords = route.geometry.coordinates.map(pt => [pt[1], pt[0]]);
        return {
            coords: latLngCoords,
            distanceKm: Math.round((route.distance / 1000) * 100) / 100,
            durationMin: Math.max(1, Math.round(route.duration / 60)),
            mode: 'road'
        };
    } catch (e) {
        return fallback;
    }
}

getSavedLocation();
