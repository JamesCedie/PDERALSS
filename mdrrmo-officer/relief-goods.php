<?php
require_once '../includes/access.php'; require_page_access(); require '../includes/layout.php';
require_once '../includes/relief.php';
rg_ensure_tables();

// ── POST actions (POST → redirect → GET) ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = (string) ($_POST['action'] ?? '');
    $backTo  = rg_url(rg_filters(['q' => $_POST['q'] ?? '', 'date' => $_POST['date'] ?? '', 'status' => $_POST['f_status'] ?? '', 'page' => $_POST['page'] ?? 1]));

    if (!md_csrf_valid()) {
        $_SESSION['flash_error'] = 'Your session expired. Please try again.';
    } elseif ($action === 'distribute') {
        [$ok, $msg] = rg_record_distribution($_POST, (string) ($_SESSION['user']['id'] ?? ''));
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
        if (!$ok) $_SESSION['rg_old'] = array_intersect_key($_POST, array_flip(['barangay', 'item', 'recipients', 'quantity', 'amount', 'material_name', 'date_released', 'distribution_time', 'description', 'received_by']));
        $backTo = 'relief-goods.php';
    } elseif ($action === 'update') {
        $editId = (int) ($_POST['distribution_id'] ?? 0);
        [$ok, $msg] = rg_update_distribution($editId, $_POST);
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
        if (!$ok) $_SESSION['rg_old'] = array_intersect_key($_POST, array_flip(['distribution_id', 'barangay', 'item', 'recipients', 'quantity', 'amount', 'material_name', 'date_released', 'distribution_time', 'description', 'received_by']));
    } elseif ($action === 'receive_stock') {
        [$ok, $msg] = rg_record_stock($_POST, (string) ($_SESSION['user']['id'] ?? ''));
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
        if (!$ok) $_SESSION['rg_old_stock'] = array_intersect_key($_POST, array_flip(['item', 'quantity', 'amount', 'material_name', 'source', 'date_received', 'note']));
        $backTo = 'relief-goods.php';
    } elseif ($action === 'remove_stock') {
        [$ok, $msg] = rg_remove_stock((int) ($_POST['stock_id'] ?? 0));
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
        $backTo = 'relief-goods.php';
    } elseif ($action === 'set_status') {
        [$ok, $msg] = rg_set_status((int) ($_POST['distribution_id'] ?? 0), (string) ($_POST['status'] ?? ''));
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $msg;
    }
    header('Location: ' . $backTo);
    exit;
}

$GLOBALS['page_updated_only'] = true;
page_start('Relief Goods & Resource Allocation');

$successMsg = $_SESSION['flash_success'] ?? null;
$errorMsg   = $_SESSION['flash_error'] ?? null;
$old        = $_SESSION['rg_old'] ?? [];
$oldStock   = $_SESSION['rg_old_stock'] ?? [];
unset($_SESSION['flash_success'], $_SESSION['flash_error'], $_SESSION['rg_old'], $_SESSION['rg_old_stock']);

// Inventory: Received (stock in) - Distributed (sent to barangays) = Left
$inv         = rg_inventory();
$sum         = rg_inventory_summary($inv);
$materials   = array_filter($inv, static fn($x) => $x['item'] === 'Materials');
$short       = array_keys(array_filter($sum, static fn($x) => $x['left'] < -0.0001));
$stockLeft   = [];
foreach ($inv as $k => $x) $stockLeft[$k] = rg_value_label($x['item'], max(0, $x['left']), true);
[$stockRows, $stockTotal, $spage, $stockPages] = rg_stock_list((int) ($_GET['spage'] ?? 1));
$brgySummary = rg_barangay_summary();
$f = rg_filters($_GET);
[$rows, $total, $page, $totalPages] = rg_list($f);
$totalAll  = (int) db_query('SELECT COUNT(*) FROM relief_distributions')->fetchColumn();
$filtering = $f['q'] !== '' || $f['status'] !== '' || $f['date'] !== '';
$today   = today_ph();
$oldDist = $errorMsg ? $old : [];   // after a failed save, reopen the popup with what was typed
?>

<div class="rg-page vr-page">

    <?php if ($successMsg): ?><div class="alert alert-success rg-alert"><?= md_h($successMsg) ?></div><?php endif; ?>
    <?php if ($errorMsg): ?><div class="alert alert-danger rg-alert"><?= md_h($errorMsg) ?></div><?php endif; ?>

    <div class="page-head rg-head">
        <h2 class="rg-title">Relief Goods &amp; Resource Allocation</h2>
        <div class="md-map-actions">
            <button type="button" class="btn btn-light rg-add" onclick="rsNew()">Receive Goods</button>
            <button type="button" class="btn btn-primary rg-add" onclick="rgNew()">Distribute Goods</button>
        </div>
    </div>

    <?php if ($short): ?>
        <div class="alert alert-danger rg-alert">The stock received is lower than what was already distributed for <?= md_h(implode(', ', $short)) ?>. Use “Receive Goods” to record your stock (include goods already sent, for example as an “Opening balance”).</div>
    <?php endif; ?>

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
        <div class="vr-table-head">
            <div>
                <div class="vr-section-title" style="margin-bottom:0">Materials Inventory</div>
                <div class="mini">Each material is counted separately.</div>
            </div>
        </div>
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

    <div class="vr-table-head">
        <div>
            <div class="vr-section-title" style="margin-bottom:0">Distribution Records</div>
            <div class="mini">Record, update, and monitor relief goods released to barangays.</div>
        </div>
        <div class="mini">Showing <?= count($rows) ?> of <?= $total ?><?= $filtering ? ' matching' : '' ?> distributions</div>
    </div>

    <form method="get" class="vr-filters" id="rgFilters">
        <label class="sw-search vr-search">
            <span aria-hidden="true"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg></span>
            <input type="search" name="q" value="<?= md_h($f['q']) ?>" placeholder="Search distribution ID, barangay, item, or recipient" maxlength="100">
        </label>
        <select name="status" onchange="this.form.submit()" aria-label="Filter by status">
            <option value="">All statuses</option>
            <?php foreach (RG_STATUSES as $s): ?><option <?= $f['status'] === $s ? 'selected' : '' ?>><?= md_h($s) ?></option><?php endforeach; ?>
        </select>
        <input type="date" name="date" max="<?= $today ?>" value="<?= md_h($f['date']) ?>" onchange="this.form.submit()" aria-label="Filter by distribution date" title="Distribution date">
        <?php if ($filtering): ?><a class="vr-link" href="relief-goods.php">Clear</a><?php endif; ?>
    </form>

    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Brgy</th>
                        <th>Item</th>
                        <th>No. of Recipients</th>
                        <th>Date</th>
                        <th>Time of Day</th>
                        <th>Received By</th>
                        <th>Status</th>
                        <th>Confirmation</th>
                        <th class="vr-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$rows): ?>
                        <tr><td colspan="9" class="empty"><?= $totalAll === 0 ? 'No distributions recorded yet. Click “Distribute Goods” to add the first one.' : 'No distributions match your filters.' ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><strong><?= md_h(rg_brgy_label($r['barangay'])) ?></strong></td>
                            <td><?= md_h($r['item']) ?><div class="mini"><?= md_h(rg_detail($r)) ?></div></td>
                            <td><?= number_format((int) $r['recipients']) ?></td>
                            <td><?= md_h(rg_date_label($r['date_released'])) ?></td>
                            <td><?= md_h(rg_time_label($r['distribution_time'] ?? '')) ?></td>
                            <td><?= $r['received_by'] ? md_h($r['received_by']) : '<span class="vr-muted">—</span>' ?></td>
                            <td>
                                <form method="post" action="relief-goods.php" class="rg-status-form">
                                    <?= md_csrf_field() ?>
                                    <input type="hidden" name="action" value="set_status">
                                    <input type="hidden" name="distribution_id" value="<?= (int) $r['distribution_id'] ?>">
                                    <input type="hidden" name="page" value="<?= $page ?>">
                                    <input type="hidden" name="f_status" value="<?= md_h($f['status']) ?>">
                                    <input type="hidden" name="q" value="<?= md_h($f['q']) ?>">
                                    <input type="hidden" name="date" value="<?= md_h($f['date']) ?>">
                                    <select name="status" class="rg-status" onchange="this.form.submit()" aria-label="Status for <?= md_h(rg_brgy_label($r['barangay'])) ?>, <?= md_h($r['item']) ?>">
                                        <?php foreach (RG_STATUSES as $s): ?>
                                            <option value="<?= md_h($s) ?>" <?= $r['status'] === $s ? 'selected' : '' ?>><?= md_h($s) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <noscript><button class="btn btn-light">Save</button></noscript>
                                </form>
                            </td>
                            <td>
                                <?php $vs = rg_verify_state($r); $vv = rg_verified_value($r); ?>
                                <?php if ($vs !== ''): ?>
                                    <?= status_badge($vs) ?>
                                    <?php if ($vs === 'Discrepancy'): ?><div class="mini">Brgy confirmed <?= md_h(rg_value_label($r['item'], $vv, true)) ?> of <?= md_h(rg_value_label($r['item'], rg_row_value($r), true)) ?></div><?php endif; ?>
                                    <?php if (!empty($r['verify_note'])): ?><div class="mini"><?= md_h($r['verify_note']) ?></div><?php endif; ?>
                                <?php else: ?><span class="vr-muted">—</span><?php endif; ?>
                            </td>
                            <td class="vr-right">
                                <button type="button" class="btn btn-dark-sm" onclick="rgEdit(this)" data-row="<?= md_h(json_encode([
                                    'distribution_id'   => (int) $r['distribution_id'],
                                    'barangay'          => $r['barangay'],
                                    'item'              => $r['item'],
                                    'recipients'        => (int) $r['recipients'],
                                    'quantity'          => $r['quantity'],
                                    'amount'            => $r['amount'] !== null ? rtrim(rtrim((string) $r['amount'], '0'), '.') : '',
                                    'material_name'     => $r['material_name'],
                                    'date_released'     => substr((string) $r['date_released'], 0, 10),
                                    'distribution_time' => $r['distribution_time'] ? substr((string) $r['distribution_time'], 0, 5) : '',
                                    'description'       => $r['description'],
                                    'received_by'       => $r['received_by'],
                                ], JSON_UNESCAPED_UNICODE)) ?>" aria-label="Edit distribution for <?= md_h(rg_brgy_label($r['barangay'])) ?>, <?= md_h($r['item']) ?>">Edit</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="vr-pager">
            <?php if ($page > 1): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
            <span class="mini">Page <?= $page ?> of <?= $totalPages ?></span>
            <?php if ($page < $totalPages): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['page' => $page + 1])) ?>">Next</a><?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="vr-table-head" style="margin-top:22px">
        <div>
            <div class="vr-section-title" style="margin-bottom:0">Barangay Received Goods</div>
            <div class="mini">What each barangay was sent and what its Social Worker confirmed received.</div>
        </div>
    </div>
    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Brgy</th><th>Item</th><th>Distributed</th><th>Confirmed Received</th><th>Status</th></tr></thead>
                <tbody>
                    <?php if (!$brgySummary): ?><tr><td colspan="5" class="empty">Nothing has been distributed to a barangay yet.</td></tr><?php endif; ?>
                    <?php foreach ($brgySummary as $b): ?>
                        <tr>
                            <td><strong><?= md_h(rg_brgy_label($b['barangay'])) ?></strong></td>
                            <td><?= md_h($b['item']) ?></td>
                            <td><?= md_h(rg_value_label($b['item'], $b['sent'], true)) ?></td>
                            <td><?= $b['confirmed'] > 0 || $b['state'] === 'Discrepancy' ? md_h(rg_value_label($b['item'], $b['confirmed'], true)) : '<span class="vr-muted">—</span>' ?></td>
                            <td><?= status_badge($b['state']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="vr-table-head" style="margin-top:22px">
        <div>
            <div class="vr-section-title" style="margin-bottom:0">Stock Received</div>
            <div class="mini">Goods that came into the MDRRMO office. The Social Workers can see this list.</div>
        </div>
        <div class="mini"><?= $stockTotal ?> stock entr<?= $stockTotal === 1 ? 'y' : 'ies' ?></div>
    </div>
    <div class="sw-data-table">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>ID</th><th>Item</th><th>Source</th><th>Date Received</th><th>Recorded By</th><th class="vr-right">Actions</th></tr></thead>
                <tbody>
                    <?php if (!$stockRows): ?><tr><td colspan="6" class="empty">No stock recorded yet. Click “Receive Goods” to enter your current stock first.</td></tr><?php endif; ?>
                    <?php foreach ($stockRows as $r): ?>
                        <tr>
                            <td class="rg-id"><?= md_h($r['stock_code'] ?: 'RS-' . str_pad((string) $r['stock_id'], 3, '0', STR_PAD_LEFT)) ?></td>
                            <td><?= md_h($r['item']) ?><div class="mini"><?= md_h(rg_detail($r)) ?></div></td>
                            <td><?= md_h($r['source']) ?><?php if (!empty($r['note'])): ?><div class="mini"><?= md_h($r['note']) ?></div><?php endif; ?></td>
                            <td><?= md_h(rg_date_label($r['date_received'])) ?></td>
                            <td><?= $r['recorder'] ? md_h($r['recorder']) : '<span class="vr-muted">—</span>' ?></td>
                            <td class="vr-right">
                                <form method="post" action="relief-goods.php" onsubmit="return confirm('Remove this stock entry?')">
                                    <?= md_csrf_field() ?>
                                    <input type="hidden" name="action" value="remove_stock">
                                    <input type="hidden" name="stock_id" value="<?= (int) $r['stock_id'] ?>">
                                    <button class="btn btn-light">Remove</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($stockPages > 1): ?>
        <div class="vr-pager">
            <?php if ($spage > 1): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['spage' => $spage - 1])) ?>">Previous</a><?php endif; ?>
            <span class="mini">Page <?= $spage ?> of <?= $stockPages ?></span>
            <?php if ($spage < $stockPages): ?><a class="btn btn-light" href="<?= md_h(rg_url($f, ['spage' => $spage + 1])) ?>">Next</a><?php endif; ?>
        </div>
    <?php endif; ?>

    <div id="stockModal" class="modal rg-modal-overlay<?= $oldStock ? ' show' : '' ?>" onclick="if(event.target===this)closeModal('stockModal')">
        <div class="modal-box rg-modal rg-modal-wide" role="dialog" aria-modal="true" aria-labelledby="stockModalTitle">
            <div class="rg-modal-head">
                <h3 id="stockModalTitle">Receive Goods</h3>
                <button type="button" class="rg-close" onclick="closeModal('stockModal')" aria-label="Close">
                    <svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <form method="post" action="relief-goods.php">
                <?= md_csrf_field() ?>
                <input type="hidden" name="action" value="receive_stock">
                <div class="rg-form">
                    <div class="rg-field">
                        <label for="rsItem">Item</label>
                        <select id="rsItem" name="item" required>
                            <?php foreach (array_keys(RG_ITEMS) as $it): ?>
                                <option value="<?= md_h($it) ?>" <?= ($oldStock['item'] ?? 'Food Packs') === $it ? 'selected' : '' ?>><?= md_h($it) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rg-field">
                        <label for="rsDate">Date Received</label>
                        <input id="rsDate" name="date_received" type="date" required max="<?= $today ?>" value="<?= md_h($oldStock['date_received'] ?? $today) ?>">
                    </div>
                    <div class="rg-field rg-full">
                        <label for="rsSource">Source</label>
                        <input id="rsSource" name="source" maxlength="150" list="rsSources" placeholder="e.g. NDRRMC, DSWD, Donation, Opening balance" autocomplete="off" required value="<?= md_h($oldStock['source'] ?? '') ?>">
                        <datalist id="rsSources"><?php foreach (RG_SOURCE_HINTS as $h): ?><option value="<?= md_h($h) ?>"><?php endforeach; ?></datalist>
                    </div>
                    <div class="rg-field rg-full rs-item-fields" data-for="Food Packs">
                        <label for="rsPacks">Quantity <span class="rg-unit">(food packs)</span></label>
                        <input id="rsPacks" name="quantity" type="number" inputmode="numeric" min="1" max="<?= RG_MAX_QTY ?>" step="1" value="<?= md_h(($oldStock['item'] ?? 'Food Packs') === 'Food Packs' ? ($oldStock['quantity'] ?? '') : '') ?>">
                    </div>
                    <div class="rg-field rg-full rs-item-fields" data-for="Materials" hidden>
                        <label for="rsMaterial">Material</label>
                        <input id="rsMaterial" name="material_name" maxlength="100" placeholder="e.g. Tarpaulin, blankets, hygiene kits" autocomplete="off" value="<?= md_h($oldStock['material_name'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full rs-item-fields" data-for="Materials" hidden>
                        <label for="rsUnits">Quantity <span class="rg-unit">(units)</span></label>
                        <input id="rsUnits" name="quantity" type="number" inputmode="numeric" min="1" max="<?= RG_MAX_QTY ?>" step="1" value="<?= md_h(($oldStock['item'] ?? '') === 'Materials' ? ($oldStock['quantity'] ?? '') : '') ?>">
                    </div>
                    <div class="rg-field rg-full rs-item-fields" data-for="Cash Assistance" hidden>
                        <label for="rsAmount">Amount <span class="rg-unit">(₱ pesos)</span></label>
                        <input id="rsAmount" name="amount" type="text" inputmode="decimal" pattern="\d{1,9}(\.\d{1,2})?" placeholder="0.00" value="<?= md_h($oldStock['amount'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full">
                        <label for="rsNote">Note (optional)</label>
                        <input id="rsNote" name="note" maxlength="255" value="<?= md_h($oldStock['note'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full"><div class="mini">Entering your current stock for the first time? Include goods you already sent to barangays, and use “Opening balance” as the source.</div></div>
                </div>
                <div class="actions">
                    <button type="button" class="btn btn-light" onclick="closeModal('stockModal')">Cancel</button>
                    <button class="btn btn-primary rg-submit">Save Stock</button>
                </div>
            </form>
        </div>
    </div>

    <div id="reliefModal" class="modal rg-modal-overlay<?= $oldDist ? ' show' : '' ?>" onclick="if(event.target===this)closeModal('reliefModal')">
        <div class="modal-box rg-modal rg-modal-wide" role="dialog" aria-modal="true" aria-labelledby="reliefModalTitle">
            <div class="rg-modal-head">
                <h3 id="reliefModalTitle" data-new="Distribute Relief Goods" data-edit="Edit Distribution">Distribute Relief Goods</h3>
                <button type="button" class="rg-close" onclick="closeModal('reliefModal')" aria-label="Close">
                    <svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
            <form method="post" action="relief-goods.php">
                <?= md_csrf_field() ?>
                <input type="hidden" name="action" id="rgAction" value="distribute">
                <input type="hidden" name="distribution_id" id="rgId" value="<?= md_h($oldDist['distribution_id'] ?? '') ?>">
                <input type="hidden" name="page" value="<?= $page ?>">
                <input type="hidden" name="f_status" value="<?= md_h($f['status']) ?>">
                <input type="hidden" name="q" value="<?= md_h($f['q']) ?>">
                <input type="hidden" name="date" value="<?= md_h($f['date']) ?>">
                <div class="rg-form">
                    <div class="rg-field">
                        <label for="rgBrgy">Brgy</label>
                        <select id="rgBrgy" name="barangay" required>
                            <option value="">Select barangay</option>
                            <?php foreach (brgy_names() as $b): ?>
                                <option value="<?= md_h($b) ?>" <?= strcasecmp((string) ($oldDist['barangay'] ?? ''), $b) === 0 ? 'selected' : '' ?>><?= md_h($b) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rg-field">
                        <label for="rgItem">Item</label>
                        <select id="rgItem" name="item" required>
                            <?php foreach (array_keys(RG_ITEMS) as $it): ?>
                                <option value="<?= md_h($it) ?>" <?= ($oldDist['item'] ?? 'Food Packs') === $it ? 'selected' : '' ?>><?= md_h($it) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rg-field">
                        <label for="rgQty">No. of Recipients</label>
                        <input id="rgQty" name="recipients" type="number" inputmode="numeric" min="1" max="<?= RG_MAX_QTY ?>" step="1" required value="<?= md_h($oldDist['recipients'] ?? '') ?>">
                    </div>
                    <div class="rg-field">
                        <label for="rgDate">Distribution Date</label>
                        <input id="rgDate" name="date_released" type="date" required max="<?= $today ?>" value="<?= md_h($oldDist['date_released'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full">
                        <label for="rgTime">Distribution Time</label>
                        <input id="rgTime" name="distribution_time" type="time" required value="<?= md_h($oldDist['distribution_time'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full rg-item-fields" data-for="Food Packs">
                        <label for="rgPacks">Quantity <span class="rg-unit">(food packs)</span></label>
                        <input id="rgPacks" name="quantity" type="number" inputmode="numeric" min="1" max="<?= RG_MAX_QTY ?>" step="1" value="<?= md_h(($oldDist['item'] ?? 'Food Packs') === 'Food Packs' ? ($oldDist['quantity'] ?? '') : '') ?>">
                    </div>
                    <div class="rg-field rg-full rg-item-fields" data-for="Materials" hidden>
                        <label for="rgMaterial">Material</label>
                        <input id="rgMaterial" name="material_name" maxlength="100" placeholder="e.g. Tarpaulin, blankets, hygiene kits" autocomplete="off" value="<?= md_h($oldDist['material_name'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full rg-item-fields" data-for="Materials" hidden>
                        <label for="rgUnits">Quantity <span class="rg-unit">(units)</span></label>
                        <input id="rgUnits" name="quantity" type="number" inputmode="numeric" min="1" max="<?= RG_MAX_QTY ?>" step="1" value="<?= md_h(($oldDist['item'] ?? '') === 'Materials' ? ($oldDist['quantity'] ?? '') : '') ?>">
                    </div>
                    <div class="rg-field rg-full rg-item-fields" data-for="Cash Assistance" hidden>
                        <label for="rgAmount">Amount <span class="rg-unit">(₱ pesos)</span></label>
                        <input id="rgAmount" name="amount" type="text" inputmode="decimal" pattern="\d{1,9}(\.\d{1,2})?" placeholder="0.00" value="<?= md_h($oldDist['amount'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full"><div class="mini" id="rgLeft"></div></div>
                    <div class="rg-field rg-full">
                        <label for="rgDesc">Description</label>
                        <input id="rgDesc" name="description" maxlength="255" value="<?= md_h($oldDist['description'] ?? '') ?>">
                    </div>
                    <div class="rg-field rg-full">
                        <label for="rgBy">Received By</label>
                        <input id="rgBy" name="received_by" maxlength="150" value="<?= md_h($oldDist['received_by'] ?? '') ?>">
                    </div>
                </div>
                <div class="actions">
                    <button type="button" class="btn btn-light" onclick="closeModal('reliefModal')">Cancel</button>
                    <button class="btn btn-primary rg-submit" id="rgSubmit" data-new="Record Distribution" data-edit="Save Changes">Record Distribution</button>
                </div>
            </form>
        </div>
    </div>

</div>

<script>
// The fields under "Item" change with the chosen item (hidden ones are disabled so they are not submitted).
(function () {
    var sel = document.getElementById('rgItem');
    if (!sel) return;
    var groups = document.querySelectorAll('.rg-item-fields');
    function sync() {
        groups.forEach(function (g) {
            var on = g.getAttribute('data-for') === sel.value;
            g.hidden = !on;
            g.querySelectorAll('input').forEach(function (i) { i.disabled = !on; i.required = on; });
        });
    }
    var STOCK = <?= json_encode($stockLeft, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var leftBox = document.getElementById('rgLeft'), matBox = document.getElementById('rgMaterial');
    function showLeft() {
        var key = sel.value === 'Materials' ? 'Materials|' + matBox.value.trim().toLowerCase() : sel.value;
        leftBox.textContent = (sel.value === 'Materials' && !matBox.value.trim()) ? '' : 'Left in stock: ' + (STOCK[key] || 'none recorded');
    }
    matBox.addEventListener('input', showLeft);
    sel.addEventListener('change', function () { sync(); showLeft(); });
    sync();
    showLeft();

    var form = document.querySelector('#reliefModal form');
    var title = document.getElementById('reliefModalTitle');
    var submit = document.getElementById('rgSubmit');
    function mode(edit) {
        document.getElementById('rgAction').value = edit ? 'update' : 'distribute';
        title.textContent = title.getAttribute(edit ? 'data-edit' : 'data-new');
        submit.textContent = submit.getAttribute(edit ? 'data-edit' : 'data-new');
    }
    function fill(d) {
        document.getElementById('rgId').value = d.distribution_id || '';
        document.getElementById('rgBrgy').value = d.barangay || '';
        sel.value = d.item || 'Food Packs';
        document.getElementById('rgQty').value = d.recipients || '';
        document.getElementById('rgDate').value = d.date_released || '';
        document.getElementById('rgTime').value = d.distribution_time || '';
        document.getElementById('rgPacks').value = d.item === 'Food Packs' ? (d.quantity || '') : '';
        document.getElementById('rgMaterial').value = d.material_name || '';
        document.getElementById('rgUnits').value = d.item === 'Materials' ? (d.quantity || '') : '';
        document.getElementById('rgAmount').value = d.amount || '';
        document.getElementById('rgDesc').value = d.description || '';
        document.getElementById('rgBy').value = d.received_by || '';
        sync();
        showLeft();
    }
    window.rgNew = function () { form.reset(); fill({}); mode(false); openModal('reliefModal'); };
    window.rgEdit = function (btn) { fill(JSON.parse(btn.getAttribute('data-row'))); mode(true); openModal('reliefModal'); };
    <?php if ($oldDist && !empty($oldDist['distribution_id'])): ?>mode(true);<?php endif; ?>
})();

// Receive Goods popup: the fields change with the item (hidden ones are disabled so they are not submitted).
(function () {
    var sel = document.getElementById('rsItem');
    if (!sel) return;
    var groups = document.querySelectorAll('.rs-item-fields');
    function sync() {
        groups.forEach(function (g) {
            var on = g.getAttribute('data-for') === sel.value;
            g.hidden = !on;
            g.querySelectorAll('input').forEach(function (i) { i.disabled = !on; i.required = on; });
        });
    }
    sel.addEventListener('change', sync);
    sync();
    window.rsNew = function () {
        var f = document.querySelector('#stockModal form');
        f.reset(); sel.value = 'Food Packs'; document.getElementById('rsDate').value = '<?= $today ?>'; sync();
        openModal('stockModal');
    };
})();
</script>

<?php page_end(); ?>
