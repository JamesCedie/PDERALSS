<?php
/**
 * includes/vehicle.php
 * Shared helpers for the Vehicle Requests pages (Social Worker + MDRRMO).
 * Table definition lives in pderalss_schema_proposal.sql (Supabase).
 */

require_once __DIR__ . '/db.php';

const VR_PURPOSES   = [
    'Medical Checkup', 'Dialysis Session', 'Physical Therapy', 'Chemotherapy', 'Prenatal Checkup',
    'Postnatal Checkup', 'Birthing Assistance', 'Hospital-to-Home Transport', 'Home-to-Hospital Transport',
];
// Purposes used by requests made before the redesign (still shown / filterable, no longer selectable).
const VR_LEGACY_PURPOSES = ['Evacuation Transport', 'Relief Goods Delivery', 'Supply Transport', 'Medical Emergency', 'Field Visit'];
const VR_URGENCIES  = ['High', 'Medium', 'Low'];
const VR_STATUSES   = ['Pending', 'Approved', 'Scheduled', 'Completed', 'Rejected', 'Cancelled'];
// A Social Worker may cancel a booking while it is still one of these (and the date has not passed).
const VR_CANCELLABLE = ['Pending', 'Approved', 'Scheduled'];
const VR_MAX_PASSENGERS = 500;
const VR_PER_PAGE   = 10;

// Trip windows (start times). Each booking holds the vehicle service for VR_SLOT_HOURS,
// and only ONE request (pending / approved / scheduled) can hold a window municipality-wide.
const VR_TIME_SLOTS  = ['06:00', '08:00', '10:00', '12:00', '14:00', '16:00', '18:00'];
const VR_SLOT_HOURS  = 2;
const VR_BOOKING_DAYS  = 90;   // how far ahead a request can be made
const VR_ACTIVE_STATUSES = ['Pending', 'Approved', 'Scheduled'];
const VR_TAKEN_STATUSES  = ['Approved', 'Scheduled', 'Completed'];   // a window that is already confirmed
const VR_VEHICLE_STATUSES = ['Available', 'Under Maintenance', 'Unavailable'];

function vr_h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Creates the fleet table (MD-00 to MD-09, all Available) the first time it is needed. */
function vr_ensure_table(): void
{
    static $done = false;
    if ($done) return;
    if (!db_query("SELECT to_regclass('public.vehicles') IS NOT NULL")->fetchColumn()) {
        db()->exec("CREATE TABLE IF NOT EXISTS public.vehicles (
            vehicle_number smallint PRIMARY KEY CHECK (vehicle_number BETWEEN 0 AND 9),
            status         text NOT NULL DEFAULT 'Available' CHECK (status IN ('Available','Under Maintenance','Unavailable')),
            remarks        text,
            updated_by     text,
            updated_at     timestamptz NOT NULL DEFAULT now()
        )");
        // Supabase: keep the table closed to the public REST API (the app connects directly as owner).
        db()->exec('ALTER TABLE public.vehicles ENABLE ROW LEVEL SECURITY');
        db()->exec('INSERT INTO public.vehicles (vehicle_number) SELECT generate_series(0, 9) ON CONFLICT DO NOTHING');
    }
    $done = true;
}

/** The fleet, keyed by vehicle number. */
function vr_vehicles(): array
{
    vr_ensure_table();
    $out = [];
    foreach (db_query('SELECT vehicle_number, status, remarks, updated_at FROM public.vehicles ORDER BY vehicle_number')->fetchAll() as $v) {
        $out[(int) $v['vehicle_number']] = $v;
    }
    return $out;
}

function vr_available_vehicle_count(): int
{
    return count(array_filter(vr_vehicles(), fn($v) => $v['status'] === 'Available'));
}

/** Today's date in the Philippines (the server may run in UTC). */
function vr_today(): DateTimeImmutable
{
    return new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
}

/** Strictly parses Y-m-d; returns the normalized string or null. */
function vr_parse_date(?string $value): ?string
{
    $value = trim((string) $value);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$d || ($errors && ($errors['warning_count'] || $errors['error_count']))) return null;
    return $d->format('Y-m-d') === $value ? $value : null;
}

function vr_date(?string $date, string $format = 'M j, Y'): string
{
    if (!$date) return '—';
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
    return $d ? $d->format($format) : vr_h($date);
}

/** "08:00:00" / "14:00" -> "08:00 AM" / "02:00 PM" (12-hour); empty -> "—". */
function vr_time12(?string $time): string
{
    $time = trim((string) $time);
    if ($time === '') return '—';
    $d = DateTimeImmutable::createFromFormat('H:i', substr($time, 0, 5));
    return $d ? $d->format('h:i A') : vr_h($time);
}

/** Vehicle number 0-9 -> "MD-04"; falls back to the old free-text vehicle on legacy rows. */
function vr_vehicle_label(array $r): string
{
    if (isset($r['vehicle_number']) && $r['vehicle_number'] !== null && $r['vehicle_number'] !== '') {
        return sprintf('MD-%02d', (int) $r['vehicle_number']);
    }
    return trim((string) ($r['assigned_vehicle'] ?? ''));
}

/** Purposes offered in the MD filter: current ones plus any legacy ones. */
function vr_filter_purposes(): array
{
    return array_merge(VR_PURPOSES, VR_LEGACY_PURPOSES);
}

/** Active hospitals for the dropdown: [['hospital_id' => 1, 'name' => '...'], ...]. */
function vr_hospitals(): array
{
    return db_query('SELECT hospital_id, name FROM public.hospitals WHERE is_active ORDER BY hospital_id')->fetchAll();
}

function vr_minutes(string $time): int
{
    return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
}

/** True when two trips on the same day, starting at these times, would overlap. */
function vr_times_overlap(string $a, string $b): bool
{
    return abs(vr_minutes($a) - vr_minutes($b)) < VR_SLOT_HOURS * 60;
}

/** True once the whole trip window is over (Philippine time). No time set = end of that day. */
function vr_slot_ended(string $date, ?string $time): bool
{
    $tz  = new DateTimeZone('Asia/Manila');
    $end = $time
        ? (new DateTimeImmutable("{$date} " . substr($time, 0, 5), $tz))->modify('+' . VR_SLOT_HOURS . ' hours')
        : (new DateTimeImmutable($date, $tz))->modify('+1 day');
    return $end <= new DateTimeImmutable('now', $tz);
}

/** First request on $date whose trip overlaps $time and has one of $statuses, or null. */
function vr_find_overlap(string $date, ?string $time, array $statuses, int $excludeId = 0, ?int $vehicle = null): ?array
{
    if (!$time) return null;
    $in   = implode(',', array_fill(0, count($statuses), '?'));
    $sql  = "SELECT request_id, request_code, status, to_char(requested_time, 'HH24:MI') AS t FROM vehicle_requests
             WHERE requested_date = ? AND requested_time IS NOT NULL AND request_id <> ? AND status IN ({$in})";
    $args = array_merge([$date, $excludeId], $statuses);
    if ($vehicle !== null) { $sql .= ' AND vehicle_number = ?'; $args[] = $vehicle; }
    foreach (db_query($sql . ' ORDER BY requested_time, request_id', $args)->fetchAll() as $r) {
        if (vr_times_overlap(substr($time, 0, 5), $r['t'])) return $r;
    }
    return null;
}

/**
 * Calendar data for both Social Worker calendars. For each date and window:
 *   dates[d][slot] = 1 (can be requested) or 0
 *   state[d][slot] = open | pending | booked | closed (past, blocked, or no vehicle available)
 */
function vr_availability(): array
{
    $tz    = new DateTimeZone('Asia/Manila');
    $now   = new DateTimeImmutable('now', $tz);
    $start = vr_today();
    $end   = $start->modify('+' . VR_BOOKING_DAYS . ' days');
    $range = [$start->format('Y-m-d'), $end->format('Y-m-d')];
    $noVehicle = vr_available_vehicle_count() === 0;

    $used = [];
    $rows = db_query(
        "SELECT requested_date::text AS d, to_char(requested_time, 'HH24:MI') AS t, status
         FROM vehicle_requests
         WHERE requested_date BETWEEN ? AND ? AND requested_time IS NOT NULL
           AND status IN ('Pending','Approved','Scheduled','Completed')",
        $range
    )->fetchAll();
    foreach ($rows as $r) $used[$r['d']][] = $r;

    $blocked = [];
    $rows = db_query(
        "SELECT blackout_date::text AS d, to_char(start_time, 'HH24:MI') AS t
         FROM vehicle_blackouts WHERE blackout_date BETWEEN ? AND ?",
        $range
    )->fetchAll();
    foreach ($rows as $r) $blocked[$r['d']][] = $r['t'];

    $dates = $state = [];
    for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
        $key = $d->format('Y-m-d');
        foreach (VR_TIME_SLOTS as $slot) {
            $s = 'open';
            foreach ($used[$key] ?? [] as $u) {
                if (!vr_times_overlap($slot, $u['t'])) continue;
                if ($u['status'] === 'Pending') { if ($s === 'open') $s = 'pending'; }
                else $s = 'booked';
            }
            if ($s === 'open') {
                $isBlocked = false;
                foreach ($blocked[$key] ?? [] as $t) if ($t === null || vr_times_overlap($slot, $t)) $isBlocked = true;
                if ($noVehicle || $isBlocked || new DateTimeImmutable("{$key} {$slot}", $tz) <= $now) $s = 'closed';
            }
            $state[$key][$slot] = $s;
            $dates[$key][$slot] = $s === 'open' ? 1 : 0;
        }
    }
    return ['today' => $start->format('Y-m-d'), 'slots' => VR_TIME_SLOTS, 'hours' => VR_SLOT_HOURS, 'dates' => $dates, 'state' => $state];
}

/** Server-side re-check of one window (call inside the transaction, after the advisory lock). */
function vr_slot_available(string $date, string $slot): bool
{
    if (!in_array($slot, VR_TIME_SLOTS, true)) return false;
    $tz    = new DateTimeZone('Asia/Manila');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$slot}", $tz);
    if (!$start || $start <= new DateTimeImmutable('now', $tz)) return false;
    if ($date > vr_today()->modify('+' . VR_BOOKING_DAYS . ' days')->format('Y-m-d')) return false;
    if (vr_available_vehicle_count() === 0) return false;

    $rows = db_query(
        "SELECT to_char(start_time, 'HH24:MI') AS t FROM vehicle_blackouts WHERE blackout_date = ?",
        [$date]
    )->fetchAll();
    foreach ($rows as $r) if ($r['t'] === null || vr_times_overlap($slot, $r['t'])) return false;

    return vr_find_overlap($date, $slot, ['Pending', 'Approved', 'Scheduled', 'Completed']) === null;
}

/** Household heads and members of one barangay who can be a passenger (recorded fatalities are left out). */
function vr_people(int $barangayId): array
{
    if ($barangayId <= 0) return [];
    $rows = db_query(
        "SELECT * FROM (
            SELECT 'h:' || h.household_id AS key, h.household_id, 0 AS ord, 'Head' AS relationship,
                   concat_ws(' ', h.firstname, NULLIF(h.middlename, ''), h.lastname, NULLIF(h.nameextension, '')) AS name,
                   concat_ws(', ', h.lastname, h.firstname) AS household
            FROM household h
            WHERE h.barangay_id = ?
              AND NOT EXISTS (SELECT 1 FROM casualties c WHERE c.type = 'Fatality' AND c.household_id = h.household_id AND c.composition_id IS NULL)
            UNION ALL
            SELECT 'm:' || f.composition_id, h.household_id, 1, COALESCE(NULLIF(f.relationship, ''), 'Member'),
                   concat_ws(' ', f.first_name, NULLIF(f.middle_name, ''), f.last_name),
                   concat_ws(', ', h.lastname, h.firstname)
            FROM family_composition f
            JOIN household h ON h.household_id = f.household_id
            WHERE h.barangay_id = ?
              AND NOT EXISTS (SELECT 1 FROM casualties c WHERE c.type = 'Fatality' AND c.composition_id = f.composition_id)
         ) p ORDER BY household, household_id, ord, name",
        [$barangayId, $barangayId]
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) $out[$r['key']] = $r;
    return $out;
}

/**
 * Passengers of one barangay who already have an ongoing request (Pending / Approved / Scheduled),
 * as normalized name => ['code' => ..., 'status' => ...]. They are free again once it is
 * Completed, Rejected or Cancelled.
 */
function vr_busy_passengers(int $barangayId): array
{
    $out = [];
    $in  = implode(',', array_fill(0, count(VR_ACTIVE_STATUSES), '?'));
    foreach (db_query(
        "SELECT passenger_name, request_code, status FROM vehicle_requests
         WHERE barangay_id = ? AND passenger_name IS NOT NULL AND status IN ({$in})",
        array_merge([$barangayId], VR_ACTIVE_STATUSES)
    )->fetchAll() as $r) {
        $out[person_norm($r['passenger_name'])] = ['code' => $r['request_code'], 'status' => $r['status']];
    }
    return $out;
}

/** Requests whose schedule has arrived and still need an MDRRMO decision. */
function vr_due_requests(): array
{
    $rows = vr_rows(
        "SELECT v.*, v.requested_date::text AS requested_date, b.name AS barangay, h.name AS hospital_name,
                TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS requester_name
         FROM vehicle_requests v
         JOIN barangays b ON b.barangay_id = v.barangay_id
         LEFT JOIN hospitals h ON h.hospital_id = v.hospital_id
         LEFT JOIN users u ON u.user_id::text = v.requested_by
         WHERE v.requested_date <= ? AND v.status IN ('Pending','Approved','Scheduled')
         ORDER BY v.requested_date, v.requested_time NULLS LAST, v.request_id",
        [vr_today()->format('Y-m-d')]
    );
    // A scheduled trip only needs attention (mark completed) once its window is over.
    return array_values(array_filter($rows, fn($r) => $r['status'] !== 'Scheduled' || vr_slot_ended($r['requested_date'], $r['requested_time'])));
}

/** What the officer has to do with a due request. */
function vr_due_text(array $r): string
{
    $ended = vr_slot_ended($r['requested_date'], $r['requested_time']);
    return match ($r['status']) {
        'Pending'  => $ended ? 'Time has passed: reject it' : 'Due today: approve or reject',
        'Approved' => $ended ? 'Time has passed: reject it' : 'Due today: schedule or reject',
        default    => 'Trip time is over: mark completed or reject',
    };
}

function vr_badge(string $label, ?string $class = null): string
{
    return status_badge($label);
}

function vr_status_badge(string $status): string
{
    return status_badge($status);   // one shared colour map (includes/layout.php)
}

function vr_badge_html(string $label, string $class): string
{
    return '<span class="badge ' . $class . '">' . vr_h($label) . '</span>';
}

function vr_urgency_badge(string $urgency): string
{
    return status_badge($urgency);
}

// CSRF (simple per-session token for the POST forms)
function vr_csrf_token(): string
{
    if (empty($_SESSION['vr_csrf'])) {
        $_SESSION['vr_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['vr_csrf'];
}

function vr_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . vr_h(vr_csrf_token()) . '">';
}

function vr_csrf_valid(): bool
{
    return !empty($_SESSION['vr_csrf'])
        && hash_equals($_SESSION['vr_csrf'], (string) ($_POST['csrf'] ?? ''));
}

/** Counts per status -> ['Pending' => n, ...] with every status present. */
function vr_status_counts(string $where = '1=1', array $params = []): array
{
    $counts = array_fill_keys(VR_STATUSES, 0);
    $rows = db_query("SELECT status, COUNT(*) AS c FROM vehicle_requests WHERE {$where} GROUP BY status", $params)->fetchAll();
    foreach ($rows as $r) {
        if (isset($counts[$r['status']])) $counts[$r['status']] = (int) $r['c'];
    }
    return $counts;
}

/** Fetch-all helper that logs and returns [] on failure, so a calendar problem never breaks the page. */
function vr_rows(string $sql, array $params = []): array
{
    try {
        return db_query($sql, $params)->fetchAll();
    } catch (Throwable $e) {
        error_log('vehicle schedule query failed: ' . $e->getMessage());
        return [];
    }
}

/**
 * "Schedule for Today" card for the dashboards: the vehicle trips set for the current day
 * (Philippine time), earliest first. Pass null for the MDRRMO (all barangays) or a barangay
 * name for the Social Worker (only that barangay's trips). Rejected / cancelled requests are left out.
 */
function vr_render_today_schedule(?string $barangay = null): void
{
    $today = vr_today();
    $where = "v.requested_date = ? AND v.status NOT IN ('Rejected', 'Cancelled')";
    $args  = [$today->format('Y-m-d')];
    if ($barangay !== null) {
        $where .= ' AND v.barangay_id = ?';
        $args[] = brgy_id($barangay);
    }
    $rows = vr_rows(
        "SELECT v.request_code AS code, to_char(v.requested_time, 'HH24:MI') AS t, v.purpose, v.passenger_name AS passenger,
                v.status, v.vehicle_number AS veh, v.assigned_vehicle AS legacy_veh, b.name AS barangay, h.name AS hospital
         FROM vehicle_requests v
         JOIN barangays b ON b.barangay_id = v.barangay_id
         LEFT JOIN hospitals h ON h.hospital_id = v.hospital_id
         WHERE {$where}
         ORDER BY v.requested_time NULLS LAST, v.request_id",
        $args
    );

    $link = $barangay === null ? 'Manage requests' : 'View vehicle schedule';
    echo '<div class="dash-table-head"><h2 class="dash-section">Schedule for Today</h2>'
       . '<span>' . vr_h($today->format('l, j M Y')) . ' · <a class="vr-link" href="vehicle-requests.php">' . $link . ' &rarr;</a></span></div>';
    echo '<div class="card dash-card vs-today">';
    if (!$rows) {
        echo '<div class="vs-empty">No vehicle trips scheduled for today' . ($barangay !== null ? ' in your barangay' : '') . '.</div>';
    }
    foreach ($rows as $r) {
        $veh  = vr_vehicle_label(['vehicle_number' => $r['veh'], 'assigned_vehicle' => $r['legacy_veh']]);
        $meta = array_filter([$r['hospital'] ?? '', $barangay === null ? 'Brgy. ' . $r['barangay'] : '', $r['code']]);
        echo '<div class="vs-trip">'
           . '<div class="vs-trip-top"><strong>' . vr_h($r['t'] ? vr_time12($r['t']) : 'No time set') . '</strong>'
           . '<span class="vs-veh">' . vr_h($veh !== '' ? $veh : 'No vehicle yet') . '</span>' . vr_status_badge($r['status']) . '</div>'
           . '<div class="vs-trip-main">' . vr_h(($r['passenger'] ?: 'Passenger not specified') . ' · ' . $r['purpose']) . '</div>'
           . '<div class="vs-trip-meta">' . vr_h(implode(' · ', $meta)) . '</div>'
           . '</div>';
    }
    echo '</div>';
}

/**
 * Vehicle schedule calendar (MDRRMO): every non-rejected request in a window around today,
 * grouped by date for the month calendar. Rendered by assets/vehicle-schedule.js.
 * Shown on the MDRRMO Vehicle Requests page, above the requests table.
 */
function vr_render_schedule_calendar(): void
{
    $today = vr_today();
    $from  = $today->modify('-62 days')->format('Y-m-d');
    $to    = $today->modify('+120 days')->format('Y-m-d');
    $rows  = vr_rows(
        "SELECT v.request_code AS code, v.requested_date::text AS d, to_char(v.requested_time, 'HH24:MI') AS t,
                v.purpose, v.passenger_name AS passenger, v.status, v.vehicle_number AS veh, v.assigned_vehicle AS legacy_veh,
                b.name AS barangay, h.name AS hospital
         FROM vehicle_requests v
         JOIN barangays b ON b.barangay_id = v.barangay_id
         LEFT JOIN hospitals h ON h.hospital_id = v.hospital_id
         WHERE v.requested_date BETWEEN ? AND ? AND v.status NOT IN ('Rejected', 'Cancelled')
         ORDER BY v.requested_date, v.requested_time NULLS LAST, v.request_id",
        [$from, $to]
    );

    $days = [];
    foreach ($rows as $r) {
        $days[$r['d']][] = [
            'code'      => (string) $r['code'],
            'time'      => (string) ($r['t'] ?? ''),
            'purpose'   => (string) $r['purpose'],
            'passenger' => (string) ($r['passenger'] ?? ''),
            'status'    => (string) $r['status'],
            'vehicle'   => vr_vehicle_label(['vehicle_number' => $r['veh'], 'assigned_vehicle' => $r['legacy_veh']]),
            'barangay'  => (string) $r['barangay'],
            'hospital'  => (string) ($r['hospital'] ?? ''),
        ];
    }
    $payload = ['today' => $today->format('Y-m-d'), 'from' => $from, 'to' => $to, 'days' => (object) $days];

    echo '<div class="vr-section-title">Vehicle Schedule</div>';
    echo '<div class="card dash-card vs-card" id="vsRoot">'
       . '<div class="vs-cal">'
       .   '<div class="vs-head"><strong id="vsTitle"></strong><div class="vs-tools">'
       .     '<span class="vs-key"><i class="vs-dot s-pending"></i>Pending</span>'
       .     '<span class="vs-key"><i class="vs-dot s-approved"></i>Approved</span>'
       .     '<span class="vs-key"><i class="vs-dot s-scheduled"></i>Scheduled</span>'
       .     '<span class="vs-key"><i class="vs-dot s-completed"></i>Completed</span>'
       .     '<button type="button" class="vr-nav" id="vsPrev" aria-label="Previous month">‹</button>'
       .     '<button type="button" class="vr-nav" id="vsToday" aria-label="Go to today">Today</button>'
       .     '<button type="button" class="vr-nav" id="vsNext" aria-label="Next month">›</button>'
       .   '</div></div>'
       .   '<div class="vs-grid vs-dow"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>'
       .   '<div class="vs-grid" id="vsGrid"></div>'
       . '</div>'
       . '<div class="vs-day"><div class="vs-day-head" id="vsDayTitle"></div><div id="vsDayList"></div></div>'
       . '</div>';
    echo '<script type="application/json" id="vsData">' . json_encode($payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
    echo '<script src="../assets/vehicle-schedule.js"></script>';
}

/**
 * Vehicle availability calendar (Social Worker Vehicle Requests page, above the history table). Same availability the booking form uses,
 * read-only: green day = at least one free slot, red = fully booked / closed. Clicking a day lists
 * its time slots. The worker's own barangay bookings are marked; other barangays' details stay private.
 */
function vr_render_availability_calendar(string $barangay): void
{
    try {
        $avail = vr_availability();
        $bid   = brgy_id($barangay);
        $mine  = [];
        if ($bid > 0) {
            foreach (db_query(
                "SELECT requested_date::text AS d, to_char(requested_time, 'HH24:MI') AS t, passenger_name AS passenger, status, request_code AS code
                 FROM vehicle_requests
                 WHERE barangay_id = ? AND requested_date >= ? AND requested_time IS NOT NULL AND status IN ('Pending','Approved','Scheduled')
                 ORDER BY requested_date, requested_time",
                [$bid, $avail['today']]
            )->fetchAll() as $r) {
                // Show the booking on every window it overlaps (older bookings may use other start times).
                foreach (VR_TIME_SLOTS as $slot) {
                    if (vr_times_overlap($slot, $r['t'])) {
                        $mine[$r['d']][$slot] = ['passenger' => (string) ($r['passenger'] ?? ''), 'status' => (string) $r['status'], 'code' => (string) $r['code']];
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('vehicle availability card failed: ' . $e->getMessage());
        return;
    }
    $avail['mine'] = (object) $mine;

    echo '<div class="vr-section-title">Vehicle Availability</div>';
    if (vr_available_vehicle_count() === 0) echo '<div class="vr-notice is-danger">No vehicle is available right now, so no time slot can be requested.</div>';
    echo '<div class="card dash-card vs-card" id="vaRoot">'
       . '<div class="vs-cal">'
       .   '<div class="vs-head"><strong id="vaTitle"></strong><div class="vs-tools">'
       .     '<span class="vs-key"><i class="vs-dot s-approved"></i>Available</span>'
       .     '<span class="vs-key"><i class="vs-dot s-full"></i>Not available</span>'
       .     '<span class="vs-key"><i class="vs-dot s-scheduled"></i>Your barangay</span>'
       .     '<button type="button" class="vr-nav" id="vaPrev" aria-label="Previous month">‹</button>'
       .     '<button type="button" class="vr-nav" id="vaToday" aria-label="Go to today">Today</button>'
       .     '<button type="button" class="vr-nav" id="vaNext" aria-label="Next month">›</button>'
       .   '</div></div>'
       .   '<div class="vs-grid vs-dow"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>'
       .   '<div class="vs-grid" id="vaGrid"></div>'
       . '</div>'
       . '<div class="vs-day"><div class="vs-day-head" id="vaDayTitle"></div><div id="vaDayList"></div></div>'
       . '</div>';
    echo '<script type="application/json" id="vaData">' . json_encode($avail, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
    echo '<script src="../assets/vehicle-availability.js"></script>';
}

/** Social Worker dashboard: pending requests first, then upcoming approved / scheduled trips. */
function vr_render_sw_requests(string $barangay): void
{
    $rows = vr_rows(
        "SELECT request_code AS code, requested_date::text AS d, to_char(requested_time, 'HH24:MI') AS t, purpose,
                passenger_name AS passenger, status
         FROM vehicle_requests
         WHERE barangay_id = ? AND (status = 'Pending' OR (status IN ('Approved','Scheduled') AND requested_date >= ?))
         ORDER BY (status = 'Pending') DESC, requested_date, requested_time",
        [brgy_id($barangay), vr_today()->format('Y-m-d')]
    );
    $pending = count(array_filter($rows, fn($r) => $r['status'] === 'Pending'));

    echo '<div class="dash-table-head"><h2 class="dash-section">Pending &amp; Booked Vehicle Requests</h2>'
       . '<span>' . $pending . ' pending · <a class="vr-link" href="vehicle-requests.php">Open vehicle requests &rarr;</a></span></div>';
    echo '<div class="card dash-tablecard"><div class="table-wrap"><table class="table"><thead><tr>'
       . '<th>Request</th><th>Passenger</th><th>Purpose</th><th>Date</th><th>Time</th><th>Status</th></tr></thead><tbody>';
    if (!$rows) echo '<tr><td colspan="6" class="empty">No pending or upcoming requests.</td></tr>';
    foreach ($rows as $r) {
        echo '<tr><td>' . vr_h($r['code']) . '</td><td>' . vr_h($r['passenger'] ?: '—') . '</td><td>' . vr_h($r['purpose']) . '</td>'
           . '<td>' . vr_h(vr_date($r['d'])) . '</td><td>' . vr_h(vr_time12($r['t'])) . '</td><td>' . vr_status_badge($r['status']) . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
}

/**
 * MDRRMO: requests whose day has come. With $inPage = true the buttons open the Manage
 * pop-up on the Vehicle Requests page; otherwise they link to that page.
 */
function vr_render_due_panel(array $due, bool $inPage = false): void
{
    if (!$due) return;
    echo '<div class="vr-notice is-danger vr-due" role="region" aria-label="Requests needing action">'
       . '<strong>Action required: ' . count($due) . ' vehicle request' . (count($due) === 1 ? '' : 's') . ' due</strong>';
    foreach ($due as $r) {
        $action = $inPage
            ? '<button type="button" class="btn btn-dark-sm" onclick="openModal(\'manageVehicle-' . (int) $r['request_id'] . '\')">Manage</button>'
            : '<a class="btn btn-dark-sm" href="vehicle-requests.php">Manage</a>';
        echo '<div class="vr-due-row"><span>' . vr_h($r['request_code'] . ' · Brgy. ' . $r['barangay'] . ' · ' . vr_date($r['requested_date']) . ' ' . vr_time12($r['requested_time']))
           . '<small>' . vr_h(vr_due_text($r)) . '</small></span>' . $action . '</div>';
    }
    echo '</div>';
}
