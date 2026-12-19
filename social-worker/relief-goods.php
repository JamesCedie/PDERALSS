<?php
require_once '../includes/access.php'; require_page_access(); require '../includes/layout.php';
require_once '../includes/relief.php';
rg_ensure_tables();

// A Social Worker sees the relief goods inventory and what the MD Officer sent to their assigned barangay,
// and confirms what actually arrived.
$currentUser = db_user_with_barangay($_SESSION['user']['id'] ?? null);
$barangayId  = (int) ($currentUser['barangay_id'] ?? 0);
$barangay    = trim((string) ($currentUser['barangay'] ?? ''));

// ── POST: confirm received goods (POST → redirect → GET) ────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!md_csrf_valid()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'confirm' && $barangayId > 0) {
        [$ok, $msg] = rg_verify_delivery((int) ($_POST['distribution_id'] ?? 0), $barangayId, $_POST, (string) ($_SESSION['user']['id'] ?? ''));
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
    }
    header('Location: ' . rg_url(rg_filters(['page' => $_POST['page'] ?? 1]), ['spage' => (int) ($_POST['spage'] ?? 1)]));
    exit;
}

$GLOBALS['page_updated_only'] = true;
page_start('Relief Goods', 'Social Work Officer · Relief goods inventory and goods received from MD');

$successMsg = $_SESSION['flash_success'] ?? null;
$errorMsg   = $_SESSION['flash_error'] ?? null;
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Municipal inventory (read-only): Received - Distributed = Left
$inv       = rg_inventory();
$sum       = rg_inventory_summary($inv);
$materials = array_filter($inv, static fn($x) => $x['item'] === 'Materials');
[$stockRows, $stockTotal, $spage, $stockPages] = rg_stock_list((int) ($_GET['spage'] ?? 1));

$totals = $rows = [];
$total = 0; $page = 1; $totalPages = 1;
$f = rg_filters(['page' => $_GET['page'] ?? 1]);
if ($barangayId > 0) {
    $totals = rg_received_totals($barangayId);   // only what this barangay confirmed receiving
    [$rows, $total, $page, $totalPages] = rg_list($f, $barangayId);
}
?>

<div class="rg-page vr-page">

    <?php if ($successMsg): ?><div class="alert alert-success rg-alert"><?= md_h($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg): ?><div class="alert alert-danger rg-alert"><?= md_h($errorMsg) ?></div><?php endif; ?>

    <div class="rg-sw-meta">
        <div>Assigned Barangay: <strong><?= $barangay !== '' ? md_h($barangay) : '—' ?></strong></div>
        <div class="rg-sw-source">Source: Municipal Disaster Office (MD)</div>
    </div>

    <h2 class="rg-section-title">Relief Goods Inventory</h2>
    <div class="mini" style="margin:-6px 0 12px">What the MD Office received, how much it has distributed to barangays, and how much is left.</div>
    <div class="grid g3 mb">
        <?php foreach ($sum as $item => $t): ?>
            <div class="card sw-summary-card">
                <div class="stat-label"><?= md_h($item) ?> · Left in stock</div>
                <div class="stat-value"><?= md_h(rg_value_label($item, $t['left'], true)) ?></div>
                <div class="mini">Received <strong><?= md_h(rg_value_label($item, $t['received'])) ?></strong> · Distributed <strong><?= md_h(rg_value_label($item, $t['distributed'])) ?></strong></div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($materials): ?>
        <div class="sw-data-table mb">
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Material</th><th>Received</th><th>Distributed</th><th>Left</th></tr></thead>
                    <tbody>
                        <?php foreach ($materials as $m): ?>
                            <tr>
                                <td><strong><?= md_h($m['name']) ?></strong></td>
                                <td><?= md_h(rg_value_label('Materials', $m['received'], true)) ?></td>
                                <td><?= md_h(rg_value_label('Materials', $m['distributed'], true)) ?></td>
                                <td><?= md_h(rg_value_label('Materials', $m['left'], true)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($barangayId === 0): ?>
        <div class="alert alert-danger rg-alert" data-inline>Your account has no barangay assigned. Please contact an MDRRMO Officer.</div>
    <?php else: ?>

        <h2 class="rg-section-title">Received by Your Barangay</h2>
        <div class="mini" style="margin:-6px 0 12px">Only goods you confirmed as received are counted here.</div>
        <div class="grid g3 mb">
            <?php foreach ($totals as $item => $t): ?>
                <div class="card sw-summary-card">
                    <div class="stat-label"><?= md_h($item) ?></div>
                    <div class="stat-value"><?= md_h(rg_value_label($item, $t['value'], true)) ?></div>
                    <?php if ($t['awaiting'] > 0): ?><div class="mini"><?= (int) $t['awaiting'] ?> awaiting your confirmation</div><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="vr-table-head">
            <div>
                <div class="vr-section-title" style="margin-bottom:0">Relief Goods Received from MD</div>
                <div class="mini">Deliveries to <?= md_h(rg_brgy_label($barangay)) ?>. Confirm the amount that actually arrived once a delivery is In Transit or Completed.</div>
            </div>
        </div>

        <div class="sw-data-table">
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Item</th>
                            <th>No. of Recipients</th>
                            <th>Date</th>
                            <th>Time of Day</th>
                            <th>Distributed By</th>
                            <th>Status</th>
                            <th>Confirmation</th>
                            <th class="vr-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$rows): ?>
                            <tr><td colspan="8" class="empty">No relief goods have been distributed to your barangay yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($rows as $r): ?>
                            <?php $vs = rg_verify_state($r); $vv = rg_verified_value($r); $cash = $r['item'] === 'Cash Assistance'; ?>
                            <tr>
                                <td><?= md_h($r['item']) ?><div class="mini"><?= md_h(rg_detail($r)) ?></div></td>
                                <td><?= number_format((int) $r['recipients']) ?></td>
                                <td><?= md_h(rg_date_label($r['date_released'])) ?></td>
                                <td><?= md_h(rg_time_label($r['distribution_time'] ?? '')) ?></td>
                                <td>
                                    <?php if ($r['distributor'] !== null && $r['distributor'] !== ''): ?>
                                        <strong><?= md_h($r['distributor']) ?></strong>
                                        <div class="mini">MD Officer</div>
                                    <?php else: ?>
                                        <span class="vr-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= status_badge($r['status']) ?></td>
                                <td>
                                    <?php if ($vs !== ''): ?>
                                        <?= status_badge($vs) ?>
                                        <?php if ($vv !== null): ?><div class="mini">Received <?= md_h(rg_value_label($r['item'], $vv, true)) ?></div><?php endif; ?>
                                        <?php if (!empty($r['verify_note'])): ?><div class="mini"><?= md_h($r['verify_note']) ?></div><?php endif; ?>
                                    <?php else: ?><span class="vr-muted">—</span><?php endif; ?>
                                </td>
                                <td class="vr-right">
                                    <?php if ($vs !== ''): ?>
                                        <button type="button" class="btn btn-dark-sm" onclick="rgConfirm(this)" data-row="<?= md_h(json_encode([
                                            'id'      => (int) $r['distribution_id'],
                                            'label'   => $r['item'] . ': ' . rg_detail($r),
                                            'cash'    => $cash,
                                            'sent'    => $cash ? number_format(rg_row_value($r), 2, '.', '') : (string) (int) rg_row_value($r),
                                            'current' => $vv === null ? null : ($cash ? number_format($vv, 2, '.', '') : (string) (int) $vv),
                                            'note'    => (string) ($r['verify_note'] ?? ''),
                                        ], JSON_UNESCAPED_UNICODE)) ?>"><?= $vv === null ? 'Confirm Received' : 'Update' ?></button>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php if ($total > 0): ?>
            <div class="mini" style="margin-top:10px">Showing <?= $totalPages === 1 ? 'all ' . $total : count($rows) . ' of ' . $total ?> distribution<?= $total === 1 ? '' : 's' ?> &middot; Status is updated by MD</div>
        <?php endif; ?>

        <?php if ($totalPages > 1): ?>
            <div class="vr-pager">
                <?php if ($page > 1): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page - 1, 'spage' => $spage])) ?>">Previous</a><?php endif; ?>
                <span class="mini">Page <?= $page ?> of <?= $totalPages ?></span>
                <?php if ($page < $totalPages): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page + 1, 'spage' => $spage])) ?>">Next</a><?php endif; ?>
            </div>
        <?php endif; ?>

        <div id="confirmModal" class="modal rg-modal-overlay" onclick="if(event.target===this)closeModal('confirmModal')">
            <div class="modal-box rg-modal" role="dialog" aria-modal="true" aria-labelledby="confirmTitle">
                <div class="rg-modal-head">
                    <h3 id="confirmTitle">Confirm Received Goods</h3>
                    <button type="button" class="rg-close" onclick="closeModal('confirmModal')" aria-label="Close">
                        <svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
                    </button>
                </div>
                <form method="post" action="relief-goods.php">
                    <?= md_csrf_field() ?>
                    <input type="hidden" name="action" value="confirm">
                    <input type="hidden" name="distribution_id" id="cfId" value="">
                    <input type="hidden" name="page" value="<?= $page ?>">
                    <input type="hidden" name="spage" value="<?= $spage ?>">
                    <div class="rg-form">
                        <div class="rg-field rg-full"><div class="mini">Sent by MD</div><strong id="cfSent"></strong></div>
                        <div class="rg-field rg-full">
                            <label for="cfValue" id="cfLabel">Amount received</label>
                            <input id="cfValue" name="confirmed" required autocomplete="off">
                        </div>
                        <div class="rg-field rg-full">
                            <label for="cfNote">Note (optional)</label>
                            <input id="cfNote" name="note" maxlength="255" placeholder="e.g. 10 packs damaged on delivery">
                        </div>
                    </div>
                    <div class="actions">
                        <button type="button" class="btn btn-light" onclick="closeModal('confirmModal')">Cancel</button>
                        <button class="btn btn-primary rg-submit">Confirm</button>
                    </div>
                </form>
            </div>
        </div>

    <?php endif; ?>

    <div class="vr-table-head" style="margin-top:22px">
        <div>
            <div class="vr-section-title" style="margin-bottom:0">Stock Received by MD</div>
            <div class="mini">Goods that came into the MDRRMO office. Records are maintained by the MD Office.</div>
        </div>
        <div class="mini"><?= $stockTotal ?> stock entr<?= $stockTotal === 1 ? 'y' : 'ies' ?></div>
    </div>
    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>ID</th><th>Item</th><th>Source</th><th>Date Received</th></tr></thead>
                <tbody>
                    <?php if (!$stockRows): ?><tr><td colspan="4" class="empty">No stock has been recorded yet.</td></tr><?php endif; ?>
                    <?php foreach ($stockRows as $r): ?>
                        <tr>
                            <td class="rg-id"><?= md_h($r['stock_code'] ?: 'RS-' . str_pad((string) $r['stock_id'], 3, '0', STR_PAD_LEFT)) ?></td>
                            <td><?= md_h($r['item']) ?><div class="mini"><?= md_h(rg_detail($r)) ?></div></td>
                            <td><?= md_h($r['source']) ?><?php if (!empty($r['note'])): ?><div class="mini"><?= md_h($r['note']) ?></div><?php endif; ?></td>
                            <td><?= md_h(rg_date_label($r['date_received'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($stockPages > 1): ?>
        <div class="vr-pager">
            <?php if ($spage > 1): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page, 'spage' => $spage - 1])) ?>">Previous</a><?php endif; ?>
            <span class="mini">Page <?= $spage ?> of <?= $stockPages ?></span>
            <?php if ($spage < $stockPages): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page, 'spage' => $spage + 1])) ?>">Next</a><?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<script>
// Confirm Received popup: the Social Worker types what actually arrived (prefilled with what MD sent).
function rgConfirm(btn) {
    var d = JSON.parse(btn.getAttribute('data-row'));
    var v = document.getElementById('cfValue');
    document.getElementById('cfId').value = d.id;
    document.getElementById('cfSent').textContent = d.label;
    document.getElementById('cfLabel').textContent = d.cash ? 'Amount received (₱ pesos)' : 'Quantity received';
    v.type = d.cash ? 'text' : 'number';
    v.inputMode = d.cash ? 'decimal' : 'numeric';
    if (d.cash) { v.removeAttribute('min'); v.removeAttribute('step'); v.setAttribute('pattern', '\\d{1,9}(\\.\\d{1,2})?'); }
    else { v.removeAttribute('pattern'); v.min = '0'; v.max = '1000000'; v.step = '1'; }
    v.value = d.current !== null ? d.current : d.sent;
    document.getElementById('cfNote').value = d.note || '';
    openModal('confirmModal');
}
</script>

<?php page_end(); ?>
