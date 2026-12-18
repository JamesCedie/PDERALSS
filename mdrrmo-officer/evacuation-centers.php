<?php
require_once '../includes/access.php'; require_page_access();
require_once '../includes/md.php';
db_ensure_disaster_event_status();
db_ensure_evac_center_status_table();

$eventId = (int) ($_GET['event_id'] ?? 0);
$event   = md_find_event($eventId);

// Add Evacuation Center (MDRRMO Officer). A center is not tied to one disaster event: it stays available for future events.
$addErr = null;
$old    = ['barangay_id' => '', 'center_name' => '', 'capacity' => '', 'latitude' => '', 'longitude' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_center'])) {
    foreach ($old as $k => $_) $old[$k] = trim((string) ($_POST[$k] ?? ''));
    $bid   = (int) $old['barangay_id'];
    $cname = trim((string) preg_replace('/\s+/', ' ', $old['center_name']));
    $cap   = $old['capacity'] === '' ? '0' : $old['capacity'];
    $lat   = $old['latitude'];
    $lng   = $old['longitude'];
    if (!md_csrf_valid()) {
        $addErr = 'Your session expired. Please reload the page and try again.';
    } elseif (brgy_name($bid) === '') {
        $addErr = 'Please choose a barangay.';
    } elseif (mb_strlen($cname) < 3 || mb_strlen($cname) > 100) {
        $addErr = 'The center name must be 3 to 100 characters.';
    } elseif (!ctype_digit($cap) || (int) $cap > 100000) {
        $addErr = 'Capacity must be a whole number.';
    } elseif (!is_numeric($lat) || !is_numeric($lng)) {
        $addErr = 'Click the map to set the location of the center.';
    } elseif ((float) $lat < 4 || (float) $lat > 22 || (float) $lng < 116 || (float) $lng > 128) {
        $addErr = 'The location must be inside the Philippines.';
    } elseif (db_query('SELECT 1 FROM evacuation_centers WHERE barangay_id = ? AND lower(center_name) = lower(?)', [$bid, $cname])->fetchColumn()) {
        $addErr = 'That barangay already has an evacuation center with this name.';
    } else {
        try {
            db_insert('evacuation_centers', [
                'barangay_id' => $bid,
                'center_name' => $cname,
                'capacity'    => (int) $cap,
                'latitude'    => (float) $lat,
                'longitude'   => (float) $lng,
            ]);
            $_SESSION['flash_success'] = 'Evacuation center added.';
            header('Location: evacuation-centers.php' . ($eventId ? '?event_id=' . $eventId : ''));
            exit;
        } catch (PDOException $e) {
            error_log('add evacuation center: ' . $e->getMessage());
            $addErr = 'Could not save the evacuation center. Please try again.';
        }
    }
}

// MDRRMO is not barangay-scoped: every barangay that reported evacuees for this event is combined.
// Note: evacuation_evacuees.people_count stores the number of people in that household
// (the Social Worker page sums it as "Total People"), so the same convention is used here.
$perBarangay = [];
if ($event) {
    $rows = db_query(
        'SELECT b.name AS barangay, COUNT(DISTINCT COALESCE(x.household_id, -x.evacuee_id)) AS households, COALESCE(SUM(x.people_count), 0) AS people,
                COALESCE(SUM(CASE WHEN x.time_out IS NULL THEN x.people_count ELSE 0 END), 0) AS current_people
         FROM evacuation_evacuees x
         JOIN evacuation_centers c ON c.center_id = x.center_id
         JOIN barangays b ON b.barangay_id = c.barangay_id
         WHERE x.event_id = ? GROUP BY b.name',
        [$eventId]
    )->fetchAll();
    foreach ($rows as $r) {
        $perBarangay[$r['barangay']] = ['households' => (int) $r['households'], 'people' => (int) $r['people'], 'current' => (int) $r['current_people']];
    }
}
// Per-center numbers (a barangay can have more than one evacuation center).
$perCenter = [];
if ($event) {
    foreach (db_query(
        'SELECT x.center_id, COUNT(DISTINCT COALESCE(x.household_id, -x.evacuee_id)) AS households, COALESCE(SUM(x.people_count), 0) AS people,
                COALESCE(SUM(CASE WHEN x.time_out IS NULL THEN x.people_count ELSE 0 END), 0) AS current_people
         FROM evacuation_evacuees x WHERE x.event_id = ? GROUP BY x.center_id',
        [$eventId]
    )->fetchAll() as $r) {
        $perCenter[(int) $r['center_id']] = ['households' => (int) $r['households'], 'people' => (int) $r['people'], 'current' => (int) $r['current_people']];
    }
}
// Availability chosen by each Social Worker (Occupancy Status dropdown), per center; falls back to Available.
$storedStatus = [];
if ($event) {
    foreach (db_query('SELECT center_id, status FROM evacuation_center_status WHERE event_id = ?', [$eventId])->fetchAll() as $r) {
        $storedStatus[(int) $r['center_id']] = $r['status'];
    }
}
// Centers shown for this event: every active center. For a finished event, a center opened after the event date is
// left out (unless it already took evacuees), so past events do not suddenly list new centers.
// A center with no coordinates of its own uses its barangay's.
$eventDate     = ($event && preg_match('/^\d{4}-\d{2}-\d{2}/', (string) ($event['date'] ?? ''))) ? substr((string) $event['date'], 0, 10) : today_ph();
$eventIsActive = $event && ($event['status'] ?? 'Active') === 'Active';
$centerRows    = [];
if ($event) {
    $centerRows = db_query(
        'SELECT c.center_id, c.barangay_id, b.name AS barangay, c.center_name,
                COALESCE(c.latitude,  b.latitude)  AS lat,
                COALESCE(c.longitude, b.longitude) AS lng
         FROM evacuation_centers c JOIN barangays b ON b.barangay_id = c.barangay_id
         WHERE (c.is_active' . ($eventIsActive ? '' : ' AND c.created_at::date <= CAST(? AS date)') . '
                OR c.center_id IN (SELECT center_id FROM evacuation_evacuees WHERE event_id = ?))
         ORDER BY b.name, c.center_name, c.center_id',
        $eventIsActive ? [$eventId] : [$eventDate, $eventId]
    )->fetchAll();
}
$centersPerBrgy = array_count_values(array_column($centerRows, 'barangay'));
$names = md_barangay_names(array_keys($perBarangay));

// Records page: one center (center_id) or, from older links, a whole barangay (barangay).
$selectedCenter = null;
$wantCenter     = (int) ($_GET['center_id'] ?? 0);
foreach ($centerRows as $cr) { if ((int) $cr['center_id'] === $wantCenter) $selectedCenter = $cr; }
$selected = $selectedCenter ? $selectedCenter['barangay'] : ($_GET['barangay'] ?? '');
$selected = ($event && in_array($selected, $names, true)) ? $selected : null;
if ($selected === null) $selectedCenter = null;

require '../includes/layout.php';
if ($selected !== null) {
    page_start('Evacuation Center Records', null, ['evacuation-centers.php?event_id=' . $eventId, 'Evacuation Center Monitoring']);
} else {
    page_start('Evacuation Center Monitoring', null, ['disasters.php', 'Disaster Events']);
}
?>

<div class="md-page">
<?php if (isset($_SESSION['flash_success'])): ?><div class="alert alert-success mb"><?= md_h($_SESSION['flash_success']) ?></div><?php unset($_SESSION['flash_success']); endif; ?>
<?php if (!$event): ?>
    <div class="card empty">Select a disaster event from Disaster Events to view its evacuation center monitoring.</div>

<?php elseif ($selected === null): ?>
    <?php
        $totalPeople = array_sum(array_column($perBarangay, 'people'));
        $totalHH     = array_sum(array_column($perBarangay, 'households'));
        $reporting   = count($perBarangay);
        $max         = max(1, $perBarangay ? max(array_column($perBarangay, 'people')) : 1);

        // Oton boundary for the map mask (run oton_map_setup.sql to create/fill the table).
        $boundaryRings = [];
        try {
            $bRow = db_query('SELECT geojson FROM public.municipality_boundary WHERE id = 1')->fetch();
            $bGeo = $bRow ? json_decode(is_string($bRow['geojson']) ? $bRow['geojson'] : json_encode($bRow['geojson']), true) : null;
            if ($bGeo && ($bGeo['type'] ?? '') === 'Polygon') {
                $boundaryRings[] = array_map(fn($c) => [(float) $c[1], (float) $c[0]], $bGeo['coordinates'][0]);
            }
        } catch (Throwable $e) { /* table not created yet: map shows without a boundary */ }

        // One pin per evacuation center. Barangays with no center yet are listed but not pinned.
        $centers = [];
        $hasCenter = [];
        foreach ($centerRows as $cr) {
            $cid = (int) $cr['center_id'];
            $pc  = $perCenter[$cid] ?? ['households' => 0, 'people' => 0, 'current' => 0];
            $hasCenter[$cr['barangay']] = true;
            $centers[] = [
                'barangay'   => $cr['barangay'],
                'label'      => ($centersPerBrgy[$cr['barangay']] ?? 1) > 1 ? $cr['center_name'] : $cr['barangay'],
                'name'       => $cr['center_name'],
                'people'     => $pc['people'],
                'households' => $pc['households'],
                'current'    => $pc['current'],
                'status'     => $storedStatus[$cid] ?? 'Available',
                'lat'        => isset($cr['lat']) ? (float) $cr['lat'] : null,
                'lng'        => isset($cr['lng']) ? (float) $cr['lng'] : null,
                'url'        => 'evacuation-centers.php?event_id=' . $eventId . '&center_id=' . $cid,
            ];
        }
        foreach ($names as $n) {
            if (isset($hasCenter[$n])) continue;
            $centers[] = [
                'barangay'   => $n,
                'label'      => $n,
                'name'       => md_short_barangay($n) . ' Evacuation Center',
                'people'     => $perBarangay[$n]['people'] ?? 0,
                'households' => $perBarangay[$n]['households'] ?? 0,
                'current'    => $perBarangay[$n]['current'] ?? 0,
                'status'     => 'Available',
                'lat'        => null,
                'lng'        => null,
                'url'        => 'evacuation-centers.php?event_id=' . $eventId . '&barangay=' . urlencode($n),
            ];
        }
        $brgyPos = [];
        foreach (brgy_all() as $bg) {
            if ($bg['latitude'] !== null && $bg['longitude'] !== null) $brgyPos[(int) $bg['barangay_id']] = [(float) $bg['latitude'], (float) $bg['longitude']];
        }
        $first = 0;
        foreach ($centers as $i => $c) { if ($c['people'] > 0) { $first = $i; break; } }
    ?>
    <div class="sw-event-label">Event:<strong><?= md_h($event['event_name']) ?></strong></div>

    <div class="sw-casualty-title">Evacuation Count Breakdown</div>
    <div class="grid g3 md-stats">
        <?php foreach ([[$totalPeople, 'Total Evacuees'], [$totalHH, 'Evacuated Households'], [$reporting, 'Affected Barangays Reporting']] as $s): ?>
            <div class="card sw-summary-card">
                <div class="stat-label"><?= md_h($s[1]) ?></div>
                <div class="stat-value"><?= number_format($s[0]) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card mt md-map-card" id="mdMapCard">
        <div class="md-map-head">
            <div>
                <h2>Barangay and Evacuation Centers Map</h2>
                <div class="mini">Select an Evacuation Center from the map to view its details</div>
            </div>
            <div class="md-map-actions">
                <button type="button" class="btn btn-dark-sm" onclick="mdOpenAddCenter()">Add Evacuation Center</button>
                <button type="button" class="btn btn-dark-sm" id="mdMapToggle">View Full Map</button>
            </div>
        </div>

        <div class="md-map-body">
            <div class="md-map" id="mdMap">
                <div id="mdLeaflet" class="md-leaflet" aria-label="Map of Oton, Iloilo"></div>
                <div class="md-map-label">MUNICIPAL COVERAGE</div>
                <div class="md-map-zoom">
                    <button type="button" id="mdZoomIn" aria-label="Zoom in">+</button>
                    <button type="button" id="mdZoomOut" aria-label="Zoom out">−</button>
                </div>
                <div class="md-map-legend">
                    <span><i class="dot blue"></i> Barangay</span>
                    <span><i class="dot green"></i> Evacuation center</span>
                    <span class="md-map-count"><?= count($centers) ?> centers available</span>
                </div>
            </div>

            <aside class="md-center-panel" id="mdCenterPanel">
                <div class="md-center-kicker">EVACUATION CENTER</div>
                <h3 id="mdCName"></h3>
                <div class="mini" id="mdCBarangay"></div>
                <div class="md-center-stats">
                    <div class="sw-breakdown-item" style="grid-column:1/-1;"><label>CURRENT COUNT</label><strong id="mdCCurrent">0</strong></div>
                    <div class="sw-breakdown-item"><label>TOTAL EVACUEES</label><strong id="mdCPeople">0</strong></div>
                    <div class="sw-breakdown-item"><label>HOUSEHOLDS</label><strong id="mdCHouseholds">0</strong></div>
                </div>
                <div class="md-center-status">
                    <span class="mini">OCCUPATION STATUS</span>
                    <span class="badge" id="mdCStatus"></span>
                </div>
                <a class="btn btn-dark-sm btn-block" id="mdCOpen" href="#">View Records</a>
            </aside>
        </div>
    </div>

    <div class="card mt">
        <h2>Evacuee Count per Barangay</h2>
        <?php foreach ($names as $n): $p = $perBarangay[$n]['people'] ?? 0; ?>
            <div class="barangay-row">
                <div class="barangay-row-head">
                    <span><?= md_h($n) ?></span>
                    <b><?= $p ?></b>
                </div>
                <div class="progress-track progress-track--lg">
                    <div class="progress-fill" style="--fill:<?= round($p / $max * 100, 1) ?>%"></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div id="addCenterModal" class="modal">
        <div class="modal-box md-event-modal">
            <div class="modal-head">
                <h2>Add Evacuation Center</h2>
                <button type="button" class="icon-btn" onclick="closeModal('addCenterModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <?php if ($addErr): ?><div class="alert alert-danger mb"><?= md_h($addErr) ?></div><?php endif; ?>
            <form method="post">
                <?= md_csrf_field() ?>
                <input type="hidden" name="add_center" value="1">
                <div class="form-grid">
                    <div class="field">
                        <label>Barangay</label>
                        <select name="barangay_id" id="acBarangay" required>
                            <option value="" disabled <?= $old['barangay_id'] === '' ? 'selected' : '' ?>>Select barangay</option>
                            <?php foreach (brgy_all() as $bg): ?>
                                <option value="<?= (int) $bg['barangay_id'] ?>" <?= (string) $bg['barangay_id'] === $old['barangay_id'] ? 'selected' : '' ?>><?= md_h($bg['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label>Center Name</label>
                        <input name="center_name" maxlength="100" placeholder="Enter center name" value="<?= md_h($old['center_name']) ?>" required>
                    </div>
                    <div class="field">
                        <label>Capacity (optional)</label>
                        <input type="number" name="capacity" min="0" max="100000" step="1" inputmode="numeric" placeholder="Number of people it can hold" value="<?= md_h($old['capacity']) ?>">
                    </div>
                    <div class="field">
                        <label>Location</label>
                        <div class="mini">Click the map to place the center.</div>
                    </div>
                </div>
                <div class="md-pick-map" id="acMap"></div>
                <div class="form-grid">
                    <div class="field">
                        <label>Latitude</label>
                        <input type="number" name="latitude" id="acLat" step="any" placeholder="Click the map" value="<?= md_h($old['latitude']) ?>" required>
                    </div>
                    <div class="field">
                        <label>Longitude</label>
                        <input type="number" name="longitude" id="acLng" step="any" placeholder="Click the map" value="<?= md_h($old['longitude']) ?>" required>
                    </div>
                </div>
                <div class="actions">
                    <button type="button" class="btn btn-light" onclick="closeModal('addCenterModal')">Cancel</button>
                    <button class="btn btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var centers = <?= json_encode($centers, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        var badgeClass = { Available: 'b-green', Occupied: 'b-purple', 'Near Capacity': 'b-yellow', Full: 'b-red' };
        var pinEls = {}, markers = {};

        // Live OpenStreetMap (Leaflet) centred on Oton
        var map = L.map('mdLeaflet', { zoomControl: false, scrollWheelZoom: true }).setView([10.726, 122.472], 12);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);

        // Dim everything outside Oton: a world-sized mask with the municipal boundary cut out as a hole.
        var cityLayers = null, lastRings = null;
        function themeVar(name, fallback) {
            var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
            return v || fallback;
        }
        function drawBoundary(outerRings) {
            lastRings = outerRings;
            if (cityLayers) { cityLayers.remove(); }
            var world = [[-85, -180], [-85, 180], [85, 180], [85, -180]];
            var mask = L.polygon([world].concat(outerRings), {
                stroke: false, fillColor: themeVar('--map-mask', '#E9F0ED'), fillOpacity: 0.62, interactive: false
            });
            var outline = L.polygon(outerRings, {
                color: themeVar('--sig-blue', '#6E7DAB'), weight: 2, dashArray: '6 4', fill: false, interactive: false
            });
            cityLayers = L.layerGroup([mask, outline]).addTo(map);
            map.setMaxBounds(outline.getBounds().pad(0.5));
        }
        // Oton boundary from public.municipality_boundary (GeoJSON Polygon, [lng,lat] -> Leaflet [lat,lng]).
        var otonRings = <?= json_encode($boundaryRings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        if (otonRings && otonRings.length) drawBoundary(otonRings);
        document.addEventListener('themechange', function () { if (lastRings) drawBoundary(lastRings); });

        function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

        function select(i) {
            var c = centers[i];
            if (!c) return;
            Object.keys(pinEls).forEach(function (k) { pinEls[k].classList.toggle('active', +k === i); });
            Object.keys(markers).forEach(function (k) { markers[k].setZIndexOffset(+k === i ? 1000 : 0); });
            document.getElementById('mdCName').textContent = c.name;
            document.getElementById('mdCBarangay').textContent = c.barangay;
            document.getElementById('mdCCurrent').textContent = Number(c.current) || 0;
            document.getElementById('mdCPeople').textContent = Number(c.people) || 0;
            document.getElementById('mdCHouseholds').textContent = Number(c.households) || 0;
            var st = document.getElementById('mdCStatus');
            st.textContent = c.status;
            st.className = 'badge ' + (badgeClass[c.status] || 'b-gray');
            document.getElementById('mdCOpen').href = c.url;
        }

        // Location-pin glyph for the marker (inherits the marker's colour).
        var pinSvg = '<svg viewBox="0 0 24 24" width="12" height="12" fill="currentColor" aria-hidden="true"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>';

        var pts = [];
        centers.forEach(function (c, i) {
            if (c.lat === null || c.lng === null) return;
            var icon = L.divIcon({
                className: 'md-leaflet-pin',
                iconSize: [0, 0],
                html: '<button type="button" class="md-pin" data-i="' + i + '"><span class="md-pin-label">' + esc(c.label) + '</span><span class="md-pin-dot">' + pinSvg + '</span></button>'
            });
            var m = L.marker([c.lat, c.lng], { icon: icon, title: c.label, keyboard: false }).addTo(map);
            markers[i] = m;
            pinEls[i] = m.getElement().querySelector('.md-pin');
            pts.push([c.lat, c.lng]);
        });
        if (pts.length) map.fitBounds(pts, { padding: [60, 60], maxZoom: 14 });

        // Same behaviour as before: clicking a pin reads its index and shows that barangay's numbers.
        document.getElementById('mdLeaflet').addEventListener('click', function (e) {
            var pin = e.target.closest ? e.target.closest('.md-pin') : null;
            if (pin && pin.dataset.i !== undefined) select(+pin.dataset.i);
        });
        select(<?= (int) $first ?>);

        document.getElementById('mdZoomIn').addEventListener('click', function () { map.zoomIn(); });
        document.getElementById('mdZoomOut').addEventListener('click', function () { map.zoomOut(); });

        // Add Evacuation Center: click the small map to drop the center's location.
        var brgyPos = <?= json_encode($brgyPos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var acLat = document.getElementById('acLat'), acLng = document.getElementById('acLng'), pick = null, pickDot = null;
        function setPick(lat, lng) {
            acLat.value = lat.toFixed(6); acLng.value = lng.toFixed(6);
            if (pickDot) pickDot.setLatLng([lat, lng]);
            else pickDot = L.circleMarker([lat, lng], { radius: 8, weight: 3, color: themeVar('--sig-blue', '#6E7DAB'), fillOpacity: .9 }).addTo(pick);
        }
        function syncPick() {
            var la = parseFloat(acLat.value), ln = parseFloat(acLng.value);
            if (pick && !isNaN(la) && !isNaN(ln)) { setPick(la, ln); pick.setView([la, ln], Math.max(pick.getZoom(), 15)); }
        }
        window.mdOpenAddCenter = function () {
            openModal('addCenterModal');
            setTimeout(function () {
                if (!pick) {
                    pick = L.map('acMap', { scrollWheelZoom: true }).setView([10.726, 122.472], 12);
                    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(pick);
                    pick.on('click', function (e) { setPick(e.latlng.lat, e.latlng.lng); });
                    syncPick();
                }
                pick.invalidateSize();
            }, 60);
        };
        acLat.addEventListener('change', syncPick);
        acLng.addEventListener('change', syncPick);
        document.getElementById('acBarangay').addEventListener('change', function () {
            var pos = brgyPos[this.value];
            if (pick && pos && acLat.value === '') pick.setView(pos, 15);
        });
        <?php if ($addErr): ?>mdOpenAddCenter();<?php endif; ?>

        var card = document.getElementById('mdMapCard'), toggle = document.getElementById('mdMapToggle');
        toggle.addEventListener('click', function () {
            var full = card.classList.toggle('md-map-full');
            toggle.textContent = full ? 'Exit Full Map' : 'View Full Map';
            setTimeout(function () {
                map.invalidateSize();
                if (pts.length) map.fitBounds(pts, { padding: [60, 60], maxZoom: 14 });
            }, 50);
        });
    });
    </script>

<?php else: ?>
    <?php
        $records = db_query(
            "SELECT x.name, x.household_id, x.composition_id, x.created_at, x.time_out,
                    concat_ws(' ', h.firstname, h.middlename, h.lastname, h.nameextension) AS head_name
             FROM evacuation_evacuees x
             JOIN evacuation_centers c ON c.center_id = x.center_id
             LEFT JOIN household h ON h.household_id = x.household_id
             WHERE x.event_id = ? AND c.barangay_id = ?" . ($selectedCenter ? ' AND x.center_id = ?' : '') . " ORDER BY x.created_at DESC",
            $selectedCenter ? [$eventId, brgy_id($selected), (int) $selectedCenter['center_id']] : [$eventId, brgy_id($selected)]
        )->fetchAll();
        $stat    = $selectedCenter ? ($perCenter[(int) $selectedCenter['center_id']] ?? []) : ($perBarangay[$selected] ?? []);
        $people  = $stat['people'] ?? 0;
        $current = $stat['current'] ?? 0;
        $hh      = $stat['households'] ?? 0;
    ?>
    <div class="sw-event-label">Event:<strong><?= md_h($event['event_name']) ?> · <?= md_h(md_short_barangay($selected)) ?><?= ($selectedCenter && ($centersPerBrgy[$selected] ?? 1) > 1) ? ' · ' . md_h($selectedCenter['center_name']) : '' ?></strong></div>

    <div class="sw-casualty-title">Occupancy Count Breakdown</div>
    <div class="grid g3 md-stats">
        <div class="card sw-summary-card"><div class="stat-label">Current Count in Center</div><div class="stat-value"><?= number_format($current) ?></div></div>
        <div class="card sw-summary-card"><div class="stat-label">Total People</div><div class="stat-value"><?= number_format($people) ?></div></div>
        <div class="card sw-summary-card"><div class="stat-label">Total Households</div><div class="stat-value"><?= number_format($hh) ?></div></div>
    </div>

    <div class="sw-casualty-title mt">Evacuation Records</div>
    <label class="sw-search">
        <span aria-hidden="true"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg></span>
        <input type="search" id="mdSearch" placeholder="Search..." autocomplete="off">
    </label>

    <div class="sw-data-table">
        <table class="table" id="mdTable">
            <thead>
                <tr><th>Name</th><th>Family Head</th><th>Time In</th><th>Time Out</th></tr>
            </thead>
            <tbody>
            <?php if (!$records): ?>
                <tr><td colspan="4" class="empty">No evacuees recorded yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($records as $r): ?>
                <?php
                    // A member shows their family head's name; the head themselves shows "Family head";
                    // a manually-entered person with no household record has no head to show.
                    $headCell = $r['composition_id']
                        ? preg_replace('/\s+/', ' ', trim((string) $r['head_name']))
                        : ($r['household_id'] ? 'Family head' : '-');
                ?>
                <?php /* Match on the person's own name only. Including the family head's name made a head's search also list every member (the same person block repeated). */ ?>
                <tr data-search="<?= md_h(strtolower($r['name'])) ?>">
                    <td><?= md_h($r['name']) ?></td>
                    <td><?= md_h($headCell) ?></td>
                    <td><?= md_h(md_date($r['created_at'], 'M j, Y g:i A')) ?></td>
                    <td><?= $r['time_out'] ? md_h(md_date($r['time_out'], 'M j, Y g:i A')) : '' ?></td>
                </tr>
            <?php endforeach; ?>
            <tr id="mdNoMatch" hidden><td colspan="4" class="empty">No evacuees match your search.</td></tr>
            </tbody>
        </table>
    </div>
    <script>document.addEventListener('DOMContentLoaded', function () { mdBindSearch('mdSearch', 'mdTable', 'mdNoMatch'); });</script>
<?php endif; ?>
</div>

<?php page_end(); ?>
