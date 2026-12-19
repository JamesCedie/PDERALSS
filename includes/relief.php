<?php
/**
 * includes/relief.php
 * Helpers for the "Relief Goods" pages (Supabase / Postgres).
 *   - MDRRMO Officer: Relief Goods & Resource Allocation (record + track + update status)
 *   - Social Worker : Relief Goods (inventory view + confirms what the MD sent to the assigned barangay)
 * Table definition lives in pderalss_relief_goods_schema.sql.
 *
 * relief_distributions : what the MD Officer sends to each barangay ("Distribute Goods").
 * relief_stock_in       : stock received by the MD office ("Receive Goods").
 * Inventory per item    : Received (stock in) - Distributed (sent to barangays) = Left.
 * A Social Worker confirms what actually arrived (verified_* columns on relief_distributions).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/md.php';

// item => unit shown under the MD summary card
const RG_ITEMS = [
    'Food Packs'      => 'packs',
    'Materials'       => 'units',
    'Cash Assistance' => 'beneficiaries',
];
const RG_STATUSES  = ['Pending', 'In Transit', 'Completed'];
const RG_MAX_QTY   = 1000000;   // max recipients per distribution
const RG_PER_PAGE  = 10;

/** The table now comes from the schema file; kept as a no-op for existing callers. */
function rg_ensure_tables(): void {}

/** "Jaro" -> "Brgy. Jaro" (the tables show the barangay this way). */
function rg_brgy_label(string $name): string
{
    return 'Brgy. ' . md_short_barangay($name);
}

/**
 * Summary cards (the page header). Computed live from what the MD Officer recorded:
 *   Food Packs      => total quantity (packs)
 *   Materials       => total quantity (units)
 *   Cash Assistance => total amount in pesos
 * Each item also carries 'recipients' (sum of "No. of Recipients").
 * $barangayId limits the totals to one barangay; $completedOnly counts only distributions
 * marked Completed (what a barangay has actually received).
 */
function rg_totals(?int $barangayId = null, bool $completedOnly = false): array
{
    $where  = [];
    $params = [];
    if ($barangayId !== null) { $where[] = 'barangay_id = ?'; $params[] = $barangayId; }
    if ($completedOnly)       { $where[] = "status = 'Completed'"; }
    $sql = 'SELECT item, COALESCE(SUM(quantity), 0)::bigint AS q, COALESCE(SUM(amount), 0) AS a,
                   COALESCE(SUM(recipients), 0)::bigint AS r
            FROM relief_distributions' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' GROUP BY item';

    $by = [];
    foreach (db_query($sql, $params)->fetchAll() as $r) $by[$r['item']] = $r;

    $out = [];
    foreach (RG_ITEMS as $item => $unit) {
        $r = $by[$item] ?? null;
        $value = $item === 'Cash Assistance' ? (float) ($r['a'] ?? 0) : (int) ($r['q'] ?? 0);
        $out[$item] = ['unit' => $unit, 'value' => $value, 'recipients' => (int) ($r['r'] ?? 0)];
    }
    return $out;
}

/** "₱3,010" (cents shown only when there are any). */
function rg_money($v): string
{
    $v = (float) $v;
    return '₱' . number_format($v, abs($v - round($v)) > 0.004 ? 2 : 0);
}

/** Header value of a summary card: peso amount for cash, plain count otherwise. */
function rg_total_label(string $item, $value): string
{
    return $item === 'Cash Assistance' ? rg_money($value) : number_format((int) $value);
}

/** What was given, for one row: "250 packs", "Tarpaulin · 100 units", "₱5,000". */
function rg_detail(array $r): string
{
    switch ($r['item']) {
        case 'Cash Assistance': return $r['amount'] !== null ? rg_money($r['amount']) : '—';
        case 'Materials':
            $q = $r['quantity'] !== null ? number_format((int) $r['quantity']) . ' units' : '';
            return trim(($r['material_name'] ?? '') . ($r['material_name'] && $q ? ' · ' : '') . $q) ?: '—';
        default:
            return $r['quantity'] !== null ? number_format((int) $r['quantity']) . ' packs' : '—';
    }
}

/** Reads + validates the list filters (search, status, date, page) from $_GET. */
function rg_filters(array $src): array
{
    $status = (string) ($src['status'] ?? '');
    return [
        'q'      => mb_substr(trim((string) ($src['q'] ?? '')), 0, 100),
        'status' => in_array($status, RG_STATUSES, true) ? $status : '',
        'date'   => rg_parse_date((string) ($src['date'] ?? '')) ?? '',
        'page'   => max(1, (int) ($src['page'] ?? 1)),
    ];
}

function rg_url(array $f, array $override = []): string
{
    $f = array_filter(array_merge($f, $override), fn($v) => $v !== '' && $v !== null && $v !== 1);
    return 'relief-goods.php' . ($f ? '?' . http_build_query($f) : '');
}

/**
 * Filtered + paged list, latest first. $barangayId = null lists every barangay (MD Officer).
 * Returns [rows, total, page, totalPages]. Each row has `barangay` and `distributor`
 * (name of the user who recorded it, '' when unknown).
 */
function rg_list(array $f, ?int $barangayId = null): array
{
    $where  = ['1=1'];
    $params = [];
    if ($barangayId !== null) { $where[] = 'd.barangay_id = ?'; $params[] = $barangayId; }
    if ($f['q'] !== '') {
        $like = '%' . addcslashes($f['q'], '%_\\') . '%';
        $where[] = "(COALESCE(d.distribution_code, '') ILIKE ? OR b.name ILIKE ? OR d.item ILIKE ? OR COALESCE(d.material_name, '') ILIKE ? OR COALESCE(d.received_by, '') ILIKE ?)";
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($f['status'] !== '') { $where[] = 'd.status = ?';        $params[] = $f['status']; }
    if ($f['date'] !== '')   { $where[] = 'd.date_released = ?'; $params[] = $f['date']; }
    $w    = implode(' AND ', $where);
    $from = 'FROM relief_distributions d JOIN barangays b ON b.barangay_id = d.barangay_id
             LEFT JOIN users u ON u.user_id::text = d.recorded_by::text';

    $total      = (int) db_query("SELECT COUNT(*) {$from} WHERE {$w}", $params)->fetchColumn();
    $totalPages = max(1, (int) ceil($total / RG_PER_PAGE));
    $page       = max(1, min($f['page'], $totalPages));

    $rows = db_query(
        "SELECT d.*, b.name AS barangay, TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) AS distributor
         {$from} WHERE {$w}
         ORDER BY d.date_released DESC, d.distribution_time DESC NULLS LAST, d.distribution_id DESC
         LIMIT " . RG_PER_PAGE . ' OFFSET ' . (($page - 1) * RG_PER_PAGE),
        $params
    )->fetchAll();

    return [$rows, $total, $page, $totalPages];
}

/** Strict Y-m-d parse; returns the date string or null. */
function rg_parse_date(string $value): ?string
{
    $value = trim($value);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/** Strict HH:MM (24h, as sent by <input type="time">); returns "HH:MM" or null. */
function rg_parse_time(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $value, $m)) return $m[1] . ':' . $m[2];
    return null;
}

function rg_parse_qty(string $raw): ?int
{
    $raw = trim($raw);
    return (ctype_digit($raw) && (int) $raw >= 1 && (int) $raw <= RG_MAX_QTY) ? (int) $raw : null;
}

/** Peso amount: up to 2 decimals, > 0, max 999,999,999.99. Returns a "1234.50" string or null. */
function rg_parse_amount(string $raw): ?string
{
    $raw = str_replace(',', '', trim($raw));
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw) || (float) $raw <= 0) return null;
    return number_format((float) $raw, 2, '.', '');
}

/** "28 Sep 2026" */
function rg_date_label($value): string
{
    $v = substr((string) $value, 0, 10);
    $t = $v !== '' ? strtotime($v) : false;
    return $t ? date('j M Y', $t) : '—';
}

/** "08:30 AM" (legacy rows without a time show a dash) */
function rg_time_label($value): string
{
    $v = (string) $value;
    $t = $v !== '' ? strtotime($v) : false;
    return $t ? date('h:i A', $t) : '—';
}

/**
 * Validates the Distribute / Edit form. Returns [false, 'error'] or [true, $row, $barangayName]
 * where $row holds the relief_distributions columns the form controls.
 */
function rg_validate(array $in): array
{
    $barangay    = trim((string) ($in['barangay'] ?? ''));
    $item        = (string) ($in['item'] ?? '');
    $recipients  = rg_parse_qty((string) ($in['recipients'] ?? ''));
    $date        = rg_parse_date((string) ($in['date_released'] ?? ''));
    $time        = rg_parse_time((string) ($in['distribution_time'] ?? ''));
    $description = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['description'] ?? '')));
    $received    = trim((string) ($in['received_by'] ?? ''));
    $material    = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['material_name'] ?? '')));
    $quantity    = null;
    $amount      = null;

    if ($barangay === '')              return [false, 'Enter a barangay.'];
    if (!isset(RG_ITEMS[$item]))       return [false, 'Choose a valid item.'];
    if ($recipients === null)          return [false, 'No. of recipients must be a whole number of at least 1.'];
    if ($date === null)                return [false, 'Enter a valid distribution date.'];
    if ($date > today_ph())            return [false, 'The distribution date cannot be in the future.'];
    if ($time === null)                return [false, 'Enter a valid distribution time.'];

    // The fields depend on the chosen item.
    if ($item === 'Cash Assistance') {
        $amount = rg_parse_amount((string) ($in['amount'] ?? ''));
        if ($amount === null) return [false, 'Enter the cash amount in pesos (more than 0, up to 2 decimals).'];
        $material = '';
    } else {
        $quantity = rg_parse_qty((string) ($in['quantity'] ?? ''));
        if ($quantity === null) return [false, ($item === 'Materials' ? 'Units' : 'Packs') . ' must be a whole number of at least 1.'];
        if ($item === 'Materials') {
            if ($material === '' || mb_strlen($material) > 100) return [false, 'Type the material (up to 100 characters).'];
        } else {
            $material = '';
        }
    }
    if (mb_strlen($description) > 255) return [false, 'Description is too long (max 255 characters).'];
    if (mb_strlen($received) > 150)    return [false, 'Received By is too long (max 150 characters).'];

    // Barangay must be one of the municipality's barangays (case-insensitive); store its id.
    $barangayId = brgy_id($barangay);
    if ($barangayId === 0) return [false, 'Choose a barangay from the list.'];

    return [true, [
        'barangay_id'       => $barangayId,
        'item'              => $item,
        'recipients'        => $recipients,
        'quantity'          => $quantity,
        'amount'            => $amount,
        'material_name'     => $material !== '' ? $material : null,
        'date_released'     => $date,
        'distribution_time' => $time,
        'description'       => $description !== '' ? $description : null,
        'received_by'       => $received !== '' ? $received : null,
    ], brgy_name($barangayId)];
}

/** Short sentence describing what was given, e.g. "₱5,000 cash assistance". */
function rg_what(array $row): string
{
    if ($row['item'] === 'Cash Assistance') return rg_money($row['amount']) . ' cash assistance';
    return number_format((int) $row['quantity']) . ($row['item'] === 'Materials' ? ' units of ' . $row['material_name'] : ' food packs');
}

/**
 * Validates + saves one distribution submitted by the MD Officer.
 * Returns [true, 'message'] or [false, 'error'].
 */
function rg_record_distribution(array $in, string $userId): array
{
    $v = rg_validate($in);
    if (!$v[0]) return $v;
    [, $row, $match] = $v;

    // Signed for = completed, otherwise awaiting release.
    $row['status']      = $row['received_by'] !== null ? 'Completed' : 'Pending';
    $row['recorded_by'] = $userId;

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->query('SELECT pg_advisory_xact_lock(748201)');   // one stock check at a time
        if ($err = rg_check_stock($row, null)) { $pdo->rollBack(); return [false, $err]; }
        $saved = db_insert('relief_distributions', $row);
        $code = 'RD-' . str_pad((string) $saved['distribution_id'], 3, '0', STR_PAD_LEFT);
        db_update('relief_distributions', ['distribution_code' => $code], 'distribution_id = ?', [$saved['distribution_id']]);
        $pdo->commit();
        return [true, "Distribution {$code} recorded: " . rg_what($row) . ' for ' . number_format($row['recipients']) . ' recipient' . ($row['recipients'] === 1 ? '' : 's') . " in {$match}."];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('rg_record_distribution: ' . $e->getMessage());
        return [false, 'Could not save the distribution. Please try again.'];
    }
}

/**
 * MD Officer edits an existing distribution (everything except who recorded it and the status,
 * which has its own dropdown in the table). Returns [true, 'message'] or [false, 'error'].
 */
function rg_update_distribution(int $distributionId, array $in): array
{
    $existing = $distributionId > 0 ? db_select_one('relief_distributions', 'distribution_id = ?', [$distributionId]) : null;
    if (!$existing) return [false, 'Distribution not found.'];

    $v = rg_validate($in);
    if (!$v[0]) return $v;
    [, $row, $match] = $v;

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->query('SELECT pg_advisory_xact_lock(748201)');
        if ($err = rg_check_stock($row, $distributionId)) { $pdo->rollBack(); return [false, $err]; }
        // Changing what was sent (barangay, item, material or amount) means the Social Worker must confirm it again.
        $changed = (int) $existing['barangay_id'] !== (int) $row['barangay_id']
            || rg_key($existing['item'], $existing['material_name']) !== rg_key($row['item'], $row['material_name'])
            || abs(rg_row_value($existing) - rg_row_value($row)) > 0.0001;
        $reset = $changed && $existing['verified_at'] !== null;
        if ($reset) {
            $row += ['verified_at' => null, 'verified_by' => null, 'verified_quantity' => null, 'verified_amount' => null, 'verify_note' => null];
        }
        db_update('relief_distributions', $row, 'distribution_id = ?', [$distributionId]);
        $pdo->commit();
        $code = $existing['distribution_code'] ?: 'RD-' . str_pad((string) $distributionId, 3, '0', STR_PAD_LEFT);
        return [true, "Distribution {$code} updated: " . rg_what($row) . " for {$match}." . ($reset ? ' The Social Worker needs to confirm it again.' : '')];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('rg_update_distribution: ' . $e->getMessage());
        return [false, 'Could not update the distribution. Please try again.'];
    }
}

/** MD Officer changes a distribution's status from the table dropdown. Returns [true|false, message]. */
function rg_set_status(int $distributionId, string $status): array
{
    if ($distributionId < 1)                        return [false, 'Distribution not found.'];
    if (!in_array($status, RG_STATUSES, true))      return [false, 'Choose a valid status.'];
    try {
        $n = db_update('relief_distributions', ['status' => $status], 'distribution_id = ?', [$distributionId]);
        return $n > 0 ? [true, "Status updated to {$status}."] : [false, 'Distribution not found.'];
    } catch (Throwable $e) {
        error_log('rg_set_status: ' . $e->getMessage());
        return [false, 'Could not update the status. Please try again.'];
    }
}


/* ════════════════════════════════════════════════════════════════════════
 *  INVENTORY: Received (stock in) - Distributed (sent to barangays) = Left
 * ════════════════════════════════════════════════════════════════════════ */

const RG_SOURCE_HINTS = ['Opening balance', 'NDRRMC', 'DSWD', 'LGU purchase', 'Donation'];

/** Stock key: one per item, and one per material name for Materials ("Materials|tarpaulin"). */
function rg_key($item, $material): string
{
    return $item === 'Materials' ? 'Materials|' . mb_strtolower(trim((string) $material)) : (string) $item;
}

/** What a row holds: pesos for Cash Assistance, otherwise the quantity. */
function rg_row_value(array $r): float
{
    return $r['item'] === 'Cash Assistance' ? (float) ($r['amount'] ?? 0) : (float) ($r['quantity'] ?? 0);
}

/** Value with its unit: "₱5,000", "250", "250 packs". */
function rg_value_label(string $item, $value, bool $unit = false): string
{
    if ($item === 'Cash Assistance') return rg_money($value);
    return number_format((int) round((float) $value)) . ($unit ? ' ' . ($item === 'Materials' ? 'units' : 'packs') : '');
}

/** Inventory per key: [key => [item, name, received, distributed, left]]. */
function rg_inventory(): array
{
    $inv = [];
    foreach ([['relief_stock_in', 'received'], ['relief_distributions', 'distributed']] as [$table, $field]) {
        $rows = db_query(
            "SELECT item, lower(trim(COALESCE(material_name, ''))) AS k, MIN(NULLIF(trim(material_name), '')) AS nm,
                    COALESCE(SUM(quantity), 0)::bigint AS q, COALESCE(SUM(amount), 0) AS a
             FROM {$table} GROUP BY item, k"
        )->fetchAll();
        foreach ($rows as $r) {
            $key = $r['item'] === 'Materials' ? 'Materials|' . $r['k'] : $r['item'];
            $inv[$key] ??= ['item' => $r['item'], 'name' => $r['item'] === 'Materials' ? ($r['nm'] ?? 'Unnamed material') : $r['item'], 'received' => 0.0, 'distributed' => 0.0];
            $inv[$key][$field] += $r['item'] === 'Cash Assistance' ? (float) $r['a'] : (float) $r['q'];
        }
    }
    foreach ($inv as &$x) $x['left'] = round($x['received'] - $x['distributed'], 2);
    unset($x);
    return $inv;
}

/** Totals per item for the summary cards: [item => [unit, received, distributed, left]]. */
function rg_inventory_summary(array $inv): array
{
    $out = [];
    foreach (RG_ITEMS as $item => $unit) $out[$item] = ['unit' => $unit, 'received' => 0.0, 'distributed' => 0.0, 'left' => 0.0];
    foreach ($inv as $x) {
        $out[$x['item']]['received']    += $x['received'];
        $out[$x['item']]['distributed'] += $x['distributed'];
    }
    foreach ($out as &$o) $o['left'] = round($o['received'] - $o['distributed'], 2);
    unset($o);
    return $out;
}

/** How much of one item (or one material) is left in the MD stock. $excludeDistributionId is the row being edited. */
function rg_stock_left(string $item, ?string $material, ?int $excludeDistributionId = null): float
{
    $col    = $item === 'Cash Assistance' ? 'amount' : 'quantity';
    $cond   = $item === 'Materials' ? " AND lower(trim(COALESCE(material_name, ''))) = ?" : '';
    $params = $item === 'Materials' ? [$item, mb_strtolower(trim((string) $material))] : [$item];
    $in  = (float) db_query("SELECT COALESCE(SUM({$col}), 0) FROM relief_stock_in WHERE item = ?{$cond}", $params)->fetchColumn();
    $out = 'SELECT COALESCE(SUM(' . $col . '), 0) FROM relief_distributions WHERE item = ?' . $cond;
    if ($excludeDistributionId !== null) { $out .= ' AND distribution_id <> ?'; $params[] = $excludeDistributionId; }
    return $in - (float) db_query($out, $params)->fetchColumn();
}

/** Returns an error message when a distribution would use more than what is left, otherwise null. */
function rg_check_stock(array $row, ?int $excludeDistributionId): ?string
{
    $need = rg_row_value($row);
    $left = rg_stock_left($row['item'], $row['material_name'] ?? null, $excludeDistributionId);
    if ($need <= $left + 0.0001) return null;
    $what = $row['item'] === 'Materials' ? (string) $row['material_name'] : $row['item'];
    return 'Only ' . rg_value_label($row['item'], max(0, $left), true) . ' of ' . $what . ' left in stock. Use “Receive Goods” to record the stock first.';
}

/** Validates the Receive Goods form. Returns [false, 'error'] or [true, $row]. */
function rg_validate_stock(array $in): array
{
    $item     = (string) ($in['item'] ?? '');
    $material = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['material_name'] ?? '')));
    $source   = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['source'] ?? '')));
    $note     = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['note'] ?? '')));
    $date     = rg_parse_date((string) ($in['date_received'] ?? ''));
    $quantity = $amount = null;
    if (!isset(RG_ITEMS[$item])) return [false, 'Choose a valid item.'];
    if ($item === 'Cash Assistance') {
        $amount = rg_parse_amount((string) ($in['amount'] ?? ''));
        if ($amount === null) return [false, 'Enter the cash amount in pesos (more than 0, up to 2 decimals).'];
        $material = '';
    } else {
        $quantity = rg_parse_qty((string) ($in['quantity'] ?? ''));
        if ($quantity === null) return [false, ($item === 'Materials' ? 'Units' : 'Packs') . ' must be a whole number of at least 1.'];
        if ($item === 'Materials') {
            if ($material === '' || mb_strlen($material) > 100) return [false, 'Type the material (up to 100 characters).'];
        } else {
            $material = '';
        }
    }
    if (mb_strlen($source) < 2 || mb_strlen($source) > 150) return [false, 'Enter where the goods came from (2 to 150 characters).'];
    if ($date === null)                                      return [false, 'Enter a valid date received.'];
    if ($date > today_ph())                                  return [false, 'The date received cannot be in the future.'];
    if (mb_strlen($note) > 255)                              return [false, 'Note is too long (max 255 characters).'];
    return [true, [
        'item'          => $item,
        'material_name' => $material !== '' ? $material : null,
        'quantity'      => $quantity,
        'amount'        => $amount,
        'source'        => $source,
        'date_received' => $date,
        'note'          => $note !== '' ? $note : null,
    ]];
}

/** MD Officer records stock received by the office. Returns [true|false, message]. */
function rg_record_stock(array $in, string $userId): array
{
    $v = rg_validate_stock($in);
    if (!$v[0]) return $v;
    $row = $v[1];
    $row['recorded_by'] = $userId;
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $saved = db_insert('relief_stock_in', $row);
        $code = 'RS-' . str_pad((string) $saved['stock_id'], 3, '0', STR_PAD_LEFT);
        db_update('relief_stock_in', ['stock_code' => $code], 'stock_id = ?', [$saved['stock_id']]);
        $pdo->commit();
        return [true, "Stock {$code} recorded: " . rg_what($row) . ' received from ' . $row['source'] . '.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('rg_record_stock: ' . $e->getMessage());
        return [false, 'Could not save the stock. Please try again.'];
    }
}

/** MD Officer removes a stock entry, only if the goods are not already distributed. */
function rg_remove_stock(int $stockId): array
{
    $row = $stockId > 0 ? db_select_one('relief_stock_in', 'stock_id = ?', [$stockId]) : null;
    if (!$row) return [false, 'Stock entry not found.'];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $pdo->query('SELECT pg_advisory_xact_lock(748201)');
        if (rg_stock_left($row['item'], $row['material_name']) - rg_row_value($row) < -0.0001) {
            $pdo->rollBack();
            return [false, 'This stock cannot be removed because part of it was already distributed to barangays.'];
        }
        db_delete('relief_stock_in', 'stock_id = ?', [$stockId]);
        $pdo->commit();
        return [true, 'Stock ' . ($row['stock_code'] ?: 'RS-' . str_pad((string) $stockId, 3, '0', STR_PAD_LEFT)) . ' removed.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('rg_remove_stock: ' . $e->getMessage());
        return [false, 'Could not remove the stock entry. Please try again.'];
    }
}

/** Stock received list, latest first (read by the MD Officer and the Social Worker). */
function rg_stock_list(int $page): array
{
    $total      = (int) db_query('SELECT COUNT(*) FROM relief_stock_in')->fetchColumn();
    $totalPages = max(1, (int) ceil($total / RG_PER_PAGE));
    $page       = max(1, min($page, $totalPages));
    $rows = db_query(
        "SELECT s.*, TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) AS recorder
         FROM relief_stock_in s LEFT JOIN users u ON u.user_id::text = s.recorded_by::text
         ORDER BY s.date_received DESC, s.stock_id DESC LIMIT " . RG_PER_PAGE . ' OFFSET ' . (($page - 1) * RG_PER_PAGE)
    )->fetchAll();
    return [$rows, $total, $page, $totalPages];
}

/* ── Social Worker confirmation of what arrived ────────────────────────── */

/** Amount the Social Worker confirmed for a delivery (null when not confirmed yet). */
function rg_verified_value(array $r): ?float
{
    if (($r['verified_at'] ?? null) === null) return null;
    return (float) ($r['item'] === 'Cash Assistance' ? ($r['verified_amount'] ?? 0) : ($r['verified_quantity'] ?? 0));
}

/** '', 'Awaiting', 'Verified' or 'Discrepancy' for one delivery. Pending deliveries need no confirmation yet. */
function rg_verify_state(array $r): string
{
    $v = rg_verified_value($r);
    if ($v !== null) return abs($v - rg_row_value($r)) > 0.0001 ? 'Discrepancy' : 'Verified';
    return in_array($r['status'], ['In Transit', 'Completed'], true) ? 'Awaiting' : '';
}

/** Social Worker confirms the amount that really arrived. Returns [true|false, message]. */
function rg_verify_delivery(int $distributionId, int $barangayId, array $in, string $userId): array
{
    $row = $distributionId > 0 ? db_select_one('relief_distributions', 'distribution_id = ? AND barangay_id = ?', [$distributionId, $barangayId]) : null;
    if (!$row) return [false, 'Delivery not found.'];
    if (!in_array($row['status'], ['In Transit', 'Completed'], true)) return [false, 'Only deliveries that are In Transit or Completed can be confirmed.'];
    $raw  = str_replace(',', '', trim((string) ($in['confirmed'] ?? '')));
    $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($in['note'] ?? '')));
    $cash = $row['item'] === 'Cash Assistance';
    if ($cash) {
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw)) return [false, 'Enter the amount received in pesos (0 if nothing arrived).'];
        $q = null; $a = number_format((float) $raw, 2, '.', '');
    } else {
        if (!ctype_digit($raw) || (int) $raw > RG_MAX_QTY) return [false, 'Enter the quantity received as a whole number (0 if nothing arrived).'];
        $q = (int) $raw; $a = null;
    }
    if (mb_strlen($note) > 255) return [false, 'Note is too long (max 255 characters).'];
    try {
        db_query(
            'UPDATE relief_distributions SET verified_at = now(), verified_by = ?, verified_quantity = ?, verified_amount = ?, verify_note = ? WHERE distribution_id = ?',
            [$userId, $q, $a, $note !== '' ? $note : null, $distributionId]
        );
        $got = $cash ? (float) $a : (float) $q;
        $msg = 'Received ' . ($cash ? rg_money($a) : rg_value_label($row['item'], $q, true) . ($row['item'] === 'Materials' ? ' of ' . $row['material_name'] : '')) . ' confirmed.';
        if (abs($got - rg_row_value($row)) > 0.0001) $msg .= ' This differs from what MD sent (' . rg_detail($row) . ') and was flagged for the MD Office.';
        return [true, $msg];
    } catch (Throwable $e) {
        error_log('rg_verify_delivery: ' . $e->getMessage());
        return [false, 'Could not save the confirmation. Please try again.'];
    }
}

/** What one barangay has confirmed receiving: [item => [unit, value, awaiting]]. */
function rg_received_totals(int $barangayId): array
{
    $by = [];
    foreach (db_query(
        "SELECT item, COALESCE(SUM(verified_quantity), 0)::bigint AS q, COALESCE(SUM(verified_amount), 0) AS a,
                COUNT(*) FILTER (WHERE verified_at IS NULL AND status IN ('In Transit', 'Completed')) AS awaiting
         FROM relief_distributions WHERE barangay_id = ? GROUP BY item",
        [$barangayId]
    )->fetchAll() as $r) $by[$r['item']] = $r;
    $out = [];
    foreach (RG_ITEMS as $item => $unit) {
        $r = $by[$item] ?? null;
        $out[$item] = ['unit' => $unit, 'value' => $item === 'Cash Assistance' ? (float) ($r['a'] ?? 0) : (int) ($r['q'] ?? 0), 'awaiting' => (int) ($r['awaiting'] ?? 0)];
    }
    return $out;
}

/** MD view: per barangay and item, what was distributed and what the Social Worker confirmed. */
function rg_barangay_summary(): array
{
    $rows = db_query(
        "SELECT b.name AS barangay, d.item,
                COALESCE(SUM(d.quantity), 0)::bigint AS q, COALESCE(SUM(d.amount), 0) AS a,
                COALESCE(SUM(d.verified_quantity), 0)::bigint AS vq, COALESCE(SUM(d.verified_amount), 0) AS va,
                COUNT(*) FILTER (WHERE d.verified_at IS NULL AND d.status IN ('In Transit', 'Completed')) AS awaiting,
                COUNT(*) FILTER (WHERE d.verified_at IS NOT NULL AND (
                    (d.item = 'Cash Assistance' AND d.verified_amount   IS DISTINCT FROM d.amount) OR
                    (d.item <> 'Cash Assistance' AND d.verified_quantity IS DISTINCT FROM d.quantity))) AS disc
         FROM relief_distributions d JOIN barangays b ON b.barangay_id = d.barangay_id
         GROUP BY b.name, d.item ORDER BY b.name, d.item"
    )->fetchAll();
    foreach ($rows as &$r) {
        $cash = $r['item'] === 'Cash Assistance';
        $r['sent']      = $cash ? (float) $r['a']  : (float) $r['q'];
        $r['confirmed'] = $cash ? (float) $r['va'] : (float) $r['vq'];
        $r['state']     = (int) $r['awaiting'] > 0 ? 'Awaiting' : ((int) $r['disc'] > 0 ? 'Discrepancy' : ($r['confirmed'] > 0 ? 'Verified' : 'Pending'));
    }
    unset($r);
    return $rows;
}
