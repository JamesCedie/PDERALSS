<?php
/**
 * Moving ONE family member between households (the whole-household transfer lives in social-worker/households.php).
 *
 * Three situations share the functions below:
 *   1. a member joins an existing household        -> mt_move_member_into()
 *   2. a member leaves and starts their own household (becomes its head) -> mt_member_to_new_household()
 *   3. the same two moves inside one barangay      -> same functions, no approval needed
 *
 * Every function that changes data expects the CALLER to own the database transaction and throws
 * RuntimeException (with a message that is safe to show) when a rule is broken.
 * Needs: includes/db.php, and the HH_* / RELATIONSHIP_OPTIONS constants from social-worker/households.php.
 */

/** True once migration_member_transfer.sql has been run (the requests table knows about member requests). */
function mt_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool) db_query("SELECT 1 FROM information_schema.columns
                                   WHERE table_schema = 'public' AND table_name = 'household_transfer_requests'
                                     AND column_name = 'request_kind'")->fetchColumn();
        } catch (PDOException $e) {
            $ok = false;
        }
    }
    return $ok;
}

/**
 * Reasons a transfer must NOT go ahead right now: people who are still checked in at an evacuation center
 * (no time-out yet) or are recorded as a casualty, for a disaster event that is still Active.
 * With $compositionId only that family member is checked; without it everyone in the household
 * (the head and every member) is. Empty array = nothing is in the way.
 *
 * @return array<int, array{person:string, event_name:string, kind:string}> kind = 'evacuation' | 'casualty'
 */
function mt_blockers(int $householdId, ?int $compositionId = null): array
{
    $scopeX = $compositionId ? 'x.composition_id = ?' : 'x.household_id = ?';
    $scopeC = $compositionId ? 'c.composition_id = ?' : 'c.household_id = ?';
    $id     = $compositionId ?: $householdId;

    return db_query(
        "SELECT x.name AS person, e.event_name, 'evacuation' AS kind
           FROM evacuation_evacuees x
           JOIN disaster_events e ON e.event_id = x.event_id
          WHERE COALESCE(e.status, 'Active') = 'Active' AND x.time_out IS NULL AND $scopeX
         UNION ALL
         SELECT c.name AS person, e.event_name, 'casualty' AS kind
           FROM casualties c
           JOIN disaster_events e ON e.event_id = c.event_id
          WHERE COALESCE(e.status, 'Active') = 'Active' AND $scopeC",
        [$id, $id]
    )->fetchAll();
}

/** The message shown when mt_blockers() found something. $who reads as "Maria Cruz" or "the Cruz household". */
function mt_blocker_message(array $rows, string $who): string
{
    $evac = $cas = $events = [];
    foreach ($rows as $r) {
        $n = trim((string) $r['person']) ?: 'A person';
        if ($r['kind'] === 'evacuation') $evac[$n] = true; else $cas[$n] = true;
        $events[trim((string) $r['event_name'])] = true;
    }
    $list = function (array $a): string {
        $names = array_keys($a);
        return implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' and ' . (count($names) - 3) . ' more' : '');
    };
    $parts = [];
    if ($evac) $parts[] = $list($evac) . (count($evac) === 1 ? ' is' : ' are') . ' checked in at an evacuation center';
    if ($cas)  $parts[] = $list($cas)  . (count($cas)  === 1 ? ' is' : ' are') . ' recorded as a casualty';

    return 'Cannot transfer ' . $who . ' right now: ' . implode(' and ', $parts)
         . ' for the active disaster event ' . implode(', ', array_keys($events))
         . '. Transfers are possible again once they are timed out and the event is marked Passed.';
}

/** "Maria R. Cruz" style full name of a family_composition row. */
function mt_member_name(array $m): string
{
    return trim((string) preg_replace('/\s+/', ' ', ($m['first_name'] ?? '') . ' ' . ($m['middle_name'] ?? '') . ' ' . ($m['last_name'] ?? '')));
}

function mt_member_age(array $m): int
{
    return (int) person_age($m['date_of_birth'] ?? null, $m['age'] ?? null);
}

/** Senior citizens (60+) among a household's head and its members, optionally leaving one member out. */
function mt_seniors_in(int $householdId, ?int $exceptCompositionId = null): int
{
    $h = db_select_one('household', 'household_id = ?', [$householdId]);
    $n = ($h && (int) person_age($h['date_of_birth'] ?? null, $h['age'] ?? null) >= HH_SENIOR_AGE) ? 1 : 0;
    foreach (db_select('family_composition', 'household_id = ?', [$householdId]) as $m) {
        if ($exceptCompositionId && (int) $m['composition_id'] === $exceptCompositionId) continue;
        if (mt_member_age($m) >= HH_SENIOR_AGE) $n++;
    }
    return $n;
}

/**
 * Updates a household's stored counters after one family member LEFT it.
 * The declared total never drops below the people actually recorded; seniors never below those still in it.
 * (PWD is a household-level count with no per-person record, so it is only capped at the new total.)
 */
function mt_after_member_left(array $hh, array $member): void
{
    $hid       = (int) $hh['household_id'];
    $remaining = (int) db_query('SELECT COUNT(*) FROM family_composition WHERE household_id = ? AND composition_id <> ?',
                                [$hid, (int) $member['composition_id']])->fetchColumn();
    $total     = max(1 + $remaining, (int) $hh['total_family_members'] - 1);
    $found     = mt_seniors_in($hid, (int) $member['composition_id']);
    $seniors   = min($total, max($found, (int) $hh['senior_citizens'] - (mt_member_age($member) >= HH_SENIOR_AGE ? 1 : 0)));
    $pwd       = min((int) $hh['pwd_count'], $total);
    db_update('household', ['total_family_members' => $total, 'senior_citizens' => $seniors, 'pwd_count' => $pwd],
              'household_id = ?', [$hid]);
}

/** Cancels waiting MEMBER requests of one person (e.g. after they were moved another way). */
function mt_cancel_pending_for_member(int $compositionId, string $reason, ?int $exceptRequestId = null): void
{
    if (!mt_ready() || $compositionId <= 0) return;
    db_query("UPDATE household_transfer_requests SET status = 'Cancelled', reviewed_at = now(), review_note = ?
              WHERE request_kind = 'member' AND status = 'Pending' AND composition_id = ? AND request_id <> ?",
             [$reason, $compositionId, (int) $exceptRequestId]);
}

/**
 * Cancels waiting MEMBER requests that no longer make sense because a household moved to another barangay:
 * requests to take a member OUT of it, and requests to bring a member INTO it.
 */
function mt_cancel_pending_for_household(int $householdId, string $reason): void
{
    if (!mt_ready()) return;
    db_query("UPDATE household_transfer_requests SET status = 'Cancelled', reviewed_at = now(), review_note = ?
              WHERE request_kind = 'member' AND status = 'Pending' AND (household_id = ? OR to_household_id = ?)",
             [$reason, $householdId, $householdId]);
}

/** Locks and returns [member, fromHousehold] or throws if the member is not (any more) in that household. */
function mt_lock_member(int $compositionId, int $fromHouseholdId): array
{
    $m = db_query('SELECT * FROM family_composition WHERE composition_id = ? AND household_id = ? FOR UPDATE',
                  [$compositionId, $fromHouseholdId])->fetch();
    if (!$m) throw new RuntimeException('This family member is no longer in that household. Please refresh the page.');
    $h = db_query('SELECT * FROM household WHERE household_id = ? FOR UPDATE', [$fromHouseholdId])->fetch();
    if (!$h) throw new RuntimeException('The household no longer exists. Please refresh the page.');
    return [$m, $h];
}

/**
 * Case 1 / 3a: the member joins an EXISTING household. The same family_composition row is moved (not re-created),
 * so everything that points at the person (evacuee and casualty history) stays attached.
 * Returns the member's name.
 */
function mt_move_member_into(int $compositionId, int $fromHouseholdId, int $toHouseholdId, string $relationship): string
{
    if (!in_array($relationship, RELATIONSHIP_OPTIONS, true)) {
        throw new RuntimeException('Choose how this person is related to the head of the household they are joining.');
    }
    if ($fromHouseholdId === $toHouseholdId) throw new RuntimeException('That person is already in this household.');

    [$m, $from] = mt_lock_member($compositionId, $fromHouseholdId);
    $to = db_query('SELECT * FROM household WHERE household_id = ? FOR UPDATE', [$toHouseholdId])->fetch();
    if (!$to) throw new RuntimeException('The household this person is joining no longer exists.');

    $toMembers = (int) db_query('SELECT COUNT(*) FROM family_composition WHERE household_id = ?', [$toHouseholdId])->fetchColumn();
    if ($toMembers + 1 >= HH_MAX_MEMBERS) {
        throw new RuntimeException('The household they would join already has the maximum of ' . HH_MAX_MEMBERS . ' people (head included).');
    }
    if (mt_ready() && db_query("SELECT 1 FROM household_transfer_requests WHERE household_id = ? AND request_kind = 'household' AND status = 'Pending' LIMIT 1",
                               [$toHouseholdId])->fetchColumn()) {
        throw new RuntimeException('The household they would join has a transfer to another barangay waiting for approval. Try again after it is decided.');
    }

    $name = mt_member_name($m);
    db_update('family_composition', ['household_id' => $toHouseholdId, 'relationship' => $relationship], 'composition_id = ?', [$compositionId]);
    mt_after_member_left($from, $m);

    $age = mt_member_age($m);
    db_update('household', [
        'total_family_members' => max((int) $to['total_family_members'], $toMembers + 2),
        'senior_citizens'      => min(max((int) $to['total_family_members'], $toMembers + 2), (int) $to['senior_citizens'] + ($age >= HH_SENIOR_AGE ? 1 : 0)),
    ], 'household_id = ?', [$toHouseholdId]);

    mt_cancel_pending_for_member($compositionId, 'The family member was moved to another household.');
    return $name;
}

/**
 * Case 2 / 3b: the member leaves and becomes the HEAD of a new household in barangay $toBarangayId.
 * The member row is removed and a household row is created, so the old evacuee/casualty history of this person
 * is detached from the old household first (their name, age and sex are kept on those records).
 * Returns [new household id, member name].
 */
function mt_member_to_new_household(int $compositionId, int $fromHouseholdId, int $toBarangayId, string $purok,
                                    string $contact, string $is4ps, $userId): array
{
    [$m, $from] = mt_lock_member($compositionId, $fromHouseholdId);
    $name = mt_member_name($m);
    $age  = mt_member_age($m);

    if ($age < HH_MIN_HEAD_AGE) {
        throw new RuntimeException($name . ' is under ' . HH_MIN_HEAD_AGE . ', so they cannot head a household. Move them into an existing household instead.');
    }
    if (trim((string) $m['civil_status']) === '' || trim((string) $m['educational_attainment']) === '' || !in_array(sex_value((string) $m['sex']), ['Male', 'Female'], true)) {
        throw new RuntimeException('Complete ' . $name . '\'s civil status, educational attainment and sex in the household record first (Edit Household), then try again.');
    }
    if (trim($purok) === '') throw new RuntimeException('Enter the new Purok / Sitio / Street.');
    if ($contact !== '' && !preg_match('/^\d{11}$/', $contact)) throw new RuntimeException('Contact No. must be 11 digits.');
    if (!in_array($is4ps, ['Yes', 'No'], true)) throw new RuntimeException('Choose whether the new household is a 4P\'s member.');

    // History of this person: keep what it says, but stop pointing at a row that is about to disappear.
    // (An evacuee with no household is a plain "manual" evacuee that carries its own age and sex.)
    db_query('UPDATE evacuation_evacuees SET age = COALESCE(age, ?), sex = COALESCE(sex, ?), composition_id = NULL, household_id = NULL
              WHERE composition_id = ?', [$age, sex_value((string) $m['sex']), $compositionId]);
    db_query('UPDATE casualties SET composition_id = NULL, household_id = NULL WHERE composition_id = ?', [$compositionId]);   // the record keeps its own name, age, sex and address
    mt_cancel_pending_for_member($compositionId, 'The family member was moved to another household.');   // before the delete: the link is cleared with it
    db_query('DELETE FROM family_composition WHERE composition_id = ?', [$compositionId]);
    mt_after_member_left($from, $m);

    $new = db_insert('household', [
        'firstname'              => $m['first_name'],
        'middlename'             => $m['middle_name'] ?: null,
        'lastname'               => $m['last_name'],
        'nameextension'          => null,
        'age'                    => $age,
        'date_of_birth'          => $m['date_of_birth'],
        'sex'                    => sex_value((string) $m['sex']),
        'civil_status'           => $m['civil_status'],
        'educational_attainment' => $m['educational_attainment'],
        'occupation'             => $m['occupation'] ?: null,
        'contact_no'             => $contact ?: null,
        'purok_street'           => trim($purok),
        'total_family_members'   => 1,
        'is_4ps_member'          => $is4ps,
        'pwd_count'              => 0,
        'senior_citizens'        => $age >= HH_SENIOR_AGE ? 1 : 0,
        'barangay_id'            => $toBarangayId,
        'created_by'             => $userId,
    ]);

    return [(int) $new['household_id'], $name];
}
