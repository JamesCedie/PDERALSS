<?php
require_once '../includes/access.php'; require_page_access();
require_once '../includes/vehicle.php';

if (($_SESSION['user']['role'] ?? '') !== 'MDRRMO Officer') {
    http_response_code(403);
    exit('Access denied.');
}
vr_ensure_table();

/** Approved / scheduled trips from today onward that use each vehicle. */
function vm_upcoming(): array
{
    $out = [];
    foreach (vr_rows(
        "SELECT vehicle_number, request_code, requested_date::text AS d, to_char(requested_time, 'HH24:MI') AS t
         FROM vehicle_requests
         WHERE status IN ('Approved','Scheduled') AND vehicle_number IS NOT NULL AND requested_date >= ?
         ORDER BY requested_date, requested_time",
        [vr_today()->format('Y-m-d')]
    ) as $r) $out[(int) $r['vehicle_number']][] = $r;
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $number  = filter_var($_POST['vehicle_number'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 9]]);
    $status  = (string) ($_POST['status'] ?? '');
    $remarks = trim((string) ($_POST['remarks'] ?? ''));

    if (!vr_csrf_valid()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
    } elseif ($number === false || !in_array($status, VR_VEHICLE_STATUSES, true) || mb_strlen($remarks) > 200) {
        $_SESSION['flash_error'] = 'Please check the vehicle details.';
    } else {
        db_update('vehicles', [
            'status'     => $status,
            'remarks'    => $remarks !== '' ? $remarks : null,
            'updated_by' => (string) ($_SESSION['user']['id'] ?? ''),
            'updated_at' => gmdate('c'),
        ], 'vehicle_number = ?', [$number]);
        $msg = sprintf('MD-%02d is now %s.', $number, $status);
        $affected = vm_upcoming()[$number] ?? [];
        if ($status !== 'Available' && $affected) {
            $msg .= ' Reassign or reject its upcoming trips: ' . implode(', ', array_column($affected, 'request_code')) . '.';
        }
        $_SESSION['flash_success'] = $msg;
    }
    header('Location: vehicle-management.php');
    exit;
}

require '../includes/layout.php';
page_start('Vehicle Management', 'Municipal Disaster Officer · Fleet status and availability');

$successMsg = $_SESSION['flash_success'] ?? null;
$errorMsg   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$fleet    = vr_vehicles();
$upcoming = vm_upcoming();
$counts   = array_count_values(array_column($fleet, 'status'));
?>
<div class="vr-page">
    <?php if ($successMsg): ?><div class="alert alert-success mb"><?= vr_h($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg): ?><div class="alert alert-danger mb"><?= vr_h($errorMsg) ?></div><?php endif; ?>

    <div class="grid g4 md-stats">
        <div class="card sw-summary-card"><div class="stat-label">Total vehicles</div><div class="stat-value"><?= count($fleet) ?></div></div>
        <?php foreach (VR_VEHICLE_STATUSES as $s): ?>
            <div class="card sw-summary-card"><div class="stat-label"><?= $s ?></div><div class="stat-value"><?= $counts[$s] ?? 0 ?></div></div>
        <?php endforeach; ?>
    </div>

    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Vehicle</th><th>Upcoming trips</th><th>Status</th><th>Remarks</th><th class="vr-right">Action</th></tr></thead>
                <tbody>
                    <?php foreach ($fleet as $n => $v): $form = 'veh-' . $n; ?>
                        <tr>
                            <td><strong><?= sprintf('MD-%02d', $n) ?></strong></td>
                            <td class="vr-wrap">
                                <?php if (empty($upcoming[$n])): ?><span class="vr-muted">None</span><?php endif; ?>
                                <?php foreach ($upcoming[$n] ?? [] as $t): ?><div><?= vr_h($t['request_code'] . ' · ' . vr_date($t['d'], 'j M') . ' ' . vr_time12($t['t'])) ?></div><?php endforeach; ?>
                            </td>
                            <td>
                                <select name="status" form="<?= $form ?>" aria-label="Status">
                                    <?php foreach (VR_VEHICLE_STATUSES as $s): ?><option <?= $v['status'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
                                </select>
                            </td>
                            <td><input type="text" name="remarks" form="<?= $form ?>" maxlength="200" value="<?= vr_h($v['remarks'] ?? '') ?>" placeholder="e.g. Engine repair" aria-label="Remarks"></td>
                            <td class="vr-right">
                                <form method="post" id="<?= $form ?>">
                                    <?= vr_csrf_field() ?>
                                    <input type="hidden" name="vehicle_number" value="<?= $n ?>">
                                    <button type="submit" class="btn btn-primary">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php page_end(); ?>
