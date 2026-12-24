<?php
require_once '../includes/access.php'; require_page_access();
require_once '../includes/vehicle.php';

// access.php allows pages by file name only, and Social Workers are allowed a
// "vehicle-requests.php" too — so make sure only officers can use THIS one.
if (($_SESSION['user']['role'] ?? '') !== 'MDRRMO Officer') {
    http_response_code(403);
    exit('Access denied.');
}

vr_ensure_table();
$officerId = (string) ($_SESSION['user']['id'] ?? '');

/** Reads the list filters from GET/POST and validates each one. */
function vr_filters(array $src): array
{
    $status  = $src['status'] ?? '';
    $purpose = $src['purpose'] ?? '';
    return [
        'q'       => mb_substr(trim((string) ($src['q'] ?? '')), 0, 100),
        'status'  => in_array($status, VR_STATUSES, true) ? $status : '',
        'purpose' => in_array($purpose, vr_filter_purposes(), true) ? $purpose : '',
        'date'    => vr_parse_date($src['date'] ?? '') ?? '',
        'page'    => max(1, (int) ($src['page'] ?? 1)),
    ];
}

function vr_url(array $filters, array $override = []): string
{
    $f = array_filter(array_merge($filters, $override), fn($v) => $v !== '' && $v !== null && $v !== 1);
    return 'vehicle-requests.php' . ($f ? '?' . http_build_query($f) : '');
}

// ── Review / update a request ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review') {
    $back     = vr_filters($_POST);
    $id       = (int) ($_POST['request_id'] ?? 0);
    $decision = $_POST['decision'] ?? '';
    $vehicleRaw = trim((string) ($_POST['vehicle_number'] ?? ''));
    $vehicle  = preg_match('/^[0-9]$/', $vehicleRaw) ? (int) $vehicleRaw : null;   // 0-9
    $error    = null;
    $success  = null;

    $transitions = [
        'approve'  => ['from' => ['Pending'],                          'to' => 'Approved',  'vehicle' => true],
        'reject'   => ['from' => ['Pending', 'Approved', 'Scheduled'], 'to' => 'Rejected',  'vehicle' => false],
        'schedule' => ['from' => ['Approved'],                         'to' => 'Scheduled', 'vehicle' => true],
        'reassign' => ['from' => ['Approved', 'Scheduled'],            'to' => null,        'vehicle' => true],  // status unchanged
        'complete' => ['from' => ['Scheduled'],                        'to' => 'Completed', 'vehicle' => false],
    ];

    if (!vr_csrf_valid()) {
        $error = 'Your session expired. Please try again.';
    } elseif (!isset($transitions[$decision])) {
        $error = 'Unknown action.';
    } else {
        $t   = $transitions[$decision];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $req = $id > 0 ? db_select_one('vehicle_requests', 'request_id = ?', [$id]) : null;
            if ($req) {
                // One decision at a time per day, so two approvals can't land on the same window.
                db_query('SELECT pg_advisory_xact_lock(hashtext(?))', ['vr:' . substr($req['requested_date'], 0, 10)]);
                $req = db_select_one('vehicle_requests', 'request_id = ?', [$id]);   // re-read after the lock
            }
            $date = $req ? substr($req['requested_date'], 0, 10) : '';
            $time = $req['requested_time'] ?? null;

            if (!$req) {
                $error = 'Vehicle request not found.';
            } elseif (!in_array($req['status'], $t['from'], true)) {
                $error = "{$req['request_code']} is already {$req['status']} — it can't be changed that way.";
            } elseif ($t['vehicle']) {
                if ($vehicle === null) {
                    $error = 'Select an available vehicle first.';
                } elseif ((vr_vehicles()[$vehicle]['status'] ?? '') !== 'Available') {
                    $error = sprintf('MD-%02d is not available and cannot be deployed.', $vehicle);
                } elseif (vr_slot_ended($date, $time)) {
                    $error = "The schedule of {$req['request_code']} has already passed. It can only be rejected.";
                } elseif ($taken = vr_find_overlap($date, $time, VR_TAKEN_STATUSES, $id)) {
                    $error = "That date and time is already approved for {$taken['request_code']}. Reject this request or ask the Social Worker to pick another slot.";
                } elseif ($clash = vr_find_overlap($date, $time, VR_TAKEN_STATUSES, $id, $vehicle)) {
                    $error = sprintf('MD-%02d is already assigned to %s in that time slot.', $vehicle, $clash['request_code']);
                } elseif ($decision === 'approve' && $date > vr_today()->format('Y-m-d')
                          && array_filter(vr_due_requests(), fn($r) => $r['status'] === 'Pending')) {
                    $error = 'Approve or reject the pending requests that are already due before approving future ones.';
                }
            }

            if ($error === null) {
                $data = ['reviewed_by' => $officerId, 'reviewed_at' => gmdate('c'), 'updated_at' => gmdate('c')];
                if ($t['to'])                $data['status'] = $t['to'];
                if ($t['vehicle'])           $data['vehicle_number'] = $vehicle;
                if ($decision === 'reject')  $data['vehicle_number'] = null;

                $in = implode(',', array_fill(0, count($t['from']), '?'));
                if (db_update('vehicle_requests', $data, "request_id = ? AND status IN ({$in})", array_merge([$id], $t['from'])) === 0) {
                    $error = "{$req['request_code']} was just updated by someone else. Please review it again.";
                } else {
                    $label   = $vehicle !== null ? sprintf('MD-%02d', $vehicle) : '';
                    $success = match ($decision) {
                        'approve'  => "{$req['request_code']} approved and assigned to {$label}.",
                        'reject'   => "{$req['request_code']} rejected.",
                        'schedule' => "{$req['request_code']} scheduled with {$label}.",
                        'reassign' => "{$req['request_code']} reassigned to {$label}.",
                        'complete' => "{$req['request_code']} marked as completed.",
                    };
                }
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ($e->getCode() !== '23505') throw $e;   // unique_violation: vehicle already used in this slot
            $success = null;
            $error = 'That vehicle number was just assigned to another request in the same time slot.';
        }
    }

    if ($error)   $_SESSION['flash_error']   = $error;
    if ($success) $_SESSION['flash_success'] = $success;
    header('Location: ' . vr_url($back));
    exit;
}

// ── Page data ───────────────────────────────────────────────────────────────
require '../includes/layout.php';
page_start('Vehicle Requests', 'Municipal Disaster Officer · Fleet request management');

$successMsg = $_SESSION['flash_success'] ?? null;
$errorMsg   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$f = vr_filters($_GET);

$where  = ['1=1'];
$params = [];
if ($f['q'] !== '') {
    $like = '%' . addcslashes($f['q'], '%_\\') . '%';
    $where[] = "(v.request_code ILIKE ? OR b.name ILIKE ? OR v.purpose ILIKE ? OR COALESCE(v.passenger_name, '') ILIKE ? OR CONCAT(u.first_name, ' ', u.last_name) ILIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($f['status'] !== '')  { $where[] = 'v.status = ?';         $params[] = $f['status']; }
if ($f['purpose'] !== '') { $where[] = 'v.purpose = ?';        $params[] = $f['purpose']; }
if ($f['date'] !== '')    { $where[] = 'v.requested_date = ?'; $params[] = $f['date']; }
$whereSql = implode(' AND ', $where);
$join     = 'FROM vehicle_requests v JOIN barangays b ON b.barangay_id = v.barangay_id LEFT JOIN hospitals h ON h.hospital_id = v.hospital_id LEFT JOIN users u ON u.user_id::text = v.requested_by';

$total      = (int) db_query("SELECT COUNT(*) {$join} WHERE {$whereSql}", $params)->fetchColumn();
$totalPages = max(1, (int) ceil($total / VR_PER_PAGE));
$page       = min($f['page'], $totalPages);
$offset     = ($page - 1) * VR_PER_PAGE;

$requests = db_query(
    "SELECT v.*, b.name AS barangay, h.name AS hospital_name, TRIM(CONCAT(u.first_name, ' ', u.last_name)) AS requester_name
     {$join} WHERE {$whereSql}
     ORDER BY (v.status = 'Pending') DESC, v.created_at DESC, v.request_id DESC
     LIMIT " . VR_PER_PAGE . " OFFSET {$offset}",
    $params
)->fetchAll();

$counts    = vr_status_counts();
$totalAll  = (int) db_query('SELECT COUNT(*) FROM vehicle_requests')->fetchColumn();
$fleet     = vr_vehicles();
$due       = vr_due_requests();
$pendingDue = array_filter($due, fn($r) => $r['status'] === 'Pending');
// Manage pop-ups are needed for the listed rows and for every due request.
$modalRows = array_column(array_merge($due, $requests), null, 'request_id');
$filtering = $f['q'] !== '' || $f['status'] !== '' || $f['purpose'] !== '' || $f['date'] !== '';
?>

<div class="vr-page">
    <?php if ($successMsg): ?><div class="alert alert-success mb"><?= vr_h($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg): ?><div class="alert alert-danger mb"><?= vr_h($errorMsg) ?></div><?php endif; ?>

    <?php vr_render_due_panel($due, true); ?>

    <div class="vr-section-title">Request Summary</div>
    <div class="grid g4 md-stats">
        <?php foreach (['Approved', 'Pending', 'Scheduled', 'Completed'] as $s): ?>
            <div class="card sw-summary-card">
                <div class="stat-label"><?= $s ?></div>
                <div class="stat-value"><?= $counts[$s] ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php vr_render_schedule_calendar(); ?>

    <div class="vr-table-head">
        <div>
            <div class="vr-section-title" style="margin-bottom:0">Social Worker Requests</div>
            <div class="mini">Review, approve, schedule, and monitor municipal vehicle support.</div>
        </div>
        <div class="mini">Showing <?= count($requests) ?> of <?= $total ?><?= $filtering ? ' matching' : '' ?> requests</div>
    </div>

    <form method="get" class="vr-filters" id="vrFilters">
        <label class="sw-search vr-search">
            <span aria-hidden="true"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg></span>
            <input type="search" name="q" value="<?= vr_h($f['q']) ?>" placeholder="Search request ID, requester, or barangay" maxlength="100">
        </label>
        <select name="status" onchange="this.form.submit()" aria-label="Filter by status">
            <option value="">All statuses</option>
            <?php foreach (VR_STATUSES as $s): ?><option <?= $f['status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
        </select>
        <select name="purpose" onchange="this.form.submit()" aria-label="Filter by purpose">
            <option value="">All purposes</option>
            <?php foreach (vr_filter_purposes() as $p): ?><option <?= $f['purpose'] === $p ? 'selected' : '' ?>><?= vr_h($p) ?></option><?php endforeach; ?>
        </select>
        <input type="date" name="date" data-allow-future value="<?= vr_h($f['date']) ?>" onchange="this.form.submit()" aria-label="Filter by requested date" title="Requested date">
        <?php if ($filtering): ?><a class="vr-link" href="vehicle-requests.php">Clear</a><?php endif; ?>
    </form>

    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Requested by</th>
                        <th>Barangay</th>
                        <th>Purpose</th>
                        <th>Passenger Name</th>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Vehicle Number</th>
                        <th>Status</th>
                        <th class="vr-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$requests): ?>
                        <tr><td colspan="9" class="empty"><?= $totalAll === 0 ? 'No vehicle requests have been submitted yet.' : 'No requests match your filters.' ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($requests as $r): ?>
                        <tr>
                            <td>
                                <strong><?= vr_h($r['requester_name'] ?: 'Unknown user') ?></strong>
                            </td>
                            <td><?= vr_h($r['barangay']) ?></td>
                            <td><?= vr_h($r['purpose']) ?></td>
                            <td><?= $r['passenger_name'] ? vr_h($r['passenger_name']) : '<span class="vr-muted">—</span>' ?></td>
                            <td><?= vr_h(vr_date($r['requested_date'], 'j M Y')) ?></td>
                            <td><?= vr_h(vr_time12($r['requested_time'])) ?></td>
                            <td><?= vr_vehicle_label($r) !== '' ? vr_h(vr_vehicle_label($r)) : '<span class="vr-muted">—</span>' ?></td>
                            <td><?= vr_status_badge($r['status']) ?></td>
                            <td class="vr-right"><button class="btn btn-dark-sm" onclick="openModal('manageVehicle-<?= (int) $r['request_id'] ?>')">Manage</button></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="vr-pager">
            <?php if ($page > 1): ?><a class="btn btn-light" href="<?= vr_h(vr_url($f, ['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
            <span class="mini">Page <?= $page ?> of <?= $totalPages ?></span>
            <?php if ($page < $totalPages): ?><a class="btn btn-light" href="<?= vr_h(vr_url($f, ['page' => $page + 1])) ?>">Next</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Manage modals -->
<?php foreach ($modalRows as $r):
    $mid      = 'manageVehicle-' . (int) $r['request_id'];
    $status   = $r['status'];
    $editable = in_array($status, VR_ACTIVE_STATUSES, true);
    $rDate    = substr($r['requested_date'], 0, 10);
    $ended    = $editable && vr_slot_ended($rDate, $r['requested_time']);
    $taken    = $editable ? vr_find_overlap($rDate, $r['requested_time'], VR_TAKEN_STATUSES, (int) $r['request_id']) : null;
    $current  = $r['vehicle_number'] !== null ? (int) $r['vehicle_number'] : null;
    $vehicleDown = $editable && $current !== null && ($fleet[$current]['status'] ?? '') !== 'Available';
    $mustWait = $status === 'Pending' && $pendingDue && $rDate > vr_today()->format('Y-m-d');
    $notice   = null;
    if ($ended)           $notice = $status === 'Scheduled' ? 'The trip time is over. Mark it completed, or reject it if the trip did not happen.' : 'The schedule has passed. This request can only be rejected.';
    elseif ($taken)       $notice = "This date and time is already approved for {$taken['request_code']}. It cannot be approved again.";
    elseif ($vehicleDown) $notice = sprintf('MD-%02d is no longer available. Choose another vehicle and click Change vehicle.', $current);
    elseif ($mustWait)    $notice = 'Decide the pending requests that are already due before approving this one.';
    $blocked  = ($status !== 'Scheduled' && ($ended || $taken || $mustWait || ($status === 'Approved' && $vehicleDown)));
    $primary  = ['Pending' => ['approve', 'Approve'], 'Approved' => ['schedule', 'Schedule'], 'Scheduled' => ['complete', 'Mark completed']][$status] ?? null;
?>
    <div id="<?= $mid ?>" class="modal">
        <div class="modal-box vr-modal">
            <div class="modal-head">
                <div>
                    <h2>Manage Vehicle Request</h2>
                    <div class="mini"><?= vr_h($r['requester_name'] ?: 'Unknown user') ?> · Brgy. <?= vr_h($r['barangay']) ?> · <?= vr_h($r['request_code']) ?></div>
                </div>
                <button type="button" class="icon-btn" onclick="closeModal('<?= $mid ?>')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>

            <form method="post" class="vr-form">
                <input type="hidden" name="action" value="review">
                <input type="hidden" name="request_id" value="<?= (int) $r['request_id'] ?>">
                <?= vr_csrf_field() ?>
                <?php foreach (['q', 'status', 'purpose', 'date'] as $k): if ($f[$k] !== ''): ?>
                    <input type="hidden" name="<?= $k ?>" value="<?= vr_h($f[$k]) ?>">
                <?php endif; endforeach; ?>
                <input type="hidden" name="page" value="<?= (int) $page ?>">

                <div class="field full">
                    <label>Vehicle Number</label>
                    <?php if ($editable): ?>
                        <select name="vehicle_number">
                            <option value="">Select vehicle</option>
                            <?php foreach ($fleet as $n => $v): $ok = $v['status'] === 'Available'; ?>
                                <option value="<?= $n ?>" <?= $ok ? '' : 'disabled' ?> <?= $ok && $current === $n ? 'selected' : '' ?>><?= vr_h(sprintf('MD-%02d', $n) . ' · ' . $v['status']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <div class="vr-readonly"><?= vr_vehicle_label($r) !== '' ? vr_h(vr_vehicle_label($r)) : '<span class="vr-muted">None</span>' ?></div>
                    <?php endif; ?>
                </div>
                <?php if ($notice): ?><div class="vr-notice is-warning full"><?= vr_h($notice) ?></div><?php endif; ?>
                <div class="field full"><label>Purpose</label><div class="vr-readonly"><?= vr_h($r['purpose']) ?></div></div>
                <div class="field"><label>Passenger name</label><div class="vr-readonly"><?= $r['passenger_name'] ? vr_h($r['passenger_name']) : '<span class="vr-muted">—</span>' ?></div></div>
                <div class="field"><label>Hospital</label><div class="vr-readonly"><?= $r['hospital_name'] ? vr_h($r['hospital_name']) : '<span class="vr-muted">—</span>' ?></div></div>
                <div class="field full"><label>Requested date</label><div class="vr-readonly"><?= vr_h(vr_date($r['requested_date'], 'j M Y')) ?></div></div>
                <div class="field full"><label>Requested time</label><div class="vr-readonly"><?= vr_h(vr_time12($r['requested_time'])) ?></div></div>
                <div class="field full"><label>Notes</label><div class="vr-readonly vr-notes"><?= $r['notes'] ? vr_h($r['notes']) : '<span class="vr-muted">No notes</span>' ?></div></div>
                <?php if ($status === 'Cancelled'): ?>
                    <div class="field full"><label>Cancelled by the Social Worker</label><div class="vr-readonly vr-notes"><?= !empty($r['cancel_reason']) ? vr_h($r['cancel_reason']) : '<span class="vr-muted">No reason given</span>' ?></div></div>
                <?php endif; ?>

                <div class="actions">
                    <?php if ($editable): ?>
                        <button type="submit" name="decision" value="reject" formnovalidate class="btn btn-reject" data-confirm="Reject <?= vr_h($r['request_code']) ?>?" data-confirm-title="Reject request" data-confirm-ok="Reject" data-confirm-style="danger">Reject</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-light" onclick="closeModal('<?= $mid ?>')"><?= $primary ? 'Cancel' : 'Close' ?></button>
                    <?php if (in_array($status, ['Approved', 'Scheduled'], true) && !$ended): ?>
                        <button type="submit" name="decision" value="reassign" class="btn btn-light">Change vehicle</button>
                    <?php endif; ?>
                    <?php if ($primary): ?>
                        <button type="submit" name="decision" value="<?= $primary[0] ?>" class="btn btn-primary" <?= $blocked ? 'disabled' : '' ?>><?= $primary[1] ?></button>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<?php page_end(); ?>
