<?php
require_once '../includes/access.php'; require_page_access();
require_once '../includes/db.php';

$currentUser         = db_user_with_barangay($_SESSION['user']['id'] ?? null);
$myBarangay = $currentUser['barangay'] ?? '';

$successMsg = null;
$errorMsg   = null;
$dupHits    = [];   // people already recorded -> shown in the "Already recorded" modal

const EDU_OPTIONS = [
    'None',
    'Elementary',
    'Highschool Undergraduate',
    'Highschool Graduate',
    'College Undergraduate',
    'College Graduate',
];

const CIVIL_OPTIONS = ['Married', 'Single', 'Widowed', 'Separated'];
const RELATIONSHIP_OPTIONS = ['Spouse', 'Son', 'Daughter', 'Parent', 'Sibling', 'Other'];

// Realistic limits for Philippine households (adjust here if the LGU needs different caps).
const HH_MIN_HEAD_AGE = 18;   // household head must be of legal age
const HH_MAX_AGE      = 120;  // oldest realistic age on record
const HH_MAX_MEMBERS  = 15;   // average PH household is ~4-5; 15 already covers large extended families
const HH_SENIOR_AGE   = 60;   // senior citizen per RA 9994

require_once '../includes/member_transfer.php';   // moving ONE family member (and the active-event transfer block)

/** Whole non-negative number only (no decimals, signs or exponents) within [$min, $max]; null if invalid. */
function hh_int(mixed $v, int $min, int $max): ?int
{
    $v = trim((string) $v);
    if ($v === '' || !preg_match('/^\d{1,4}$/', $v)) return null;
    $n = (int) $v;
    return ($n < $min || $n > $max) ? null : $n;
}

// Sex is stored in the database as the full values Male/Female.
// Accept the legacy M/F values when reading older records, but always write
// the database values used by the current schema: Male or Female.
function sex_value(string $value): string
{
    return match (strtolower(trim($value))) {
        'male', 'm' => 'Male',
        'female', 'f' => 'Female',
        default => '',
    };
}

function sex_label(?string $value): string
{
    return match (strtolower(trim((string) $value))) {
        'male', 'm' => 'Male',
        'female', 'f' => 'Female',
        default => '—',
    };
}

/**
 * Duplicate check for a list of people about to be saved.
 * Each person: label, first_name, middle_name, last_name, dob and, when editing an existing
 * record, ref_type ('head'|'member') + ref_id so the person is not matched against themselves
 * (and is skipped entirely when their name/date of birth did not change).
 * Returns one hit per person who is already recorded, or listed twice in the same form.
 * When $similar is passed it also receives the soft warnings: people (not exact duplicates) whose
 * name matches someone already recorded with a different date of birth.
 */
function dup_check_people(array $people, int $myBarangayId, ?array &$similar = null): array
{
    $hits = []; $seen = [];
    foreach ($people as $p) {
        $first  = trim((string) ($p['first_name'] ?? ''));
        $middle = trim((string) ($p['middle_name'] ?? ''));
        $last   = trim((string) ($p['last_name'] ?? ''));
        $dob    = trim((string) ($p['dob'] ?? ''));
        $label  = mb_substr(trim((string) ($p['label'] ?? 'Person')), 0, 60);
        if ($first === '' || $last === '' || age_from_dob($dob) === null) continue;   // incomplete: other validation reports it

        $key  = person_norm($first) . '|' . person_norm($middle) . '|' . person_norm($last) . '|' . $dob;
        $name = trim((string) preg_replace('/\s+/', ' ', "$first $middle $last"));
        if (isset($seen[$key])) {
            $hits[] = ['kind' => 'form', 'label' => $label, 'name' => $name, 'dob' => $dob, 'with' => $seen[$key]];
            continue;
        }
        $seen[$key] = $label;

        $skipH = $skipC = null;
        $refId = (int) ($p['ref_id'] ?? 0);
        if (($p['ref_type'] ?? '') === 'head' && $refId > 0) {
            $cur = db_select_one('household', 'household_id = ?', [$refId]);
            if ($cur && person_norm($cur['firstname']) . '|' . person_norm($cur['middlename']) . '|' . person_norm($cur['lastname']) . '|' . ($cur['date_of_birth'] ?? '') === $key) continue;   // unchanged
            $skipH = $refId;
        } elseif (($p['ref_type'] ?? '') === 'member' && $refId > 0) {
            $cur = db_select_one('family_composition', 'composition_id = ?', [$refId]);
            if ($cur && person_norm($cur['first_name']) . '|' . person_norm($cur['middle_name']) . '|' . person_norm($cur['last_name']) . '|' . ($cur['date_of_birth'] ?? '') === $key) continue;   // unchanged
            $skipC = $refId;
        }

        $d = find_duplicate_person($first, $middle, $last, $dob, $skipH, $skipC);
        if ($d) {
            $same = (int) $d['barangay_id'] === $myBarangayId;
            $hits[] = ['kind' => $d['kind'], 'label' => $label, 'name' => $name, 'dob' => $dob,
                       'relationship' => (string) $d['relationship'], 'head_name' => trim((string) $d['head_name']),
                       'barangay' => (string) $d['barangay'], 'same_barangay' => $same,
                       'household_id' => (int) $d['household_id'],
                       // Offer a transfer only when registering a NEW head who already heads a household in another barangay.
                       'can_transfer' => $d['kind'] === 'head' && !$same && empty($p['ref_type']) && $label === 'Household head'];
            // A person recorded as a family MEMBER in another barangay can be transferred on their own:
            //  - registered as a new household head  -> they leave and start a household here ('new_head')
            //  - being added to one of our households -> they join that household ('join')
            if ($d['kind'] === 'member' && !$same && empty($p['ref_type'])) {
                $toHid = (int) ($p['target_household_id'] ?? 0);
                $mode  = $label === 'Household head' ? 'new_head' : (($label === 'New member' && $toHid > 0) ? 'join' : '');
                $toHh  = ($mode === 'join') ? db_select_one('household', 'household_id = ? AND barangay_id = ?', [$toHid, $myBarangayId]) : null;
                if ($mode === 'new_head' || $toHh) {
                    $hx = count($hits) - 1;
                    $hits[$hx]['can_transfer_member'] = true;
                    $hits[$hx]['transfer_mode']       = $mode;
                    $hits[$hx]['composition_id']      = (int) $d['composition_id'];
                    $hits[$hx]['to_household_id']     = $toHh ? (int) $toHh['household_id'] : 0;
                    $hits[$hx]['to_head_name']        = $toHh ? trim(preg_replace('/\s+/', ' ', $toHh['firstname'] . ' ' . $toHh['lastname'])) : '';
                    $hits[$hx]['new_relationship']    = $toHh ? (string) ($p['relationship'] ?? '') : '';
                }
            }
        } elseif ($similar !== null) {
            $matches = [];
            foreach (find_similar_people($first, $middle, $last, $dob, $skipH, $skipC) as $m) {
                $matches[] = ['kind' => $m['kind'], 'name' => trim((string) $m['person_name']), 'dob' => (string) ($m['date_of_birth'] ?? ''),
                              'relationship' => (string) $m['relationship'], 'head_name' => trim((string) $m['head_name']),
                              'barangay' => (string) $m['barangay'], 'same_barangay' => (int) $m['barangay_id'] === $myBarangayId];
            }
            if ($matches) $similar[] = ['label' => $label, 'name' => $name, 'dob' => $dob, 'matches' => $matches];
        }
    }
    return $hits;
}

/** The people on the Edit Household form: the head plus every family member that has a date of birth. */
function hh_edit_people(array $post, int $householdId): array
{
    $people = [[
        'label' => 'Household head', 'ref_type' => 'head', 'ref_id' => $householdId,
        'first_name' => $post['first_name'] ?? '', 'middle_name' => $post['middle_name'] ?? '',
        'last_name' => $post['last_name'] ?? '', 'dob' => $post['date_of_birth'] ?? '',
    ]];
    foreach ((array) ($post['member_ids'] ?? []) as $ix => $compId) {
        if (!$compId) continue;
        $people[] = [
            'label' => 'Family member', 'ref_type' => 'member', 'ref_id' => (int) $compId,
            'first_name' => $post["comp_{$ix}_first_name"] ?? '', 'middle_name' => $post["comp_{$ix}_middle_name"] ?? '',
            'last_name' => $post["comp_{$ix}_last_name"] ?? '', 'dob' => $post["comp_{$ix}_dob"] ?? '',
        ];
    }
    return $people;
}

/**
 * Validates and returns the three household counts (total members, PWDs, senior citizens) for an edit.
 * A count that is not submitted keeps its current value, so saving never silently resets it.
 * Total Family Members is locked on this form (it changes through "Add Family Member"), so anything posted for it is
 * ignored. It is never lower than the people actually recorded: an older household whose stored total was reset by
 * the old edit bug is repaired here instead of being blocked from saving.
 * Returns an error message, or null and fills $out = [total, pwd, seniors].
 */
function hh_edit_counts(array $post, array $household, int $headAge, ?array &$out): ?string
{
    $saved = db_query('SELECT composition_id, date_of_birth, age FROM family_composition WHERE household_id = ?',
                      [(int) $household['household_id']])->fetchAll();
    $recorded = 1 + count($saved);                                   // the head + saved family members

    // Seniors among the head and saved members, using any date of birth being changed on this same form.
    $posted = [];
    foreach ((array) ($post['member_ids'] ?? []) as $ix => $cid) {
        $v = trim((string) ($post["comp_{$ix}_dob"] ?? ''));
        if ($cid && $v !== '') $posted[(int) $cid] = $v;
    }
    $seniorsFound = $headAge >= HH_SENIOR_AGE ? 1 : 0;
    foreach ($saved as $m) {
        $dob = $posted[(int) $m['composition_id']] ?? ($m['date_of_birth'] ?? null);
        if ((int) person_age($dob, $m['age'] ?? null) >= HH_SENIOR_AGE) $seniorsFound++;
    }

    $total   = max((int) $household['total_family_members'], $recorded);   // locked: never taken from the form
    $pwd     = array_key_exists('pwd_count', $post)            ? hh_int($post['pwd_count'], 0, HH_MAX_MEMBERS)            : (int) $household['pwd_count'];
    $seniors = array_key_exists('senior_citizens', $post)      ? hh_int($post['senior_citizens'], 0, HH_MAX_MEMBERS)      : (int) $household['senior_citizens'];

    if ($pwd === null)     return 'PWDs must be a whole number from 0 to ' . HH_MAX_MEMBERS . '.';
    if ($seniors === null) return 'Senior Citizens must be a whole number from 0 to ' . HH_MAX_MEMBERS . '.';
    if ($pwd > $total)      return 'PWDs cannot be more than the Total Family Members.';
    if ($seniors > $total)  return 'Senior Citizens cannot be more than the Total Family Members.';
    if ($seniors < $seniorsFound) return "{$seniorsFound} " . ($seniorsFound === 1 ? 'person' : 'people') . ' in this household ' . ($seniorsFound === 1 ? 'is ' : 'are ') . HH_SENIOR_AGE . '+ years old, so Senior Citizens must be at least ' . $seniorsFound . '.';

    $out = [$total, $pwd, $seniors];
    return null;
}

// Live check used by the forms before they submit (JSON in, JSON out). Nothing is saved here.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'check_duplicates') {
    header('Content-Type: application/json');
    $body   = json_decode((string) file_get_contents('php://input'), true);
    $people = is_array($body['people'] ?? null) ? array_slice($body['people'], 0, 60) : [];
    $similar = [];
    $dups    = dup_check_people($people, (int) ($currentUser['barangay_id'] ?? 0), $similar);
    echo json_encode(['duplicates' => $dups, 'similar' => $dups ? [] : $similar]);   // exact matches take priority
    exit;
}

// ── Stage 1: Save household head ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stage']) && $_POST['stage'] === '1') {
    $firstname     = trim($_POST['first_name'] ?? '');
    $middlename    = trim($_POST['middle_name'] ?? '');
    $lastname      = trim($_POST['last_name'] ?? '');
    $nameextension = trim($_POST['name_extension'] ?? '');
    $sex           = sex_value($_POST['sex'] ?? '');
    $civilStatus   = $_POST['civil_status'] ?? '';
    $education     = $_POST['educational_attainment'] ?? '';
    $occupation    = trim($_POST['occupation'] ?? '');
    $dob           = trim((string) ($_POST['date_of_birth'] ?? ''));
    $age           = age_from_dob($dob);   // computed from the date of birth; age is never typed in
    $contact       = trim($_POST['contact_no'] ?? '');
    $purokStreet   = trim($_POST['purok_street'] ?? '');   // Purok / Sitio / Street (DROMIC Form 3)
    $is4ps         = $_POST['is_4ps_member'] ?? 'No';
    $totalMembers  = hh_int($_POST['total_family_members'] ?? '', 1, HH_MAX_MEMBERS);
    $pwdCount      = hh_int($_POST['pwd_count'] ?? '', 0, HH_MAX_MEMBERS);
    $seniorCount   = hh_int($_POST['senior_citizens'] ?? '', 0, HH_MAX_MEMBERS);

    if ($age === null || $age > HH_MAX_AGE) {
        $errorMsg = 'Enter a valid Date of Birth (a real date, not later than today).';
    } elseif ($age < HH_MIN_HEAD_AGE) {
        $errorMsg = 'The household head must be at least ' . HH_MIN_HEAD_AGE . ' years old based on the Date of Birth.';
    } elseif ($totalMembers === null) {
        $errorMsg = 'Total Family Members must be a whole number from 1 to ' . HH_MAX_MEMBERS . '.';
    } elseif ($pwdCount === null || $pwdCount > $totalMembers) {
        $errorMsg = 'PWDs in Household must be a whole number and cannot exceed the Total Family Members (' . $totalMembers . ').';
    } elseif ($seniorCount === null || $seniorCount > $totalMembers) {
        $errorMsg = 'Senior Citizens must be a whole number and cannot exceed the Total Family Members (' . $totalMembers . ').';
    } elseif ($age >= HH_SENIOR_AGE && $seniorCount < 1) {
        $errorMsg = 'The household head is ' . HH_SENIOR_AGE . '+ years old, so Senior Citizens must be at least 1.';
    } elseif ($dupHits = dup_check_people([[
                'label' => 'Household head', 'first_name' => $firstname, 'middle_name' => $middlename,
                'last_name' => $lastname, 'dob' => $dob,
            ]], (int) ($currentUser['barangay_id'] ?? 0))) {
        // Already recorded: nothing is saved; the "Already recorded" modal is shown below.
    } elseif ($firstname && $lastname && $myBarangay && in_array($sex, ['Male', 'Female'], true)) {
        $headRow = [
            'firstname'             => $firstname,
            'middlename'            => $middlename ?: null,
            'lastname'              => $lastname,
            'nameextension'         => $nameextension ?: null,
            'age'                   => $age,
            'date_of_birth'         => $dob ?: null,
            'sex'                   => $sex,
            'civil_status'          => $civilStatus,
            'educational_attainment'=> $education,
            'occupation'            => $occupation ?: null,
            'contact_no'            => $contact ?: null,
            'purok_street'          => $purokStreet ?: null,
            'total_family_members'  => $totalMembers,
            'is_4ps_member'         => $is4ps,
            'pwd_count'             => $pwdCount,
            'senior_citizens'       => $seniorCount,
            'barangay_id'           => (int) $currentUser['barangay_id'],
            'created_by'            => $_SESSION['user']['id'] ?? null,
        ];

        if ($totalMembers > 1) {
            // Step 2 follows. The head is only held in the session here; NOTHING is written to the
            // database until the family members pass every check, so a rejected entry never leaves
            // a half-registered household behind.
            $_SESSION['pending_head']          = $headRow;
            $_SESSION['pending_total_members'] = $totalMembers;
            header('Location: households.php?stage=2');
            exit;
        }

        try {
            db_insert('household', $headRow);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23505') throw $e;   // unique index: someone saved the same person a moment ago
            $dupHits = [['kind' => 'race', 'label' => 'Household head', 'name' => trim("$firstname $middlename $lastname"), 'dob' => $dob]];
        }

        if (!$dupHits) {
            $_SESSION['flash_success'] = 'Household saved successfully.';
            header('Location: households.php');
            exit;
        }
    } else {
        $errorMsg = $myBarangay
            ? 'Please fill in all required fields, including Sex.'
            : 'Your account has no barangay assigned — ask an MDRRMO Officer to set it.';
    }
}

// ── Stage 2: Save family composition members ──────────────────────────────────
// Every member (total family members - 1) must be fully filled in. The household head (held in the
// session since Step 1) and all members are saved together, and only if ALL of them are valid.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['stage']) && $_POST['stage'] === '2') {
    $head         = $_SESSION['pending_head'] ?? null;
    $totalMembers = (int) ($_SESSION['pending_total_members'] ?? 0);

    if (!is_array($head) || $totalMembers < 2) {
        header('Location: households.php');
        exit;
    }

    $membersToAdd = $totalMembers - 1;
    $rows = [];
    $problem = null;
    $seniorsFound = ($head && (int) person_age($head['date_of_birth'] ?? null, $head['age'] ?? null) >= HH_SENIOR_AGE) ? 1 : 0;

    for ($i = 0; $i < $membersToAdd && !$problem; $i++) {
        $n   = $i + 1;
        $fn  = trim($_POST["member_{$i}_first_name"] ?? '');
        $ln  = trim($_POST["member_{$i}_last_name"] ?? '');
        $dob = trim((string) ($_POST["member_{$i}_dob"] ?? ''));
        $age = age_from_dob($dob);
        $sex = sex_value($_POST["member_{$i}_sex"] ?? '');
        $civ = $_POST["member_{$i}_civil_status"] ?? '';
        $rel = $_POST["member_{$i}_relationship"] ?? '';
        $edu = $_POST["member_{$i}_educational_attainment"] ?? '';
        $occ = trim($_POST["member_{$i}_occupation"] ?? '');

        if ($fn === '' || $ln === '' || $occ === ''
            || !in_array($sex, ['Male', 'Female'], true)
            || !in_array($civ, CIVIL_OPTIONS, true)
            || !in_array($rel, RELATIONSHIP_OPTIONS, true)
            || !in_array($edu, EDU_OPTIONS, true)) {
            $problem = "Member {$n}: please fill in all the information.";
        } elseif ($age === null || $age > HH_MAX_AGE) {
            $problem = "Member {$n}: enter a valid Date of Birth (a real date, not later than today).";
        }
        if ($problem) break;

        if ($age >= HH_SENIOR_AGE) $seniorsFound++;
        $rows[] = [
            'first_name'             => $fn,
            'middle_name'            => trim($_POST["member_{$i}_middle_name"] ?? '') ?: null,
            'last_name'              => $ln,
            'date_of_birth'          => $dob,
            'age'                    => $age,
            'sex'                    => $sex,
            'civil_status'           => $civ,
            'relationship'           => $rel,
            'educational_attainment' => $edu,
            'occupation'             => $occ,
        ];
    }

    if (!$problem && $head && $seniorsFound > (int) ($head['senior_citizens'] ?? 0)) {
        $problem = $seniorsFound . ' people in this household are ' . HH_SENIOR_AGE . '+ years old, but Senior Citizens in Step 1 is '
                 . (int) $head['senior_citizens'] . '. Go back to Step 1 and correct it.';
    }

    if ($problem) {
        $_SESSION['flash_error'] = $problem;
        header('Location: households.php?stage=2');
        exit;
    }

    // Nobody in this list may already be recorded (any barangay), include the head just saved, or repeat within the list.
    $people = [['label' => 'Household head', 'first_name' => $head['firstname'], 'middle_name' => $head['middlename'] ?? '',
                'last_name' => $head['lastname'], 'dob' => $head['date_of_birth'] ?? '']];
    foreach ($rows as $i => $r) {
        $people[] = ['label' => 'Member ' . ($i + 1), 'first_name' => $r['first_name'], 'middle_name' => $r['middle_name'],
                     'last_name' => $r['last_name'], 'dob' => $r['date_of_birth']];
    }
    $hits = dup_check_people($people, (int) ($currentUser['barangay_id'] ?? 0));
    if ($hits) {
        $_SESSION['dup_hits'] = $hits;
        header('Location: households.php?stage=2');
        exit;
    }

    // All members or none: one transaction, so a failure never leaves half a family saved.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $newHead = db_insert('household', $head);
        foreach ($rows as $row) {
            $row['household_id'] = $newHead['household_id'];
            db_insert('family_composition', $row);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() !== '23505') throw $e;
        $_SESSION['dup_hits'] = [['kind' => 'race', 'label' => 'Someone in this household', 'name' => '', 'dob' => '']];
        header('Location: households.php?stage=2');
        exit;
    }
    unset($_SESSION['pending_head'], $_SESSION['pending_total_members']);

    $_SESSION['flash_success'] = 'Household and family composition saved.';
    header('Location: households.php');
    exit;
}

// ── Household transfer between barangays (social worker -> social worker) ───────────────────────
// The social worker of the barangay a family is MOVING TO asks; the social worker of the barangay
// the family is LEAVING approves. Nothing moves until it is approved.
$myBid = (int) ($currentUser['barangay_id'] ?? 0);
$myUid = $_SESSION['user']['id'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_transfer'])) {
    $hid     = (int) ($_POST['household_id'] ?? 0);
    $newAddr = mb_substr(trim((string) ($_POST['new_purok_street'] ?? '')), 0, 150);
    $note    = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 250);
    $hh      = $hid ? db_select_one('household', 'household_id = ?', [$hid]) : null;

    if (!$myBid) {
        $errorMsg = 'Your account has no barangay assigned — ask an MDRRMO Officer to set it.';
    } elseif (!$hh) {
        $errorMsg = 'Household not found.';
    } elseif ((int) $hh['barangay_id'] === $myBid) {
        $errorMsg = 'That household is already in your barangay.';
    } elseif ($newAddr === '') {
        $errorMsg = 'Enter the household\'s new Purok / Sitio / Street in your barangay.';
    } elseif (mt_ready() && db_query("SELECT 1 FROM household_transfer_requests WHERE household_id = ? AND request_kind = 'member' AND status = 'Pending' LIMIT 1", [$hid])->fetchColumn()) {
        $errorMsg = 'A family member of this household has a transfer request waiting for approval. Ask for the household transfer after that request is decided.';
    } elseif ($blk = mt_blockers($hid)) {
        $errorMsg = mt_blocker_message($blk, 'this household');
    } else {
        try {
            db_insert('household_transfer_requests', [
                'household_id'     => $hid,
                'from_barangay_id' => (int) $hh['barangay_id'],
                'to_barangay_id'   => $myBid,
                'new_purok_street' => $newAddr,
                'note'             => $note ?: null,
                'requested_by'     => $myUid,
            ]);
            $fromName = db_select_one('barangays', 'barangay_id = ?', [(int) $hh['barangay_id']])['name'] ?? 'the current barangay';
            $_SESSION['flash_success'] = 'Transfer requested. The social worker of Barangay ' . $fromName . ' must approve it before the household moves to your barangay.';
            header('Location: households.php');
            exit;
        } catch (PDOException $e) {
            if ($e->getCode() === '23505')      $errorMsg = 'A transfer request for this household is already waiting for approval.';
            elseif ($e->getCode() === '42P01')  $errorMsg = 'Household transfers are not set up yet. Ask the administrator to run the transfer table SQL.';
            else throw $e;
        }
    }
}

// The requesting barangay can clear a FINISHED request (approved / rejected / cancelled) from its page.
// It only hides the card; the request itself stays in the table as history.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dismiss_transfer'])) {
    $rid  = (int) ($_POST['request_id'] ?? 0);
    $req  = $rid ? db_select_one('household_transfer_requests', 'request_id = ?', [$rid]) : null;
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    $fail = null;

    if (!$req || (int) $req['to_barangay_id'] !== $myBid) {
        $fail = 'That request is not yours to dismiss.';
    } elseif ($req['status'] === 'Pending') {
        $fail = 'A pending request cannot be dismissed. Cancel it first.';
    } else {
        try {
            db_query('UPDATE household_transfer_requests SET requester_dismissed = true WHERE request_id = ?', [$rid]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42703') throw $e;
            $fail = 'Dismissing is not set up yet. Ask the administrator to run the requester_dismissed SQL.';
        }
    }
    if ($ajax) { http_response_code($fail ? 422 : 204); exit; }
    if ($fail) $errorMsg = $fail; else { header('Location: households.php'); exit; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['approve_transfer']) || isset($_POST['reject_transfer']) || isset($_POST['cancel_transfer']))) {
    $rid = (int) ($_POST['request_id'] ?? 0);
    $req = $rid ? db_select_one('household_transfer_requests', 'request_id = ?', [$rid]) : null;
    $reviewNote = mb_substr(trim((string) ($_POST['review_note'] ?? '')), 0, 250);

    if (!$req || $req['status'] !== 'Pending') {
        $errorMsg = 'That transfer request is no longer pending.';
    } elseif (isset($_POST['cancel_transfer'])) {
        // Only the requesting barangay can withdraw its own request.
        if ((int) $req['to_barangay_id'] !== $myBid) {
            $errorMsg = 'You can only cancel your own barangay\'s requests.';
        } else {
            db_query("UPDATE household_transfer_requests SET status = 'Cancelled', reviewed_by = ?, reviewed_at = now() WHERE request_id = ? AND status = 'Pending'", [$myUid, $rid]);
            $_SESSION['flash_success'] = 'Transfer request cancelled.';
            header('Location: households.php');
            exit;
        }
    } elseif ((int) $req['from_barangay_id'] !== $myBid) {
        // Approving / rejecting belongs to the barangay the family is leaving.
        $errorMsg = 'Only the social worker of the barangay the household is leaving can approve or reject this request.';
    } elseif (isset($_POST['reject_transfer'])) {
        db_query("UPDATE household_transfer_requests SET status = 'Rejected', reviewed_by = ?, reviewed_at = now(), review_note = ? WHERE request_id = ? AND status = 'Pending'",
                 [$myUid, $reviewNote ?: null, $rid]);
        $_SESSION['flash_success'] = 'Transfer request rejected.';
        header('Location: households.php');
        exit;
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $isMember = ($req['request_kind'] ?? 'household') === 'member';
            $blk = mt_blockers((int) $req['household_id'], $isMember ? (int) $req['composition_id'] : null);   // checked in / casualty in an Active event

            if ($blk) {
                $pdo->rollBack();
                $errorMsg = mt_blocker_message($blk, $isMember ? ($req['member_name'] ?: 'this person') : 'this household');
            } elseif ($isMember) {
                // One family member moves: join an existing household, or leave and become the head of a new one.
                $a = db_query("UPDATE household_transfer_requests SET status = 'Approved', reviewed_by = ?, reviewed_at = now(), review_note = ? WHERE request_id = ? AND status = 'Pending'",
                              [$myUid, $reviewNote ?: null, $rid])->rowCount();
                $src = db_select_one('household', 'household_id = ? AND barangay_id = ?', [(int) $req['household_id'], (int) $req['from_barangay_id']]);
                if ($a !== 1 || !$src) throw new RuntimeException('This request can no longer be carried out (the household changed or was removed). Please refresh the page.');

                if (!empty($req['to_household_id'])) {
                    $dst = db_select_one('household', 'household_id = ? AND barangay_id = ?', [(int) $req['to_household_id'], (int) $req['to_barangay_id']]);
                    if (!$dst) throw new RuntimeException('The household this person was going to join is no longer in the requesting barangay. Reject this request and ask for a new one.');
                    $who = mt_move_member_into((int) $req['composition_id'], (int) $req['household_id'], (int) $req['to_household_id'], (string) $req['member_relationship']);
                } else {
                    [, $who] = mt_member_to_new_household((int) $req['composition_id'], (int) $req['household_id'], (int) $req['to_barangay_id'],
                                                          (string) $req['new_purok_street'], (string) ($req['new_contact_no'] ?? ''), (string) ($req['new_is_4ps_member'] ?: 'No'), $myUid);
                }
                $pdo->commit();
                $_SESSION['flash_success'] = $who . ' was moved to the new barangay. Please review the PWD count of this household, since it is not recorded per person.';
                header('Location: households.php');
                exit;
            } else {
                // Whole household: mark the request and move the household (head + all family members) in ONE transaction.
                $a = db_query("UPDATE household_transfer_requests SET status = 'Approved', reviewed_by = ?, reviewed_at = now(), review_note = ? WHERE request_id = ? AND status = 'Pending'",
                              [$myUid, $reviewNote ?: null, $rid])->rowCount();
                $b = db_query('UPDATE household SET barangay_id = ?, purok_street = ? WHERE household_id = ? AND barangay_id = ?',
                              [(int) $req['to_barangay_id'], $req['new_purok_street'], (int) $req['household_id'], (int) $req['from_barangay_id']])->rowCount();
                if ($a !== 1 || $b !== 1) {
                    $pdo->rollBack();
                    $errorMsg = 'This household can no longer be transferred (it changed or was removed). Please refresh the page.';
                } else {
                    mt_cancel_pending_for_household((int) $req['household_id'], 'The household was transferred to another barangay.');
                    $pdo->commit();
                    $_SESSION['flash_success'] = 'Transfer approved. The household now belongs to the new barangay.';
                    header('Location: households.php');
                    exit;
                }
            }
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorMsg = $e->getMessage();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e->getCode() !== '23505') throw $e;
            $errorMsg = 'This person is already recorded as a household head (saved a moment ago). Please refresh the page.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

// ── Transfer of ONE family member ─────────────────────────────────────────────
// (1) member of another barangay joins one of OUR households, or (2) leaves and becomes the head of a new household here.
// Same rule as a household transfer: we ask, the barangay they are leaving approves.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_member_transfer'])) {
    $cid   = (int) ($_POST['composition_id'] ?? 0);
    $mode  = ($_POST['mode'] ?? '') === 'join' ? 'join' : 'new_head';
    $toHid = (int) ($_POST['to_household_id'] ?? 0);
    $rel   = (string) ($_POST['relationship'] ?? '');
    $addr  = mb_substr(trim((string) ($_POST['new_purok_street'] ?? '')), 0, 150);
    $phone = trim((string) ($_POST['contact_no'] ?? ''));
    $is4ps = (string) ($_POST['is_4ps_member'] ?? '');
    $note  = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 250);
    $mem   = $cid ? db_query('SELECT f.*, h.barangay_id AS from_bid, h.household_id AS from_hid FROM family_composition f JOIN household h ON h.household_id = f.household_id WHERE f.composition_id = ?', [$cid])->fetch() : null;
    $tgt   = ($mode === 'join' && $toHid) ? db_select_one('household', 'household_id = ? AND barangay_id = ?', [$toHid, $myBid]) : null;
    $mName = $mem ? mt_member_name($mem) : '';

    if (!mt_ready()) {
        $errorMsg = 'Member transfers are not set up yet. Ask the administrator to run migration_member_transfer.sql.';
    } elseif (!$myBid) {
        $errorMsg = 'Your account has no barangay assigned — ask an MDRRMO Officer to set it.';
    } elseif (!$mem) {
        $errorMsg = 'Family member not found.';
    } elseif ((int) $mem['from_bid'] === $myBid) {
        $errorMsg = $mName . ' is already in your barangay. Use "Move" in Edit Household to change their household.';
    } elseif ($mode === 'join' && !$tgt) {
        $errorMsg = 'Choose a household in your barangay for this person to join.';
    } elseif ($mode === 'join' && !in_array($rel, RELATIONSHIP_OPTIONS, true)) {
        $errorMsg = 'Choose how this person is related to the head of the household they are joining.';
    } elseif ($mode === 'new_head' && (mt_member_age($mem) < HH_MIN_HEAD_AGE)) {
        $errorMsg = $mName . ' is under ' . HH_MIN_HEAD_AGE . ', so they cannot head a household. Add them to an existing household instead.';
    } elseif ($mode === 'new_head' && $addr === '') {
        $errorMsg = 'Enter the new Purok / Sitio / Street in your barangay.';
    } elseif ($mode === 'new_head' && $phone !== '' && !preg_match('/^\d{11}$/', $phone)) {
        $errorMsg = 'Contact No. must be 11 digits.';
    } elseif ($mode === 'new_head' && !in_array($is4ps, ['Yes', 'No'], true)) {
        $errorMsg = 'Choose whether the new household is a 4P\'s member.';
    } elseif (db_query("SELECT 1 FROM household_transfer_requests WHERE household_id = ? AND request_kind = 'household' AND status = 'Pending' LIMIT 1", [(int) $mem['from_hid']])->fetchColumn()) {
        $errorMsg = 'The whole household of ' . $mName . ' has a transfer request waiting for approval. Wait until it is decided.';
    } elseif ($blk = mt_blockers((int) $mem['from_hid'], $cid)) {
        $errorMsg = mt_blocker_message($blk, $mName);
    } else {
        try {
            db_insert('household_transfer_requests', [
                'request_kind'        => 'member',
                'household_id'        => (int) $mem['from_hid'],
                'composition_id'      => $cid,
                'member_name'         => $mName,
                'from_barangay_id'    => (int) $mem['from_bid'],
                'to_barangay_id'      => $myBid,
                'to_household_id'     => $mode === 'join' ? (int) $tgt['household_id'] : null,
                'member_relationship' => $mode === 'join' ? $rel : null,
                'new_purok_street'    => $mode === 'join' ? ((string) ($tgt['purok_street'] ?? '') ?: '—') : $addr,
                'new_contact_no'      => $mode === 'new_head' ? ($phone ?: null) : null,
                'new_is_4ps_member'   => $mode === 'new_head' ? $is4ps : null,
                'note'                => $note ?: null,
                'requested_by'        => $myUid,
            ]);
            $fromName = db_select_one('barangays', 'barangay_id = ?', [(int) $mem['from_bid']])['name'] ?? 'the current barangay';
            $_SESSION['flash_success'] = 'Transfer requested. The social worker of Barangay ' . $fromName . ' must approve it before ' . $mName . ' moves to your barangay.';
            header('Location: households.php');
            exit;
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') $errorMsg = 'A transfer request for ' . $mName . ' is already waiting for approval.';
            else throw $e;
        }
    }
}

// Move a member of OUR barangay to another household of ours, or into a household of their own. No approval needed.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_member'])) {
    $cid   = (int) ($_POST['composition_id'] ?? 0);
    $fromH = (int) ($_POST['household_id'] ?? 0);
    $mode  = ($_POST['mode'] ?? '') === 'join' ? 'join' : 'new_head';
    $toHid = (int) ($_POST['to_household_id'] ?? 0);
    $rel   = (string) ($_POST['relationship'] ?? '');
    $addr  = mb_substr(trim((string) ($_POST['new_purok_street'] ?? '')), 0, 150);
    $phone = trim((string) ($_POST['contact_no'] ?? ''));
    $is4ps = (string) ($_POST['is_4ps_member'] ?? '');
    $src   = $fromH ? db_select_one('household', 'household_id = ?', [$fromH]) : null;
    $mem   = ($src && $cid) ? db_select_one('family_composition', 'composition_id = ? AND household_id = ?', [$cid, $fromH]) : null;
    $dst   = ($mode === 'join' && $toHid) ? db_select_one('household', 'household_id = ?', [$toHid]) : null;
    $mName = $mem ? mt_member_name($mem) : '';

    if (!$src || (int) $src['barangay_id'] !== $myBid) {
        $errorMsg = 'You can only move members of households in your own barangay.';
    } elseif (!$mem) {
        $errorMsg = 'Family member not found in that household.';
    } elseif ($mode === 'join' && (!$dst || (int) $dst['barangay_id'] !== $myBid)) {
        $errorMsg = 'Choose a household in your own barangay. To move someone to another barangay, ask the social worker there to register them and request the transfer.';
    } elseif ($blk = mt_blockers($fromH, $cid)) {
        $errorMsg = mt_blocker_message($blk, $mName);
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            if ($mode === 'join') {
                mt_move_member_into($cid, $fromH, $toHid, $rel);
                $_SESSION['flash_success'] = $mName . ' was moved to the household of ' . trim($dst['firstname'] . ' ' . $dst['lastname']) . '.';
            } else {
                mt_member_to_new_household($cid, $fromH, $myBid, $addr, $phone, $is4ps, $myUid);
                $_SESSION['flash_success'] = $mName . ' now heads a new household.';
            }
            $pdo->commit();
            $_SESSION['flash_success'] .= ' Please review the PWD count of the household they left, since it is not recorded per person.';
            header('Location: households.php');
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorMsg = $e->getMessage();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e->getCode() !== '23505') throw $e;
            $errorMsg = $mName . ' is already recorded in the system (saved a moment ago). Please refresh the page.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

// ── Add a family member to an existing household ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_member'])) {
    $hid    = (int) ($_POST['household_id'] ?? 0);
    $target = $hid ? db_select_one('household', 'household_id = ?', [$hid]) : null;
    $myBid  = (int) ($currentUser['barangay_id'] ?? 0);

    $fn  = trim($_POST['first_name'] ?? '');
    $ln  = trim($_POST['last_name'] ?? '');
    $mn  = trim($_POST['middle_name'] ?? '');
    $dob = trim((string) ($_POST['date_of_birth'] ?? ''));
    $age = age_from_dob($dob);
    $sex = sex_value($_POST['sex'] ?? '');
    $civ = $_POST['civil_status'] ?? '';
    $rel = $_POST['relationship'] ?? '';
    $edu = $_POST['educational_attainment'] ?? '';
    $occ = trim($_POST['occupation'] ?? '');

    $memberCount = $target ? (int) db_query('SELECT COUNT(*) FROM family_composition WHERE household_id = ?', [$hid])->fetchColumn() : 0;

    if (!$target) {
        $errorMsg = 'Household not found.';
    } elseif ((int) $target['barangay_id'] !== $myBid) {
        $errorMsg = 'You can only add members to households in your own barangay.';
    } elseif ($memberCount + 1 >= HH_MAX_MEMBERS) {
        $errorMsg = 'This household already has the maximum of ' . HH_MAX_MEMBERS . ' people (head included).';
    } elseif ($fn === '' || $ln === '' || $occ === ''
              || !in_array($sex, ['Male', 'Female'], true)
              || !in_array($civ, CIVIL_OPTIONS, true)
              || !in_array($rel, RELATIONSHIP_OPTIONS, true)
              || !in_array($edu, EDU_OPTIONS, true)) {
        $errorMsg = 'Please fill in all the information for the new family member.';
    } elseif ($age === null || $age > HH_MAX_AGE) {
        $errorMsg = 'Enter a valid Date of Birth for the new member (a real date, not later than today).';
    } elseif ($dupHits = dup_check_people([[
                'label' => 'New member', 'first_name' => $fn, 'middle_name' => $mn, 'last_name' => $ln, 'dob' => $dob,
                'target_household_id' => $hid, 'relationship' => $rel,
            ]], $myBid)) {
        // Already recorded (any barangay, including the head of this very household): nothing is saved.
    } else {
        // New totals: people recorded now = head + members + this one. Never lower a larger declared total
        // (the household may still be incomplete), and a new senior is added to the senior count.
        $newTotal   = max((int) $target['total_family_members'], $memberCount + 2);
        $newSeniors = (int) $target['senior_citizens'] + ($age >= HH_SENIOR_AGE ? 1 : 0);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            db_insert('family_composition', [
                'household_id'           => $hid,
                'first_name'             => $fn,
                'middle_name'            => $mn ?: null,
                'last_name'              => $ln,
                'date_of_birth'          => $dob,
                'age'                    => $age,
                'sex'                    => $sex,
                'civil_status'           => $civ,
                'relationship'           => $rel,
                'educational_attainment' => $edu,
                'occupation'             => $occ,
            ]);
            db_update('household', ['total_family_members' => $newTotal, 'senior_citizens' => $newSeniors], 'household_id = ?', [$hid]);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ($e->getCode() !== '23505') throw $e;   // unique index: the same person was saved a moment ago
            $dupHits = [['kind' => 'race', 'label' => 'New member', 'name' => trim("$fn $mn $ln"), 'dob' => $dob]];
        }

        if (!$dupHits) {
            $_SESSION['flash_success'] = trim("$fn $ln") . ' was added to the household.';
            header('Location: households.php');
            exit;
        }
    }
}

// ── Edit household ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_household'])) {
    $id     = $_POST['household_id'] ?? '';
    $target = db_select_one('household', 'household_id = ?', [$id]);

    if (!$target) {
        $errorMsg = 'Household not found.';
    } elseif ((int) $target['barangay_id'] !== (int) ($currentUser['barangay_id'] ?? 0)) {
        $errorMsg = 'You can only edit households in your own barangay.';
    } elseif (($editAge = age_from_dob((string) ($_POST['date_of_birth'] ?? ''))) === null || $editAge > HH_MAX_AGE) {
        $errorMsg = 'Enter a valid Date of Birth for the household head (a real date, not later than today).';
    } elseif ($editAge < HH_MIN_HEAD_AGE) {
        $errorMsg = 'The household head must be at least ' . HH_MIN_HEAD_AGE . ' years old based on the Date of Birth.';
    } elseif (array_filter((array) ($_POST['member_ids'] ?? []), function ($cid, $ix) {
        // A member's Date of Birth may stay empty only for older records that never had one.
        $v = trim((string) ($_POST["comp_{$ix}_dob"] ?? ''));
        return $cid && $v !== '' && (($a = age_from_dob($v)) === null || $a > HH_MAX_AGE);
    }, ARRAY_FILTER_USE_BOTH)) {
        $errorMsg = 'A family member has an invalid Date of Birth (must be a real date, not later than today).';
    } elseif (($countsError = hh_edit_counts($_POST, $target, (int) $editAge, $newCounts)) !== null) {
        $errorMsg = $countsError;
    } elseif ($dupHits = dup_check_people(hh_edit_people($_POST, (int) $id), (int) ($currentUser['barangay_id'] ?? 0))) {
        // Someone on this form is already recorded: nothing is saved; the modal is shown below.
    } else {
        db_update('household', [
            'firstname'              => trim($_POST['first_name'] ?? ''),
            'middlename'             => trim($_POST['middle_name'] ?? '') ?: null,
            'lastname'               => trim($_POST['last_name'] ?? ''),
            'nameextension'          => trim($_POST['name_extension'] ?? '') ?: null,
            'age'                    => $editAge,
            'date_of_birth'          => trim((string) $_POST['date_of_birth']),
            'sex'                    => sex_value($_POST['sex'] ?? ''),
            'civil_status'           => $_POST['civil_status'] ?? '',
            'educational_attainment' => $_POST['educational_attainment'] ?? '',
            'occupation'             => trim($_POST['occupation'] ?? '') ?: null,
            'contact_no'             => trim($_POST['contact_no'] ?? '') ?: null,
            'purok_street'           => trim($_POST['purok_street'] ?? '') ?: null,
            'total_family_members'   => $newCounts[0],
            'is_4ps_member'          => $_POST['is_4ps_member'] ?? 'No',
            'pwd_count'              => $newCounts[1],
            'senior_citizens'        => $newCounts[2],
        ], 'household_id = ?', [$id]);

        // Update each family composition member submitted in the edit form
        $memberIds = $_POST['member_ids'] ?? [];
        foreach ($memberIds as $idx => $compId) {
            if (!$compId) continue;
            $mDob  = trim((string) ($_POST["comp_{$idx}_dob"] ?? ''));
            $mData = [
                'first_name'             => trim($_POST["comp_{$idx}_first_name"] ?? ''),
                'middle_name'            => trim($_POST["comp_{$idx}_middle_name"] ?? '') ?: null,
                'last_name'              => trim($_POST["comp_{$idx}_last_name"] ?? ''),
                'sex'                    => sex_value($_POST["comp_{$idx}_sex"] ?? ''),
                'civil_status'           => $_POST["comp_{$idx}_civil_status"] ?? '',
                'relationship'           => trim($_POST["comp_{$idx}_relationship"] ?? '') ?: null,
                'educational_attainment' => $_POST["comp_{$idx}_educational_attainment"] ?? '',
                'occupation'             => trim($_POST["comp_{$idx}_occupation"] ?? '') ?: null,
            ];
            if ($mDob !== '') { $mData['date_of_birth'] = $mDob; $mData['age'] = age_from_dob($mDob); }
            db_update('family_composition', $mData, 'composition_id = ?', [$compId]);
        }

        $_SESSION['flash_success'] = 'Household updated.';
        header('Location: households.php');
        exit;
    }
}

// ── Stage 2: Back to Step 1 (nothing has been saved yet, so just discard the held head and reopen the form) ──
if (isset($_GET['stage']) && $_GET['stage'] === 'back') {
    unset($_SESSION['pending_head'], $_SESSION['pending_total_members']);
    header('Location: households.php?reopen=1');
    exit;
}

require '../includes/layout.php';
page_start('Household Management');

if (isset($_SESSION['flash_error'])) {
    $errorMsg = $_SESSION['flash_error'];
    unset($_SESSION['flash_error']);
}
if (isset($_SESSION['flash_success'])) {
    $successMsg = $_SESSION['flash_success'];
    unset($_SESSION['flash_success']);
}

if (isset($_SESSION['dup_hits'])) {
    $dupHits = $_SESSION['dup_hits'];
    unset($_SESSION['dup_hits']);
}

$stage2 = isset($_GET['stage']) && $_GET['stage'] === '2' && is_array($_SESSION['pending_head'] ?? null);
$stage2TotalMembers = $stage2 ? (int) ($_SESSION['pending_total_members'] ?? 1) : 1;
$stage2Head = $stage2 ? $_SESSION['pending_head'] : null;

// ── Household list data ───────────────────────────────────────────────────────
$households = db_query('SELECT h.*, b.name AS barangay FROM household h JOIN barangays b ON b.barangay_id = h.barangay_id WHERE h.barangay_id = ? ORDER BY h.household_id DESC', [(int) ($currentUser['barangay_id'] ?? 0)])->fetchAll();
$totalHouseholds = count($households);
$fourPsCount     = count(array_filter($households, fn($h) => $h['is_4ps_member'] === 'Yes'));
$totalPwd        = array_sum(array_column($households, 'pwd_count'));
$totalSeniors    = array_sum(array_column($households, 'senior_citizens'));

// Transfer requests: those waiting for MY approval, and the ones my barangay made.
$transfersIn = $transfersOut = [];
try {
    // The member-transfer columns exist only after migration_member_transfer.sql has been run.
    $tHead = mt_ready() ? "NULLIF(btrim(concat_ws(' ', th.firstname, th.lastname)), '') AS to_head_name," : '';
    $tJoin = mt_ready() ? 'LEFT JOIN household th ON th.household_id = t.to_household_id' : '';
    $tSelect = "SELECT t.*, h.firstname, h.middlename, h.lastname, h.nameextension, h.date_of_birth, h.total_family_members,
                       h.purok_street AS current_purok, fb.name AS from_barangay, tb.name AS to_barangay,
                       {$tHead}
                       NULLIF(btrim(concat_ws(' ', u.first_name, u.last_name)), '') AS requester,
                       NULLIF(btrim(concat_ws(' ', r.first_name, r.last_name)), '') AS reviewer
                FROM household_transfer_requests t
                JOIN household h   ON h.household_id = t.household_id
                JOIN barangays fb  ON fb.barangay_id = t.from_barangay_id
                JOIN barangays tb  ON tb.barangay_id = t.to_barangay_id
                {$tJoin}
                LEFT JOIN users u  ON u.user_id = t.requested_by
                LEFT JOIN users r  ON r.user_id = t.reviewed_by";
    $transfersIn = db_query($tSelect . " WHERE t.from_barangay_id = ? AND t.status = 'Pending' ORDER BY t.requested_at", [$myBid])->fetchAll();
    $outWhere    = " WHERE t.to_barangay_id = ? AND (t.status = 'Pending' OR t.reviewed_at > now() - interval '30 days')";
    try {
        $transfersOut = db_query($tSelect . $outWhere . ' AND NOT t.requester_dismissed ORDER BY t.requested_at DESC LIMIT 15', [$myBid])->fetchAll();
    } catch (PDOException $e) {
        if ($e->getCode() !== '42703') throw $e;   // requester_dismissed not added yet: show everything for now
        $transfersOut = db_query($tSelect . $outWhere . ' ORDER BY t.requested_at DESC LIMIT 15', [$myBid])->fetchAll();
    }
} catch (PDOException $e) {
    if ($e->getCode() !== '42P01') throw $e;   // table not created yet: just hide the section
}
$fmtWhen = function ($ts) {
    if (!$ts) return '';
    try { return (new DateTime($ts))->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y g:i A'); } catch (Exception $e) { return (string) $ts; }
};
?>

<div class="sw-household-list">
    <div class="page-head sw-section-head">
        <div class="assigned-label">Assigned Barangay:<strong><?= htmlspecialchars($myBarangay ?: '—') ?></strong></div>
        <button class="btn btn-primary" onclick="openModal('householdModal')">Add Household</button>
    </div>

    <?php if ($successMsg): ?>
        <div class="alert alert-success mb"><?= htmlspecialchars($successMsg) ?></div>
    <?php endif; ?>
    <?php if ($errorMsg): ?>
        <div class="alert alert-danger mb"><?= htmlspecialchars($errorMsg) ?></div>
    <?php endif; ?>

    <?php if ($transfersIn): ?>
    <div class="card transfer-card transfer-incoming">
        <div class="transfer-title">Transfer requests waiting for your approval <span class="badge b-yellow"><?= count($transfersIn) ?></span></div>
        <p class="transfer-help">These families, or family members, want to move out of Barangay <?= htmlspecialchars($myBarangay) ?>. Approving a household moves the head and all family members; approving a family member moves only that person.</p>
        <?php foreach ($transfersIn as $t):
            $tName = preg_replace('/\s+/', ' ', trim(implode(' ', array_filter([$t['firstname'], $t['middlename'], $t['lastname'], $t['nameextension']]))));
            $isM   = ($t['request_kind'] ?? 'household') === 'member';
            $hName = $tName;                                                        // the household head
            if ($isM) $tName = $t['member_name'] ?: 'A family member';
            $tAttr = 'data-name="' . htmlspecialchars($tName) . '" data-to="' . htmlspecialchars($t['to_barangay']) . '"'
                   . ' data-kind="' . ($isM ? 'member' : 'household') . '" data-mode="' . (!empty($t['to_household_id']) ? 'join' : 'new_head') . '"'
                   . ' data-target="' . htmlspecialchars((string) ($t['to_head_name'] ?? '')) . '" data-head="' . htmlspecialchars($hName) . '"';
        ?>
        <div class="transfer-row">
            <div class="transfer-info">
                <?php if ($isM): ?>
                <div><strong><?= htmlspecialchars($tName) ?></strong> <span class="badge b-gray">Family member</span> <span class="transfer-meta">· of <?= htmlspecialchars($hName) ?>'s household</span></div>
                <div>Moving to <strong>Barangay <?= htmlspecialchars($t['to_barangay']) ?></strong>,
                    <?php if (!empty($t['to_household_id'])): ?>to join the household of <strong><?= htmlspecialchars($t['to_head_name'] ?: 'another household') ?></strong> as <?= htmlspecialchars((string) $t['member_relationship']) ?>
                    <?php else: ?>to start a new household at <?= htmlspecialchars($t['new_purok_street'] ?: '—') ?><?php endif; ?></div>
                <?php else: ?>
                <div><strong><?= htmlspecialchars($tName) ?></strong> <span class="transfer-meta">· born <?= htmlspecialchars($t['date_of_birth'] ?? 'not recorded') ?> · <?= (int) $t['total_family_members'] ?> in household</span></div>
                <div>Moving to <strong>Barangay <?= htmlspecialchars($t['to_barangay']) ?></strong>, new address: <?= htmlspecialchars($t['new_purok_street'] ?: '—') ?></div>
                <?php endif; ?>
                <div class="transfer-meta">Requested by <?= htmlspecialchars($t['requester'] ?: 'a social worker') ?> · <?= htmlspecialchars($fmtWhen($t['requested_at'])) ?></div>
                <?php if (!empty($t['note'])): ?><div class="transfer-note">“<?= htmlspecialchars($t['note']) ?>”</div><?php endif; ?>
            </div>
            <div class="transfer-actions">
                <button type="button" class="btn btn-primary" data-transfer="approve" data-request-id="<?= (int) $t['request_id'] ?>" <?= $tAttr ?>>Approve</button>
                <button type="button" class="btn btn-reject" data-transfer="reject" data-request-id="<?= (int) $t['request_id'] ?>" <?= $tAttr ?>>Reject</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($transfersOut): ?>
    <div class="transfer-group" id="transferGroup">
        <div class="transfer-title transfer-group-title">Your transfer requests</div>
        <?php foreach ($transfersOut as $t):
            $tName = preg_replace('/\s+/', ' ', trim(implode(' ', array_filter([$t['firstname'], $t['middlename'], $t['lastname'], $t['nameextension']]))));
            $isM   = ($t['request_kind'] ?? 'household') === 'member';
            $hName = $tName;
            if ($isM) $tName = $t['member_name'] ?: 'A family member';
            $badge = ['Pending' => 'b-yellow', 'Approved' => 'b-green', 'Rejected' => 'b-red', 'Cancelled' => 'b-gray'][$t['status']] ?? 'b-gray';
            $done  = $t['status'] !== 'Pending';
        ?>
        <div class="card transfer-card transfer-mini">
            <?php if ($done): ?>
            <form method="post" class="transfer-close" data-transfer-dismiss>
                <input type="hidden" name="request_id" value="<?= (int) $t['request_id'] ?>">
                <button name="dismiss_transfer" value="1" class="icon-btn" aria-label="Remove this card" title="Remove this card"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </form>
            <?php endif; ?>
            <div class="transfer-row">
                <div class="transfer-info">
                    <div><strong><?= htmlspecialchars($tName) ?></strong> <?php if ($isM): ?><span class="badge b-gray">Family member</span> <?php endif; ?><span class="badge <?= $badge ?>"><?= htmlspecialchars($t['status']) ?></span></div>
                    <div class="transfer-meta">From Barangay <?= htmlspecialchars($t['from_barangay']) ?> · requested <?= htmlspecialchars($fmtWhen($t['requested_at'])) ?><?php if ($done && $t['reviewed_at']): ?> · <?= strtolower(htmlspecialchars($t['status'])) ?> <?= htmlspecialchars($fmtWhen($t['reviewed_at'])) ?><?= $t['reviewer'] ? ' by ' . htmlspecialchars($t['reviewer']) : '' ?><?php endif; ?></div>
                    <?php if (in_array($t['status'], ['Rejected', 'Cancelled'], true) && !empty($t['review_note'])): ?><div class="transfer-note"><?= $t['status'] === 'Rejected' ? 'Reason: ' : '' ?><?= htmlspecialchars($t['review_note']) ?></div><?php endif; ?>
                </div>
                <?php if (!$done): ?>
                <div class="transfer-actions">
                    <button type="button" class="btn btn-light" data-transfer="cancel" data-request-id="<?= (int) $t['request_id'] ?>" data-name="<?= htmlspecialchars($tName) ?>" data-to="<?= htmlspecialchars($t['from_barangay']) ?>" data-kind="<?= $isM ? 'member' : 'household' ?>" data-head="<?= htmlspecialchars($hName) ?>">Cancel request</button>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="sw-summary-title">Household Summary</div>
    <div class="grid g4">
        <?php foreach([
            [$totalHouseholds, 'Total Households'],
            [$fourPsCount, "4P's Member Households"],
            [$totalPwd, 'Total PWD'],
            [$totalSeniors, 'Total Senior Citizens']
        ] as $s): ?>
            <div class="card sw-summary-card">
                <div class="stat-label"><?= htmlspecialchars($s[1]) ?></div>
                <div class="stat-value"><?= htmlspecialchars($s[0]) ?></div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="sw-records-title">Household Records</div>
    <label class="sw-search">
        <span aria-hidden="true"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg></span>
        <input type="search" id="swSearch" placeholder="Search..." autocomplete="off">
    </label>
    <div class="sw-records">
        <div class="table-wrap">
            <table class="table sw-table" id="swTable">
                <thead>
                    <tr>
                        <th>Family Head Name</th>
                        <th>Members</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($households)): ?>
                        <tr><td colspan="3" class="empty">No households recorded yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach($households as $h):
                        $fullName = preg_replace('/\s+/', ' ', trim(implode(' ', array_filter([
                            $h['firstname'], $h['middlename'], $h['lastname'], $h['nameextension']
                        ]))));
                    ?>
                        <tr data-search="<?= htmlspecialchars(strtolower($fullName)) ?>">
                            <td><strong><?= htmlspecialchars($fullName) ?></strong></td>
                            <td><?= htmlspecialchars($h['total_family_members']) ?></td>
                            <td class="sw-record-actions">
                                <button class="btn btn-dark-sm" onclick="openModal('viewModal-<?= $h['household_id'] ?>')">View</button>
                                <button class="btn btn-dark-sm" onclick="openModal('editModal-<?= $h['household_id'] ?>')">Edit</button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="swNoMatch" hidden><td colspan="3" class="empty">No households match your search.</td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
<script>document.addEventListener('DOMContentLoaded', function () { mdBindSearch('swSearch', 'swTable', 'swNoMatch'); });</script>

<!-- Step 1: Add Household -->
<div id="householdModal" class="modal">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Add Household</h2>
                <div class="mini">Step 1 of 2: Household Head Information</div>
            </div>
            <button class="icon-btn" onclick="closeModal('householdModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>

        <form method="post" data-hh-head data-max-members="<?= HH_MAX_MEMBERS ?>" data-max-age="<?= HH_MAX_AGE ?>" data-senior-age="<?= HH_SENIOR_AGE ?>">
            <input type="hidden" name="stage" value="1">
            <div class="form-grid">
                <div class="field"><label>First Name</label><input name="first_name" placeholder="e.g. Juan" required></div>
                <div class="field"><label>Middle Name</label><input name="middle_name" placeholder="e.g. Ramos"></div>
                <div class="field"><label>Last Name</label><input name="last_name" placeholder="e.g. Dela Cruz" required></div>

                <div class="field"><label>Name Extension</label><input name="name_extension" placeholder="e.g. Jr., III (Optional)"></div>
                <div class="field"><label>Date of Birth</label><input type="date" name="date_of_birth" required><small class="field-hint">Household head must be <?= HH_MIN_HEAD_AGE ?> or older</small></div>
                <div class="field"><label>Sex</label>
                    <select name="sex" required><option value="" disabled selected>Select sex</option><option value="M">Male</option><option value="F">Female</option></select>
                </div>

                <div class="field"><label>Civil Status</label>
                    <select name="civil_status" required><option value="" disabled selected>Select status</option><?php foreach (CIVIL_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select>
                </div>
                <div class="field"><label>Educational Attainment</label>
                    <select name="educational_attainment" required><option value="" disabled selected>Select education</option><?php foreach (EDU_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select>
                </div>
                <div class="field"><label>Occupation</label><input name="occupation" placeholder="e.g. Carpenter"></div>

                <div class="field"><label>Contact No.</label><input name="contact_no" maxlength="11" pattern="\d{11}" placeholder="e.g. 0917XXXXXXX"></div>
                <div class="field"><label>4P's Member</label>
                    <select name="is_4ps_member" required><option value="" disabled selected>Select Yes / No</option><option value="No">No</option><option value="Yes">Yes</option></select>
                </div>

                <div class="field" style="grid-column:1/-1"><label>Purok / Sitio / Street</label><input name="purok_street" maxlength="150" placeholder="e.g. Purok 3, Sitio Mabini" required></div>

                <div class="field"><label>Total Family Members</label><input type="number" name="total_family_members" data-int min="1" max="<?= HH_MAX_MEMBERS ?>" step="1" inputmode="numeric" value="1" required><small class="field-hint">1–<?= HH_MAX_MEMBERS ?> including the head</small></div>
                <div class="field"><label>PWDs in Household</label><input type="number" name="pwd_count" data-int min="0" max="<?= HH_MAX_MEMBERS ?>" step="1" inputmode="numeric" value="0" required><small class="field-hint">Cannot exceed total family members</small></div>
                <div class="field"><label>Senior Citizens</label><input type="number" name="senior_citizens" data-int min="0" max="<?= HH_MAX_MEMBERS ?>" step="1" inputmode="numeric" value="0" required><small class="field-hint">Cannot exceed total family members</small></div>
            </div>

            <div class="actions">
                <button type="button" class="btn btn-light" onclick="closeModal('householdModal')">Cancel</button>
                <button class="btn btn-primary">Enter Family Composition</button>
            </div>
        </form>
    </div>
</div>

<!-- Step 2: Add Family Composition. It remains a modal so the household list stays behind it. -->
<?php if ($stage2): ?>
<div id="stage2Modal" class="modal show">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Add Household</h2>
                <div class="mini">Step 2 of 2: Family Composition Information</div>
            </div>
            <button class="icon-btn" onclick="window.location='households.php?stage=back'" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>

        <form method="post" data-hh-members data-max-age="<?= HH_MAX_AGE ?>" data-head-age="<?= (int) person_age($stage2Head['date_of_birth'] ?? null, $stage2Head['age'] ?? null) ?>" data-seniors="<?= (int) ($stage2Head['senior_citizens'] ?? 0) ?>" data-senior-age="<?= HH_SENIOR_AGE ?>" novalidate>
            <input type="hidden" name="stage" value="2">
            <?php $membersToAdd = max(1, $stage2TotalMembers - 1); ?>
            <?php for ($i = 0; $i < $membersToAdd; $i++): ?>
                <div class="sw-modal-section-title">Member <?= $i + 1 ?></div>
                <div class="form-grid">
                    <div class="field"><label>First Name</label><input name="member_<?= $i ?>_first_name" placeholder="e.g. Juan" required pattern="\S.*" title="This field is required"></div>
                    <div class="field"><label>Middle Name</label><input name="member_<?= $i ?>_middle_name" placeholder="e.g. Ramos (optional)"></div>
                    <div class="field"><label>Last Name</label><input name="member_<?= $i ?>_last_name" placeholder="e.g. Dela Cruz" required pattern="\S.*" title="This field is required"></div>
                    <div class="field"><label>Date of Birth</label><input type="date" name="member_<?= $i ?>_dob" required></div>
                    <div class="field"><label>Sex</label>
                        <select name="member_<?= $i ?>_sex" required><option value="" disabled selected>Select sex</option><option value="M">Male</option><option value="F">Female</option></select>
                    </div>
                    <div class="field"><label>Civil Status</label>
                        <select name="member_<?= $i ?>_civil_status" required><option value="" disabled selected>Select status</option><?php foreach (CIVIL_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select>
                    </div>
                    <div class="field"><label>Relationship to Head</label><select name="member_<?= $i ?>_relationship" required><option value="" disabled selected>Select relationship</option><?php foreach (RELATIONSHIP_OPTIONS as $opt): ?><option><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select></div>
                    <div class="field"><label>Educational Attainment</label>
                        <select name="member_<?= $i ?>_educational_attainment" required><option value="" disabled selected>Select education</option><?php foreach (EDU_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select>
                    </div>
                    <div class="field"><label>Occupation</label><input name="member_<?= $i ?>_occupation" placeholder="e.g. Student, None" required pattern="\S.*" title="This field is required"></div>
                </div>
                <?php if ($i < $membersToAdd - 1): ?><hr class="sw-member-divider"><?php endif; ?>
            <?php endfor; ?>

            <div id="hhMemberMsg" class="field-hint hh-member-msg" role="status" aria-live="polite"></div>
            <div class="actions">
                <a href="households.php?stage=back" class="btn btn-light">Back to Step 1</a>
                <button class="btn btn-primary" id="hhSaveBtn" disabled>Save Household</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- View / Edit modals -->
<?php foreach ($households as $h):
    $fullName = preg_replace('/\s+/', ' ', trim(implode(' ', array_filter([
        $h['firstname'], $h['middlename'], $h['lastname'], $h['nameextension']
    ]))));
    $members = db_select('family_composition', 'household_id = ?', [$h['household_id']], '*', 'composition_id ASC');
?>

<div id="viewModal-<?= $h['household_id'] ?>" class="modal">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Household Details</h2>
                <div class="mini">Barangay <?= htmlspecialchars($h['barangay']) ?> · System Record #<?= htmlspecialchars($h['household_id']) ?></div>
            </div>
            <button class="icon-btn" onclick="closeModal('viewModal-<?= $h['household_id'] ?>')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>

        <div class="sw-modal-section-title">Family Head Information</div>
        <div class="sw-view-grid">
            <div class="sw-view-item"><label>First Name</label><div><?= htmlspecialchars($h['firstname']) ?></div></div>
            <div class="sw-view-item"><label>Middle Name</label><div><?= htmlspecialchars($h['middlename'] ?? 'N/A') ?></div></div>
            <div class="sw-view-item"><label>Last Name</label><div><?= htmlspecialchars($h['lastname']) ?></div></div>
            <div class="sw-view-item"><label>Name Extension</label><div><?= htmlspecialchars($h['nameextension'] ?? 'N/A') ?></div></div>
            <div class="sw-view-item"><label>Age</label><div><?= htmlspecialchars((string) (person_age($h['date_of_birth'] ?? null, $h['age'] ?? null) ?? '—')) ?></div></div>
            <div class="sw-view-item"><label>Sex</label><div><?= htmlspecialchars(sex_label($h['sex'] ?? null)) ?></div></div>
            <div class="sw-view-item"><label>Educational Attainment</label><div><?= htmlspecialchars($h['educational_attainment'] ?? '—') ?></div></div>
            <div class="sw-view-item"><label>Occupation</label><div><?= htmlspecialchars($h['occupation'] ?? '—') ?></div></div>
            <div class="sw-view-item"><label>Date of Birth</label><div><?= htmlspecialchars($h['date_of_birth'] ?? '—') ?></div></div>
            <div class="sw-view-item"><label>Contact No.</label><div><?= htmlspecialchars($h['contact_no'] ?? '—') ?></div></div>
            <div class="sw-view-item"><label>Purok / Sitio / Street</label><div><?= htmlspecialchars($h['purok_street'] ?? '—') ?></div></div>
            <div class="sw-view-item"><label>4P's Member</label><div><?= htmlspecialchars($h['is_4ps_member']) ?></div></div>
            <div class="sw-view-item"><label>Civil Status</label><div><?= htmlspecialchars($h['civil_status'] ?? '—') ?></div></div>
        </div>

        <div class="sw-modal-section-title">Family Composition</div>
        <div class="sw-member-table">
            <table class="table">
                <thead><tr><th>Name</th><th>Date of Birth</th><th>Age</th><th>Sex</th><th>Civil Status</th><th>Relationship</th><th>Education</th><th>Occupation</th></tr></thead>
                <tbody>
                <?php if (empty($members)): ?>
                    <tr><td colspan="8" class="empty">No family composition records.</td></tr>
                <?php else: foreach ($members as $m): ?>
                    <tr>
                        <td><?= htmlspecialchars(trim($m['first_name'].' '.($m['middle_name'] ?? '').' '.$m['last_name'])) ?></td>
                        <td><?= htmlspecialchars($m['date_of_birth'] ?? '—') ?></td>
                        <td><?= htmlspecialchars((string) (person_age($m['date_of_birth'] ?? null, $m['age'] ?? null) ?? '—')) ?></td>
                        <td><?= htmlspecialchars(sex_label($m['sex'] ?? null)) ?></td>
                        <td><?= htmlspecialchars($m['civil_status'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($m['relationship'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($m['educational_attainment'] ?? '—') ?></td>
                        <td><?= htmlspecialchars($m['occupation'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>

        <div class="actions">
            <button type="button" class="btn btn-primary" onclick="closeModal('viewModal-<?= $h['household_id'] ?>')">Close</button>
        </div>
    </div>
</div>

<div id="editModal-<?= $h['household_id'] ?>" class="modal">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Edit Household Record</h2>
                <div class="mini">System Control ID: #<?= htmlspecialchars($h['household_id']) ?> &nbsp;·&nbsp; Assigned Barangay: <?= htmlspecialchars($h['barangay']) ?></div>
            </div>
            <button class="icon-btn" onclick="closeModal('editModal-<?= $h['household_id'] ?>')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>

        <form method="post" class="sw-edit-form">
            <input type="hidden" name="edit_household" value="1">
            <input type="hidden" name="household_id" value="<?= htmlspecialchars($h['household_id']) ?>">

            <div class="sw-modal-section-title">Family Head Information</div>
            <div class="form-grid">
                <div class="field"><label>First Name</label><input name="first_name" value="<?= htmlspecialchars($h['firstname']) ?>" required></div>
                <div class="field"><label>Middle Name</label><input name="middle_name" value="<?= htmlspecialchars($h['middlename'] ?? '') ?>"></div>
                <div class="field"><label>Last Name</label><input name="last_name" value="<?= htmlspecialchars($h['lastname']) ?>" required></div>
                <div class="field"><label>Name Extension</label><input name="name_extension" value="<?= htmlspecialchars($h['nameextension'] ?? '') ?>"></div>
                <div class="field"><label>Sex</label><select name="sex" required><?php foreach([['Male','Male'],['Female','Female']] as $opt): ?><option value="<?= $opt[0] ?>" <?= sex_value($h['sex']??'')===$opt[0]?'selected':'' ?>><?= $opt[1] ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Civil Status</label><select name="civil_status"><?php foreach(CIVIL_OPTIONS as $opt): ?><option <?= ($h['civil_status']??'')===$opt?'selected':'' ?>><?= $opt ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Educational Attainment</label><select name="educational_attainment"><?php if (!in_array($h['educational_attainment'] ?? '', EDU_OPTIONS, true)): ?><option value="" disabled selected>Select education</option><?php endif; ?><?php foreach(EDU_OPTIONS as $opt): ?><option <?= ($h['educational_attainment']??'')===$opt?'selected':'' ?>><?= $opt ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Occupation</label><input name="occupation" value="<?= htmlspecialchars($h['occupation'] ?? '') ?>"></div>
                <div class="field"><label>Date of Birth</label><input type="date" name="date_of_birth" required max="<?= htmlspecialchars(today_ph()) ?>" value="<?= htmlspecialchars($h['date_of_birth'] ?? '') ?>"><?php if (empty($h['date_of_birth'])): ?><small class="field-hint">Older record: please enter the date of birth</small><?php endif; ?></div>
                <div class="field"><label>Contact No.</label><input name="contact_no" maxlength="11" pattern="\d{11}" value="<?= htmlspecialchars($h['contact_no'] ?? '') ?>"></div>
                <div class="field" style="grid-column:1/-1"><label>Purok / Sitio / Street</label><input name="purok_street" maxlength="150" value="<?= htmlspecialchars($h['purok_street'] ?? '') ?>"></div>
                <div class="field"><label>4P's Member</label><select name="is_4ps_member"><?php foreach(['No','Yes'] as $opt): ?><option <?= ($h['is_4ps_member']??'')===$opt?'selected':'' ?>><?= $opt ?></option><?php endforeach; ?></select></div>
                <?php $hhTotal = max((int) $h['total_family_members'], count($members) + 1); ?>
                <div class="field"><label>Total Family Members</label><input type="text" class="is-locked" id="tot-<?= (int) $h['household_id'] ?>" value="<?= $hhTotal ?>" readonly tabindex="-1" aria-readonly="true" title="Locked. Use Add Family Member to add someone."><small class="field-hint"><?= count($members) + 1 ?> of <?= $hhTotal ?> recorded<?= count($members) + 1 < $hhTotal ? ' (' . ($hhTotal - count($members) - 1) . ' still to add)' : '' ?>. Locked: use <b>Add Family Member</b> to change it.</small></div>
                <div class="field"><label>PWDs in Household</label><input type="number" name="pwd_count" data-int min="0" max="<?= HH_MAX_MEMBERS ?>" step="1" inputmode="numeric" required value="<?= (int) $h['pwd_count'] ?>"></div>
                <div class="field"><label>Senior Citizens</label><input type="number" name="senior_citizens" data-int min="0" max="<?= HH_MAX_MEMBERS ?>" step="1" inputmode="numeric" required value="<?= (int) $h['senior_citizens'] ?>"></div>
            </div>

            <div class="sw-modal-section-title" style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
                <span>Family Composition</span>
                <?php if (count($members) + 1 < HH_MAX_MEMBERS): ?>
                    <button type="button" class="btn btn-light" onclick="openModal('addMemberModal-<?= $h['household_id'] ?>')">+ Add Family Member</button>
                <?php else: ?>
                    <small class="field-hint">Household is full (<?= HH_MAX_MEMBERS ?> people)</small>
                <?php endif; ?>
            </div>
            <div class="sw-member-table">
                <table class="table">
                    <thead><tr><th>Name</th><th>Date of Birth</th><th>Age</th><th>Sex</th><th>Civil Status</th><th>Relationship</th><th>Education</th><th>Occupation</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($members)): ?>
                        <tr><td colspan="9" class="empty">No family members recorded.</td></tr>
                    <?php else: foreach ($members as $idx => $m): ?>
                        <tr>
                            <td><?= htmlspecialchars(trim($m['first_name'].' '.($m['middle_name'] ?? '').' '.$m['last_name'])) ?></td>
                            <td><?= htmlspecialchars($m['date_of_birth'] ?? '—') ?></td>
                            <td><?= htmlspecialchars((string) (person_age($m['date_of_birth'] ?? null, $m['age'] ?? null) ?? '—')) ?></td>
                            <td><?= htmlspecialchars(sex_label($m['sex'] ?? null)) ?></td>
                            <td><?= htmlspecialchars($m['civil_status'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($m['relationship'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($m['educational_attainment'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($m['occupation'] ?? '—') ?></td>
                            <td>
                                <button type="button" class="btn btn-light member-edit-btn" aria-expanded="false" aria-controls="memberEditor<?= $h['household_id'] ?>-<?= $idx ?>" onclick="toggleMemberEditor('memberEditor<?= $h['household_id'] ?>-<?= $idx ?>', this)">Edit</button>
                                <button type="button" class="btn btn-light" onclick="openMoveMember(<?= (int) $h['household_id'] ?>, <?= (int) $m['composition_id'] ?>, <?= htmlspecialchars(json_encode(trim($m['first_name'] . ' ' . $m['last_name'])), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode((string) ($h['purok_street'] ?? '')), ENT_QUOTES) ?>)">Move</button>
                            </td>
                        </tr>
                        <tr class="member-editor-row" id="memberEditor<?= $h['household_id'] ?>-<?= $idx ?>" hidden>
                            <td colspan="9" style="padding:0;border-bottom:0;">
                                <div class="member-editor">
                                    <input type="hidden" name="member_ids[<?= $idx ?>]" value="<?= htmlspecialchars($m['composition_id']) ?>">
                                    <div class="form-grid">
                                        <div class="field"><label>First Name</label><input name="comp_<?= $idx ?>_first_name" value="<?= htmlspecialchars($m['first_name']) ?>" required></div>
                                        <div class="field"><label>Middle Name</label><input name="comp_<?= $idx ?>_middle_name" value="<?= htmlspecialchars($m['middle_name'] ?? '') ?>"></div>
                                        <div class="field"><label>Last Name</label><input name="comp_<?= $idx ?>_last_name" value="<?= htmlspecialchars($m['last_name']) ?>" required></div>
                                        <div class="field"><label>Date of Birth</label><input type="date" name="comp_<?= $idx ?>_dob" max="<?= htmlspecialchars(today_ph()) ?>" value="<?= htmlspecialchars($m['date_of_birth'] ?? '') ?>"<?= empty($m['date_of_birth']) && $m['age'] === null ? ' required' : '' ?>><?php if (empty($m['date_of_birth'])): ?><small class="field-hint">Older record (age <?= htmlspecialchars((string) ($m['age'] ?? '?')) ?>): enter date of birth to update</small><?php endif; ?></div>
                                        <div class="field"><label>Sex</label><select name="comp_<?= $idx ?>_sex"><?php foreach([['Male','Male'],['Female','Female']] as $opt): ?><option value="<?= $opt[0] ?>" <?= sex_value($m['sex']??'')===$opt[0]?'selected':'' ?>><?= $opt[1] ?></option><?php endforeach; ?></select></div>
                                        <div class="field"><label>Civil Status</label><select name="comp_<?= $idx ?>_civil_status"><?php foreach(CIVIL_OPTIONS as $opt): ?><option <?= ($m['civil_status']??'')===$opt?'selected':'' ?>><?= $opt ?></option><?php endforeach; ?></select></div>
                                        <div class="field"><label>Relationship</label><input name="comp_<?= $idx ?>_relationship" value="<?= htmlspecialchars($m['relationship'] ?? '') ?>"></div>
                                        <div class="field"><label>Educational Attainment</label><select name="comp_<?= $idx ?>_educational_attainment"><?php if (!in_array($m['educational_attainment'] ?? '', EDU_OPTIONS, true)): ?><option value="" disabled selected>Select education</option><?php endif; ?><?php foreach(EDU_OPTIONS as $opt): ?><option <?= ($m['educational_attainment']??'')===$opt?'selected':'' ?>><?= $opt ?></option><?php endforeach; ?></select></div>
                                        <div class="field"><label>Occupation</label><input name="comp_<?= $idx ?>_occupation" value="<?= htmlspecialchars($m['occupation'] ?? '') ?>"></div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>


            <div class="actions">
                <button type="button" class="btn btn-light" onclick="closeModal('editModal-<?= $h['household_id'] ?>')">Cancel</button>
                <button class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<div id="addMemberModal-<?= $h['household_id'] ?>" class="modal">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Add Family Member</h2>
                <div class="mini">Household of <?= htmlspecialchars($fullName) ?> &nbsp;·&nbsp; <?= count($members) + 1 ?> of <?= max((int) $h['total_family_members'], count($members) + 1) ?> people recorded</div>
            </div>
            <button type="button" class="icon-btn" onclick="closeModal('addMemberModal-<?= $h['household_id'] ?>')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>
        <form method="post" data-hh-addmember>
            <input type="hidden" name="add_member" value="1">
            <input type="hidden" name="household_id" value="<?= htmlspecialchars($h['household_id']) ?>">
            <div class="form-grid">
                <div class="field"><label>First Name</label><input name="first_name" required pattern="\S.*" title="This field is required"></div>
                <div class="field"><label>Middle Name</label><input name="middle_name"></div>
                <div class="field"><label>Last Name</label><input name="last_name" required pattern="\S.*" title="This field is required"></div>
                <div class="field"><label>Date of Birth</label><input type="date" name="date_of_birth" required max="<?= htmlspecialchars(today_ph()) ?>"></div>
                <div class="field"><label>Sex</label><select name="sex" required><option value="" disabled selected>Select sex</option><option value="M">Male</option><option value="F">Female</option></select></div>
                <div class="field"><label>Civil Status</label><select name="civil_status" required><option value="" disabled selected>Select status</option><?php foreach (CIVIL_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Relationship to Head</label><select name="relationship" required><option value="" disabled selected>Select relationship</option><?php foreach (RELATIONSHIP_OPTIONS as $opt): ?><option><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Educational Attainment</label><select name="educational_attainment" required><option value="" disabled selected>Select education</option><?php foreach (EDU_OPTIONS as $opt): ?><option value="<?= htmlspecialchars($opt) ?>"><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label>Occupation</label><input name="occupation" placeholder="e.g. Student, None" required pattern="\S.*" title="This field is required"></div>
            </div>
            <div class="actions">
                <button type="button" class="btn btn-light" onclick="closeModal('addMemberModal-<?= $h['household_id'] ?>')">Cancel</button>
                <button class="btn btn-primary">Add Member</button>
            </div>
        </form>
    </div>
</div>

<?php endforeach; ?>

<!-- Move a family member to another household of this barangay, or into a household of their own (no approval needed) -->
<div id="moveMemberModal" class="modal">
    <div class="modal-box household-modal">
        <div class="modal-head">
            <div>
                <h2>Move Family Member</h2>
                <div class="mini"><strong id="moveMemberName"></strong> · inside Barangay <?= htmlspecialchars($myBarangay) ?></div>
            </div>
            <button type="button" class="icon-btn" onclick="closeModal('moveMemberModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
        </div>
        <form method="post" id="moveMemberForm">
            <input type="hidden" name="move_member" value="1">
            <input type="hidden" name="household_id" value="">
            <input type="hidden" name="composition_id" value="">

            <div class="field mb"><label>What should happen?</label>
                <select name="mode" id="moveMode" onchange="setMoveMode(this.value)">
                    <option value="join">Join another household in my barangay</option>
                    <option value="new_head">Start a household of their own (becomes the head)</option>
                </select>
            </div>

            <div id="moveJoin" class="form-grid">
                <div class="field"><label>Household to join</label>
                    <select name="to_household_id" required>
                        <option value="" disabled selected>Select household</option>
                        <?php foreach ($households as $hh): ?>
                            <option value="<?= (int) $hh['household_id'] ?>"><?= htmlspecialchars(preg_replace('/\s+/', ' ', trim($hh['firstname'] . ' ' . $hh['lastname']))) ?> · <?= htmlspecialchars((string) ($hh['purok_street'] ?: 'no address')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field"><label>Relationship to that household's head</label>
                    <select name="relationship" required><option value="" disabled selected>Select relationship</option><?php foreach (RELATIONSHIP_OPTIONS as $opt): ?><option><?= htmlspecialchars($opt) ?></option><?php endforeach; ?></select>
                </div>
            </div>

            <div id="moveNew" class="form-grid" hidden>
                <div class="field" style="grid-column:1/-1"><label>Purok / Sitio / Street</label><input name="new_purok_street" maxlength="150" required></div>
                <div class="field"><label>Contact No.</label><input name="contact_no" maxlength="11" pattern="\d{11}" placeholder="e.g. 0917XXXXXXX"></div>
                <div class="field"><label>4P's Member</label>
                    <select name="is_4ps_member" required><option value="" disabled selected>Select Yes / No</option><option value="No">No</option><option value="Yes">Yes</option></select>
                </div>
                <div class="field" style="grid-column:1/-1"><small class="field-hint">Their name, date of birth, civil status, education and occupation are carried over. The person must be <?= HH_MIN_HEAD_AGE ?> or older.</small></div>
            </div>

            <p class="dup-note">Moving someone to <b>another barangay</b>? Ask the social worker there to register the person. They will be offered a transfer request that you then approve.</p>
            <div class="actions">
                <button type="button" class="btn btn-light" onclick="closeModal('moveMemberModal')">Cancel</button>
                <button class="btn btn-primary">Move member</button>
            </div>
        </form>
    </div>
</div>

<?php page_end(); ?>
<script>
<?php if ($dupHits): ?>
document.addEventListener('DOMContentLoaded', function(){
    showDuplicateModal(<?= json_encode($dupHits, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>);
});
<?php endif; ?>
function openMoveMember(hid, cid, name, purok) {
    var f = document.getElementById('moveMemberForm');
    f.elements.household_id.value = hid;
    f.elements.composition_id.value = cid;
    document.getElementById('moveMemberName').textContent = name;
    var sel = f.elements.to_household_id, others = 0;
    Array.prototype.forEach.call(sel.options, function (o) {
        if (!o.value) return;
        var same = String(o.value) === String(hid);
        o.hidden = same; o.disabled = same;
        if (!same) others++;
    });
    sel.value = '';
    f.elements.relationship.value = '';
    f.elements.new_purok_street.value = purok || '';
    f.elements.is_4ps_member.value = '';
    f.elements.contact_no.value = '';
    // With no other household in the barangay, the only option is a household of their own.
    f.elements.mode.querySelector('option[value="join"]').disabled = !others;
    f.elements.mode.value = others ? 'join' : 'new_head';
    setMoveMode(f.elements.mode.value);
    openModal('moveMemberModal');
}
function setMoveMode(mode) {
    var join = mode === 'join';
    document.getElementById('moveJoin').hidden = !join;
    document.getElementById('moveNew').hidden = join;
    // disabled fields are neither validated nor sent, so each mode only submits its own fields
    document.querySelectorAll('#moveJoin select').forEach(function (e) { e.disabled = !join; });
    document.querySelectorAll('#moveNew input, #moveNew select').forEach(function (e) { e.disabled = join; });
}
function toggleMemberEditor(id, btn) {
    var row = document.getElementById(id);
    if (!row) return;
    var show = row.hidden;
    row.hidden = !show;
    btn.textContent = show ? 'Done' : 'Edit';
    btn.setAttribute('aria-expanded', show ? 'true' : 'false');
}
<?php if ($stage2): ?>
document.addEventListener('DOMContentLoaded', function(){ openModal('stage2Modal'); });
<?php elseif (isset($_GET['reopen'])): ?>
document.addEventListener('DOMContentLoaded', function(){ openModal('householdModal'); });
<?php endif; ?>
</script>
