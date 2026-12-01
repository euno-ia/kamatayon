<?php
declare(strict_types=1);

/* DOCheck! JSON API - one-to-one port of the Flask controllers (auth, patient, staff, admin, chatbot, settings). */

require_once __DIR__ . '/chat.php';

const REL = ['Spouse', 'Child', 'Parent', 'Sibling', 'Grandparent', 'Grandchild', 'Other'];
const SEX = ['Male', 'Female'];
const YAKAP_CHECKER_URL = 'https://www.philhealth.gov.ph/';

$ROUTES = [];
function route(string $method, string $pattern, ?array $roles, callable $h): void {
    global $ROUTES;
    $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
    $ROUTES[] = [$method, $re, $roles, $h];
}

/* ---------------- auth ---------------- */
route('POST', '/api/login', null, function () {
    if (!throttle('login', 10, 600, false)) out(['error' => 'Too many attempts. Please wait a few minutes and try again.'], 429);
    $d = body(); $now = time();
    $email = lc(trim(sstr($d['email'] ?? ''))); $pw = substr(sstr($d['password'] ?? ''), 0, 128);
    $u = q('select * from users where email=?', [$email], true);
    $bad = function () { throttle('login', 10, 600, true); out(['error' => 'Invalid credentials, or account temporarily locked'], 401); };   // same message: no user enumeration
    if (!$u) {
        // A registration that is still waiting for RHU verification: only revealed to someone who knows the password.
        $rq = q('select pw,status from registration_requests where email=? order by id desc limit 1', [$email], true);
        if ($rq && $rq['pw'] !== '' && verify_pw((string)$rq['pw'], $pw)) {
            if ($rq['status'] === 'pending') out(['error' => 'Your registration is waiting for verification by RHU Cantilan staff. You can log in once it is approved.'], 403);
            if ($rq['status'] === 'rejected') out(['error' => 'Your registration was not approved. Please visit or contact RHU Cantilan.'], 403);
        } elseif (!$rq) { password_hash($pw, PASSWORD_DEFAULT); }   // equalize timing with a real check
        $bad();
    }
    if ((int)$u['active'] === 0 || (float)$u['locked_until'] > $now || !$u['pw']) { password_hash($pw, PASSWORD_DEFAULT); $bad(); }
    if (!verify_pw($u['pw'], $pw)) {
        $f = (int)$u['failed'] + 1;
        q('update users set failed=?, locked_until=? where id=?', [$f >= 5 ? 0 : $f, $f >= 5 ? $now + 900 : 0, $u['id']]);
        audit('login_fail', 'wrong password', (int)$u['id']);
        $bad();
    }
    if (!str_starts_with($u['pw'], '$') || password_needs_rehash($u['pw'], PASSWORD_DEFAULT)) q('update users set pw=? where id=?', [hash_pw($pw), $u['id']]);
    if (!patient_eligible($u)) out(['error' => 'RHU must verify masterlist eligibility or nonresident PhilHealth membership before portal access'], 403);
    q('update users set failed=0, locked_until=0 where id=?', [$u['id']]);
    login_session($u, !empty($d['remember']));
    audit('login', $u['role'], (int)$u['id']);
    out(['role' => $u['role']]);
});

/* Registration never creates a usable account by itself: it files a request that RHU staff verify against the
   Cantilan masterlist (residents) or the PhilHealth number (members living elsewhere). The response is the same
   whether or not the e-mail/person already exists, so the form cannot be used to probe who is registered. */
route('POST', '/api/register', null, function () {
    if (!throttle('register', 5, 3600)) out(['error' => 'Too many registration attempts. Please try again later.'], 429);
    $d = body();
    $type = sstr($d['reg_type'] ?? '');
    $email = lc(trim(sstr($d['email'] ?? ''))); $name = clean(sstr($d['name'] ?? ''), 100);
    if (!in_array($type, ['resident','philhealth'], true)) out(['error' => 'Choose your registration type'], 400);
    if (empty($d['consent'])) out(['error' => 'You must accept the Terms and Data Privacy Notice to register'], 400);
    if (!valid_email($email) || mb_strlen($name) < 3) out(['error' => 'Valid name and email required'], 400);
    $bd = sstr($d['birthdate'] ?? '');
    if (!valid_date($bd) || $bd > date('Y-m-d') || $bd < '1900-01-01') out(['error' => 'Enter a valid birthdate'], 400);
    $pw = sstr($d['password'] ?? '');
    if (!strong($pw)) out(['error' => 'Password needs 10+ chars with upper, lower, number and symbol'], 400);
    try { $ph = normalize_philhealth($d['philhealth_no'] ?? null); } catch (InvalidArgumentException $e) { out(['error' => $e->getMessage()], 400); }
    $contact = clean(sstr($d['contact'] ?? ''), 20);
    if ($contact !== '' && !preg_match('/^[0-9+()\-\s]{7,20}$/', $contact)) out(['error' => 'Enter a valid contact number'], 400);
    $barangay = null; $address = clean(sstr($d['address'] ?? ''), 150);
    if ($type === 'resident') {
        if (!in_array($d['barangay'] ?? null, BARANGAYS, true)) out(['error' => 'Choose your barangay in Cantilan'], 400);
        $barangay = $d['barangay'];
    } else {
        if ($ph === null || $address === '') out(['error' => 'PhilHealth number and address are required for nonresidents'], 400);
    }
    $hash = hash_pw($pw);
    $taken = q('select 1 from users where email=?', [$email], true) || q("select 1 from registration_requests where email=? and status='pending'", [$email], true);
    if (!$taken) {
        q('insert into registration_requests(email,pw,name,birthdate,reg_type,barangay,address,contact,philhealth_no,philhealth_idx,consent_at,consent_ver) values(?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING',
          [$email, $hash, $name, $bd, $type, $barangay, enc($address), enc($contact), enc($ph), $ph ? blind($ph) : null, date('c'), TERMS_VERSION]);
    }
    out(['ok' => true, 'status' => 'pending']);
});

route('POST', '/api/forgot', null, function () {
    if (!throttle('forgot', 5, 3600)) out(['error' => 'Too many requests. Please try again later.'], 429);
    $u = q('select id,pw,email from users where email=? and active=1', [lc(trim(sstr(body()['email'] ?? '')))], true);
    if ($u && $u['pw']) {
        $tok = sign_token(['id' => (int)$u['id'], 'h' => substr(hash_hmac('sha256', (string)$u['pw'], secret_key()), 0, 16), 'iat' => time()]);   // bound to the current password => one-time use
        $base = env('DOCK_BASE_URL') ?: ((is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1:8000'));
        $link = rtrim($base, '/') . '/reset/' . $tok;
        if (smtp_send($u['email'], 'DOCheck! password reset', "Use this link within 30 minutes to reset your DOCheck! password: $link")) error_log('[PASSWORD RESET] Reset email sent.');
        elseif (env('SMTP_HOST') === '' && lc(env('APP_ENV')) === 'development') error_log('[PASSWORD RESET] SMTP not configured. Reset link (valid 30 minutes): ' . $link);
        elseif (env('SMTP_HOST') === '') error_log('[PASSWORD RESET] SMTP not configured; no email sent.');
        else error_log('[PASSWORD RESET] SMTP delivery failed.');
    }
    out(['ok' => true]);   // identical response whether or not the email exists
});

route('POST', '/api/reset', null, function () {
    if (!throttle('reset', 10, 3600)) out(['error' => 'Too many attempts. Please try again later.'], 429);
    $d = body();
    $data = read_token(sstr($d['token'] ?? ''), 1800);
    if (!$data) out(['error' => 'Link invalid or expired'], 400);
    $u = q('select pw from users where id=? and active=1', [(int)$data['id']], true);
    if (!$u || !hash_equals(substr(hash_hmac('sha256', (string)$u['pw'], secret_key()), 0, 16), (string)($data['h'] ?? ''))) out(['error' => 'Link invalid or already used'], 400);
    $pw = sstr($d['password'] ?? '');
    if (!strong($pw)) out(['error' => 'Password too weak'], 400);
    q('update users set pw=?, failed=0, locked_until=0 where id=?', [hash_pw($pw), (int)$data['id']]);
    bump_token((int)$data['id']);   // signs out every existing session of that account
    audit('password_reset', 'via email link', (int)$data['id']);
    out(['ok' => true]);
});

route('POST', '/api/logout', null, function () { logout_session(); out(['ok' => true]); });

route('GET', '/api/me', [], function () {
    $u = need();
    unset($u['active'], $u['token_ver']);
    out($u);
});

route('GET', '/api/public/barangays', null, fn() => out(BARANGAYS));

/* ---------------- patient / shared ---------------- */
route('GET', '/api/meta', ['patient', 'staff', 'admin'], fn() => out([
    'barangays' => BARANGAYS, 'facilities' => q('select * from rhu_units order by id'), 'days' => work_days(6)]));

route('GET', '/api/doctors', ['patient', 'staff', 'admin'], function () {
    $day = ($_GET['date'] ?? '') ?: work_days(1)[0];
    if (!in_array($day, work_days(6), true)) out(['error' => 'Date out of range'], 400);
    $sp = (string)($_GET['specialty'] ?? '');
    out(q("select d.name,d.specialty,coalesce(s.shift,'') shift,coalesce(s.status,'Off Duty') status from doctors d
           left join schedules s on s.doctor_id=d.id and s.date=? where (?='' or d.specialty=?) order by d.name", [$day, $sp, $sp]));
});

function schedule_payload(): array {
    $days = work_days(6); $out = [];
    foreach (q('select id,name,specialty from doctors order by name') as $d) {
        $st = [];
        foreach (q('select date,status,shift from schedules where doctor_id=? and date in (' . marks(6) . ')', array_merge([$d['id']], $days)) as $r)
            $st[$r['date']] = ['status' => $r['status'], 'shift' => $r['shift']];
        $row = [];
        foreach ($days as $x) $row[$x] = $st[$x] ?? ['status' => 'Off Duty', 'shift' => ''];
        $out[] = $d + ['days' => $row];
    }
    return [$days, $out];
}
route('GET', '/api/schedule', ['patient', 'staff', 'admin'], function () { [$days, $docs] = schedule_payload(); out(['days' => $days, 'doctors' => $docs]); });

route('GET', '/api/summary', ['patient', 'staff'], function () {
    $u = need(); $today = work_days(1)[0];
    $duty = (int)q("select count(*) c from schedules where date=? and status='On Duty'", [$today], true)['c'];
    if ($u['role'] === 'patient') {
        $y = q('select r.name unit from yakap y join rhu_units r on r.id=y.rhu_id where patient_id=?', [$u['id']], true);
        $last = q('select date from checkups where patient_id=? order by date desc limit 1', [$u['id']], true);
        $n = (int)q('select count(*) c from checkups where patient_id=?', [$u['id']], true)['c'];
        out(['yakap_unit' => $y['unit'] ?? null, 'on_duty' => $duty, 'last_checkup' => $last['date'] ?? null, 'checkups' => $n]);
    }
    $pt = (int)q("select count(*) c from users where role='patient'", [], true)['c'];
    $ya = (int)q('select count(*) c from yakap', [], true)['c'];
    $fam = (int)q("select count(*) c from users where role='patient' and head_id is null", [], true)['c'];
    out(['patients' => $pt, 'families' => $fam, 'yakap' => $ya, 'unregistered' => $pt - $ya, 'on_duty' => $duty]);
});

route('GET', '/api/history', ['patient'], fn() => out(pii_rows(q('select date,doctor,notes,followup from checkups where patient_id=? order by date desc', [need()['id']]))));

route('GET', '/api/yakap', ['patient'], function () {
    $r = q('select r.name unit,y.date from yakap y join rhu_units r on r.id=y.rhu_id where patient_id=?', [need()['id']], true);
    out(['registered' => (bool)$r, 'unit' => $r['unit'] ?? null, 'date' => $r['date'] ?? null]);
});

/* ---------------- patient settings ---------------- */
route('GET', '/api/patient/settings', ['patient'], function () {
    $r = q("select name,nickname,patient_no,philhealth_no,email from users where id=? and role='patient'", [need()['id']], true);
    $r ? out(pii_row($r)) : out(['error' => 'Account not found'], 404);
});
route('POST', '/api/patient/consent', ['patient'], function () {
    $u = need();
    if (empty(body()['accept'])) out(['error' => 'You must accept the Terms and Data Privacy Notice to continue'], 400);
    q('update users set consent_at=?, consent_ver=? where id=?', [date('c'), TERMS_VERSION, $u['id']]);
    audit('consent', TERMS_VERSION);
    out(['ok' => true]);
});
route('POST', '/api/patient/settings/nickname', ['patient'], function () {
    $u = need(); $nick = trim(sstr(body()['nickname'] ?? ''));
    if (mb_strlen($nick) > 30 || ($nick !== '' && !preg_match("/\\A[\\w .'-]+\\z/u", $nick)))
        out(['error' => 'Use up to 30 letters, numbers, spaces, periods, apostrophes or hyphens.'], 400);
    q("update users set nickname=? where id=? and role='patient'", [$nick === '' ? null : $nick, $u['id']]);
    out(['ok' => true, 'nickname' => $nick]);
});
route('POST', '/api/patient/settings/password', ['patient'], function () {
    $u = need(); $d = body();
    $old = sstr($d['current_password'] ?? ''); $new = sstr($d['new_password'] ?? ''); $conf = sstr($d['confirm_password'] ?? '');
    if ($new !== $conf) out(['error' => 'New passwords do not match'], 400);
    if (!strong($new)) out(['error' => 'Use 10+ characters with uppercase, lowercase, a number and a symbol.'], 400);
    $r = q("select pw from users where id=? and role='patient'", [$u['id']], true);
    if (!$r || !$r['pw'] || !verify_pw($r['pw'], $old)) out(['error' => 'Current password is incorrect'], 400);
    if (verify_pw($r['pw'], $new)) out(['error' => 'Choose a password different from the current password'], 400);
    q("update users set pw=?, failed=0, locked_until=0 where id=? and role='patient'", [hash_pw($new), $u['id']]);
    $_SESSION['v'] = bump_token((int)$u['id']);   // other devices are signed out; this one stays signed in
    audit('password_change', 'self');
    out(['ok' => true]);
});

/* ---------------- staff ---------------- */
function person_err(array $d, bool $member = false): ?string {
    $name = $d['name'] ?? null;
    if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 100) return 'Full name is required';
    try { normalize_philhealth($d['philhealth_no'] ?? null); } catch (InvalidArgumentException $e) { return $e->getMessage(); }
    if (!empty($d['sex']) && !in_array($d['sex'], SEX, true)) return 'Invalid sex';
    if (mb_strlen(sstr($d['contact'] ?? '')) > 30 || mb_strlen(sstr($d['address'] ?? '')) > 200) return 'Contact number or address is too long';
    if (!empty($d['birthdate'])) {
        $b = DateTimeImmutable::createFromFormat('!Y-m-d', sstr($d['birthdate']));
        if (!$b || $b->format('Y-m-d') !== $d['birthdate']) return 'Invalid birthdate';
        if ($b > new DateTimeImmutable('today')) return 'Birthdate cannot be in the future';
    }
    if ($member && !in_array($d['relationship'] ?? null, REL, true)) return 'Relationship for ' . trim($name) . ' is required';
    return null;
}
function duplicate_person(array $d, string $barangay): bool {
    return !empty($d['birthdate']) && (bool)q("select 1 from users where role='patient' and lower(name)=lower(?) and birthdate=? and barangay=?", [trim($d['name']), $d['birthdate'], $barangay], true);
}
function insert_person(array $d, string $barangay, ?int $head = null, ?string $rel = null, ?string $email = null): array {
    $ph = normalize_philhealth($d['philhealth_no'] ?? null);
    for ($i = 0; ; $i++) {
        $no = pno(next_no());
        try {
            q("insert into users(email,role,name,barangay,contact,patient_no,sex,birthdate,address,head_id,relationship,philhealth_no,philhealth_idx) values(?,?,?,?,?,?,?,?,?,?,?,?,?)",
              [$email, 'patient', clean(sstr($d['name']), 100), $barangay, enc(clean(sstr($d['contact'] ?? ''), 30)), $no, ($d['sex'] ?? '') ?: null, ($d['birthdate'] ?? '') ?: null,
               enc(clean(sstr($d['address'] ?? ''), 200)), $head, $rel, enc($ph), $ph ? blind($ph) : null]);
            return [last_id(), $no];
        } catch (PDOException $e) { throw $e; }
    }
}

route('GET', '/api/staff/patients', ['staff', 'admin'], function () {
    $term = lc(trim((string)($_GET['q'] ?? '')));
    $rows = q("select u.id,u.patient_no,u.name,u.email,u.barangay,u.contact,u.sex,u.birthdate,u.address,u.head_id,u.relationship,u.philhealth_no,
        (select count(*) from checkups c where c.patient_id=u.id) records,
        (select r.name from yakap y join rhu_units r on r.id=y.rhu_id where y.patient_id=u.id) yakap_unit
        from users u where role='patient' order by u.barangay,u.patient_no limit 5000");
    $rows = pii_rows($rows);
    audit('list_patients', ($term === '' ? 'all' : 'search') . (!empty($_GET['unreg']) ? ' unregistered' : ''));
    $hit = function ($p) use ($term) {
        if ($term === '') return true;
        foreach (['name', 'barangay', 'patient_no'] as $k) if (str_contains(lc((string)($p[$k] ?? '')), $term)) return true;
        return false;
    };
    $names = array_column($rows, 'name', 'id');
    if (!empty($_GET['unreg'])) {   // YAKAP registration list: individuals not yet registered anywhere
        $res = [];
        foreach ($rows as $p) if (!$p['yakap_unit'] && $hit($p)) $res[] = $p + ['head_name' => $names[$p['head_id']] ?? null];
    } else {                        // masterlist: the whole family is returned if anyone in it matches
        $keep = [];
        foreach ($rows as $p) if ($hit($p)) $keep[$p['head_id'] ?: $p['id']] = 1;
        $res = array_values(array_filter($rows, fn($p) => isset($keep[$p['head_id'] ?: $p['id']])));
    }
    out(['patients' => $res, 'checker_url' => YAKAP_CHECKER_URL]);
});

route('POST', '/api/staff/patients', ['staff'], function () {
    $d = body(); $b = $d['barangay'] ?? null; $members = $d['members'] ?? [];
    if (!is_array($members)) $members = [];
    if (!in_array($b, BARANGAYS, true)) out(['error' => 'Select the barangay'], 400);
    if ($e = person_err($d)) out(['error' => $e], 400);
    if (count($members) > 20) out(['error' => 'Too many family members (max 20)'], 400);
    foreach ($members as $m) { if (!is_array($m)) out(['error' => 'Invalid family member'], 400); if ($e = person_err($m, true)) out(['error' => $e], 400); }
    $email = lc(trim(sstr($d['email'] ?? ''))) ?: null;
    if ($email && (!valid_email($email) || q('select 1 from users where email=?', [$email], true))) out(['error' => 'Email is invalid or already used'], 400);
    $seen = [];
    foreach (array_merge([$d], $members) as $p) {
        $key = lc(trim($p['name'])) . '|' . ($p['birthdate'] ?? '');
        if (!empty($p['birthdate']) && (isset($seen[$key]) || duplicate_person($p, $b))) out(['error' => trim($p['name']) . ' is already registered (same name and birthdate)'], 409);
        $seen[$key] = 1;
    }
    $pdo = db(); $pdo->beginTransaction();
    try {
        [$hid, $hno] = insert_person($d, $b, null, null, $email);
        $ms = [];
        foreach ($members as $m) { [$id, $no] = insert_person($m, $b, $hid, $m['relationship']); $ms[] = ['id' => $id, 'patient_no' => $no, 'name' => trim($m['name'])]; }
        $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    audit('add_patient', "$hno +" . count($ms) . ' members');
    out(['ok' => true, 'head' => ['id' => $hid, 'patient_no' => $hno, 'name' => trim($d['name'])], 'members' => $ms]);
});

route('POST', '/api/staff/patients/{hid}/members', ['staff'], function (array $a) {
    $hid = (int)$a['hid']; $d = body();
    $h = q("select barangay from users where id=? and role='patient' and head_id is null", [$hid], true);
    if (!$h) out(['error' => 'Family head not found'], 404);
    if ($e = person_err($d, true)) out(['error' => $e], 400);
    if (duplicate_person($d, (string)$h['barangay'])) out(['error' => 'Already registered (same name and birthdate)'], 409);
    [, $no] = insert_person($d, (string)$h['barangay'], $hid, $d['relationship']);
    audit('add_member', "$no -> head $hid");
    out(['ok' => true, 'patient_no' => $no]);
});

route('PUT', '/api/staff/patients/{pid}', ['staff'], function (array $a) {
    $pid = (int)$a['pid']; $d = body();
    $p = q("select head_id,barangay from users where id=? and role='patient'", [$pid], true);
    if (!$p) out(['error' => 'Patient not found'], 404);
    if ($e = person_err($d)) out(['error' => $e], 400);
    $rel = null;
    if ($p['head_id']) {
        $rel = $d['relationship'] ?? null;
        if (!in_array($rel, REL, true)) out(['error' => 'Relationship is required'], 400);
        $b = $p['barangay'];
    } else {
        $b = $d['barangay'] ?? null;
        if (!in_array($b, array_merge(BARANGAYS, [NONRES]), true)) out(['error' => 'Invalid barangay'], 400);
    }
    $ph = normalize_philhealth($d['philhealth_no'] ?? null);
    q('update users set eligibility_verified_at=NULL, eligibility_verified_by=NULL where id=? and (barangay IS DISTINCT FROM ? OR philhealth_idx IS DISTINCT FROM ?)', [$pid, $b, $ph ? blind($ph) : null]);
    q('update users set name=?,barangay=?,contact=?,sex=?,birthdate=?,address=?,philhealth_no=?,philhealth_idx=?,relationship=coalesce(?,relationship) where id=?',
      [clean(sstr($d['name']), 100), $b, enc(clean(sstr($d['contact'] ?? ''), 30)), ($d['sex'] ?? '') ?: null, ($d['birthdate'] ?? '') ?: null,
       enc(clean(sstr($d['address'] ?? ''), 200)), enc($ph), $ph ? blind($ph) : null, $rel, $pid]);
    if (!$p['head_id']) q('update users set eligibility_verified_at=CASE WHEN barangay IS DISTINCT FROM ? THEN NULL ELSE eligibility_verified_at END, barangay=? where head_id=?', [$b, $b, $pid]);   // household moves together
    if (($d['verified_both'] ?? false) === true && (in_array($b, BARANGAYS, true) || ($b === NONRES && $ph))) {
        q('update users set eligibility_verified_at=?,eligibility_verified_by=? where id=?', [date('c'), $_SESSION['uid'], $pid]);
    }
    audit('edit_patient', "patient $pid");
    out(['ok' => true]);
});

route('GET', '/api/staff/patients/{pid}/history', ['staff'], function (array $a) {
    audit('view_history', 'patient ' . (int)$a['pid']);   // every look at a patient's records is logged
    out(pii_rows(q('select date,doctor,notes,followup from checkups where patient_id=? order by date desc', [(int)$a['pid']])));
});

route('POST', '/api/staff/checkups', ['staff'], function () {
    $d = body(); $pid = (int)($d['patient_id'] ?? 0);
    if (!q("select 1 from users where id=? and role='patient'", [$pid], true)) out(['error' => 'No such patient'], 404);
    $day = sstr($d['date'] ?? '');
    q('insert into checkups(patient_id,date,doctor,notes,followup) values(?,?,?,?,?)',
      [$pid, valid_date($day) ? $day : date('Y-m-d'), clean(sstr($d['doctor'] ?? ''), 100), enc(clean(sstr($d['notes'] ?? ''), 3000)), enc(clean(sstr($d['followup'] ?? ''), 300))]);
    audit('add_checkup', "patient $pid");
    out(['ok' => true]);
});

route('POST', '/api/staff/yakap', ['staff'], function () {
    $d = body(); $pid = (int)($d['patient_id'] ?? 0); $rhu = (int)($d['rhu_id'] ?? 0);
    if (!q("select 1 from users where id=? and role='patient'", [$pid], true)) out(['error' => 'No such patient'], 404);
    $ex = q('select r.name from yakap y join rhu_units r on r.id=y.rhu_id where patient_id=?', [$pid], true);
    if ($ex) out(['error' => "Already registered at {$ex['name']}"], 409);   // one facility per patient
    if (!q('select 1 from rhu_units where id=?', [$rhu], true)) out(['error' => 'Invalid YAKAP facility'], 400);
    q('insert into yakap(patient_id,rhu_id,registered_by,date,verified_note) values(?,?,?,?,?)', [$pid, $rhu, $_SESSION['uid'], date('Y-m-d'), sstr($d['verified_note'] ?? '')]);
    audit('yakap_register', "patient $pid -> facility $rhu");
    out(['ok' => true]);
});

/* ---------------- registration verification (staff + admin) ---------------- */
route('GET', '/api/staff/registrations', ['staff', 'admin'], function () {
    $res = [];
    foreach (q("select * from registration_requests where status='pending' order by id") as $r) {
        $inUse = $r['philhealth_idx'] ? (int)q('select count(*) c from users where philhealth_idx=? and email is not null', [$r['philhealth_idx']], true)['c'] : 0;
        $res[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'], 'birthdate' => $r['birthdate'], 'reg_type' => $r['reg_type'],
                  'barangay' => $r['barangay'], 'address' => dec($r['address']), 'contact' => dec($r['contact']), 'philhealth_no' => dec($r['philhealth_no']),
                  'created_at' => $r['created_at'], 'pin_in_use' => $inUse > 0, 'candidates' => masterlist_candidates($r)];
    }
    $recent = q("select id,name,reg_type,status,decided_at from registration_requests where status!='pending' order by id desc limit 15");
    audit('view_registrations', count($res) . ' pending');
    out(['pending' => $res, 'recent' => $recent]);
});
route('POST', '/api/staff/registrations/{rid}/approve', ['staff', 'admin'], function (array $a) {
    $d = body(); $rid = (int)$a['rid'];
    $link = isset($d['link_to']) && is_numeric($d['link_to']) ? (int)$d['link_to'] : null;
    $new = ($d['create_new'] ?? false) === true;
    if ($new && $link) out(['error' => 'Choose either an existing record or a new record'], 400);
    if ($new && ($d['verified_residency'] ?? false) !== true) out(['error' => 'Confirm verified Cantilan residency'], 400);
    if (($d['verified_both'] ?? false) !== true) out(['error' => 'Confirm the applicable eligibility route'], 400);
    $r = q("select reg_type from registration_requests where id=? and status='pending'", [$rid], true);
    if (!$r) out(['error' => 'Request not found or already processed'], 404);
    if (!$link && !$new && $r['reg_type'] === 'resident') out(['error' => 'Pick the matching masterlist record; add verified family members to the masterlist first'], 400);
    try { approve_request($rid, $link, $new, (int)$_SESSION['uid']); }
    catch (RuntimeException $e) { out(['error' => $e->getMessage()], 409); }
    audit('reg_approve', "request $rid" . ($link ? " linked to $link" : ' new record'));
    out(['ok' => true]);
});
route('POST', '/api/staff/registrations/{rid}/reject', ['staff', 'admin'], function (array $a) {
    $rid = (int)$a['rid'];
    $st = q("update registration_requests set status='rejected',decided_by=?,decided_at=?,decision_note=? where id=? and status='pending'",
            [$_SESSION['uid'], date('c'), clean(sstr(body()['note'] ?? ''), 200), $rid]);
    if ($st->rowCount() === 0) out(['error' => 'Request not found or already processed'], 404);
    audit('reg_reject', "request $rid");
    out(['ok' => true]);
});

/* ---------------- admin ---------------- */
function setsched(int $did, string $day, string $status, string $shift = '08:00-17:00', ?int $rhu = null): void {
    q('insert into schedules(doctor_id,date,shift,status,rhu_id) values(?,?,?,?,coalesce(?,(select rhu_id from doctors where id=?)))
       on conflict(doctor_id,date) do update set status=excluded.status, shift=excluded.shift, rhu_id=excluded.rhu_id', [$did, $day, $shift, $status, $rhu, $did]);
}
function doc_ok(array $d): bool {
    return trim(sstr($d['name'] ?? '')) !== '' && trim(sstr($d['specialty'] ?? '')) !== '' && in_array($d['status'] ?? 'On Duty', STATUSES, true);
}

route('GET', '/api/admin/stats', ['admin'], function () {
    $today = work_days(1)[0];
    out(['patients' => (int)q("select count(*) c from users where role='patient'", [], true)['c'],
         'yakap' => (int)q('select count(*) c from yakap', [], true)['c'],
         'on_duty' => (int)q("select count(*) c from schedules where date=? and status='On Duty'", [$today], true)['c'],
         'per_facility' => q('select r.name,count(y.patient_id) n from rhu_units r left join yakap y on y.rhu_id=r.id group by r.id order by r.id'),
         'per_barangay' => q("select barangay name,count(*) n from users where role='patient' and barangay is not null group by barangay order by n desc limit 8")]);
});

route('GET', '/api/admin/doctors', ['admin'], fn() => out(q(
    "select d.id,d.name,d.specialty,coalesce((select status from schedules s where s.doctor_id=d.id and s.date=?),'Off Duty') status from doctors d order by d.name", [work_days(1)[0]])));

route('POST', '/api/admin/doctors', ['admin'], function () {
    $d = body();
    if (!doc_ok($d)) out(['error' => 'Name and specialty are required'], 400);
    $unit = q('select id from rhu_units where name=?', ['RHU Cantilan'], true);
    q('insert into doctors(name,specialty,rhu_id) values(?,?,?)', [trim($d['name']), trim($d['specialty']), $unit['id'] ?? null]);
    $did = last_id();
    foreach (work_days(14) as $day) setsched($did, $day, 'Off Duty');
    setsched($did, work_days(1)[0], $d['status'] ?? 'On Duty');
    audit('add_doctor', (string)$did);
    out(['ok' => true]);
});

route('PUT', '/api/admin/doctors/{did}', ['admin'], function (array $a) {
    $did = (int)$a['did']; $d = body();
    if (!doc_ok($d)) out(['error' => 'Name and specialty are required'], 400);
    if (!q('select 1 from doctors where id=?', [$did], true)) out(['error' => 'Doctor not found'], 404);
    q('update doctors set name=?,specialty=? where id=?', [trim($d['name']), trim($d['specialty']), $did]);
    setsched($did, work_days(1)[0], $d['status'] ?? 'On Duty');
    audit('edit_doctor', (string)$did);
    out(['ok' => true]);
});

route('GET', '/api/admin/schedule', ['admin'], function () { [$days, $docs] = schedule_payload(); out(['days' => $days, 'statuses' => STATUSES, 'doctors' => $docs]); });

route('PUT', '/api/admin/schedule', ['admin'], function () {
    $d = body(); $did = (int)($d['doctor_id'] ?? 0);
    if (!in_array($d['date'] ?? null, work_days(6), true) || !in_array($d['status'] ?? null, STATUSES, true)) out(['error' => 'Invalid date or status'], 400);
    $shift = ($d['shift'] ?? '') ?: '08:00-17:00';
    if (!is_string($shift) || !preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $shift) || substr($shift, 0, 5) >= substr($shift, 6)) out(['error' => 'End time must be after start time'], 400);
    if (!q('select 1 from doctors where id=?', [$did], true)) out(['error' => 'Doctor not found'], 404);
    setsched($did, $d['date'], $d['status'], $shift);
    audit('schedule', "$did {$d['date']} {$d['status']}");
    out(['ok' => true]);
});

route('GET', '/api/admin/staff', ['admin'], fn() => out(q("select id,name,email,active from users where role='staff' order by name")));

route('POST', '/api/admin/staff', ['admin'], function () {
    $d = body(); $email = lc(trim(sstr($d['email'] ?? ''))); $name = trim(sstr($d['name'] ?? ''));
    if (!valid_email($email) || $name === '') out(['error' => 'Valid name and email required'], 400);
    if (!strong(sstr($d['password'] ?? ''))) out(['error' => 'Password needs 10+ chars with upper, lower, number and symbol'], 400);
    if (q('select 1 from users where email=?', [$email], true)) out(['error' => 'Email already exists'], 409);
    q("insert into users(email,pw,role,name) values(?,?,'staff',?)", [$email, hash_pw($d['password']), $name]);
    audit('staff_add', $email);
    out(['ok' => true]);
});

route('PUT', '/api/admin/staff/{uid}', ['admin'], function (array $a) {
    $uid = (int)$a['uid']; $d = body();
    if (!q("select 1 from users where id=? and role='staff'", [$uid], true)) out(['error' => 'Staff account not found'], 404);
    if (array_key_exists('active', $d)) q("update users set active=? where id=? and role='staff'", [!empty($d['active']) ? 1 : 0, $uid]);
    if (!empty($d['password'])) {
        if (!strong(sstr($d['password']))) out(['error' => 'Password too weak'], 400);
        q("update users set pw=?,failed=0,locked_until=0 where id=? and role='staff'", [hash_pw($d['password']), $uid]);
        bump_token($uid);
    }
    audit('staff_edit', (string)$uid);
    out(['ok' => true]);
});

route('GET', '/api/admin/kb', ['admin'], fn() => out(q('select id,title,body from kb order by id desc')));
route('POST', '/api/admin/kb', ['admin'], function () {
    $d = body(); $t = trim(sstr($d['title'] ?? '')); $b = trim(sstr($d['body'] ?? ''));
    if ($t === '' || $b === '') out(['error' => 'Title and content required'], 400);
    if (mb_strlen($t) > 150 || mb_strlen($b) > 3000) out(['error' => 'Title (150) or content (3000 characters) is too long'], 400);
    q('insert into kb(title,body) values(?,?)', [$t, $b]);
    audit('kb_add', $t);
    out(['ok' => true]);
});
route('PUT', '/api/admin/kb/{kid}', ['admin'], function (array $a) {
    $d = body(); $t = trim(sstr($d['title'] ?? '')); $b = trim(sstr($d['body'] ?? ''));
    if ($t === '' || $b === '' || mb_strlen($t) > 150 || mb_strlen($b) > 3000) out(['error' => 'Title and content are required (max 150 / 3000 characters)'], 400);
    q('update kb set title=?,body=? where id=?', [$t, $b, (int)$a['kid']]);
    audit('kb_edit', (string)(int)$a['kid']);
    out(['ok' => true]);
});
route('DELETE', '/api/admin/kb/{kid}', ['admin'], function (array $a) { q('delete from kb where id=?', [(int)$a['kid']]); audit('kb_delete', (string)(int)$a['kid']); out(['ok' => true]); });

/* ---------------- chatbot ---------------- */
function chat_history(array $d): array {
    $raw = is_array($d['history'] ?? null) ? $d['history'] : [];
    $h = [];
    foreach (array_slice($raw, -6) as $x)
        if (is_array($x) && in_array($x['role'] ?? '', ['user', 'assistant'], true) && !empty($x['content'])) $h[] = ['role' => $x['role'], 'content' => mb_substr(sstr($x['content']), 0, 500)];
    return $h;
}
route('GET', '/api/public/location', null, function () {
    $mq = 'MHO Cantilan, ' . LOCATION;
    out(['address' => LOCATION,
         'map_url' => 'https://maps.google.com/maps?' . http_build_query(['q' => $mq, 'output' => 'embed', 'z' => 18]),
         'directions_url' => 'https://www.google.com/maps/search/?' . http_build_query(['api' => 1, 'query' => $mq])]);
});
route('POST', '/api/public/chat', null, function () {
    if (!throttle('chat', 15, 60)) out(['error' => 'Please wait a minute before asking more questions.'], 429);
    $d = body(); $text = mb_substr(trim(sstr($d['q'] ?? '')), 0, 300);
    if ($text === '') out(['error' => 'Type a question'], 400);
    [$reply, $mode] = public_answer($text, sstr($d['lang'] ?? 'en'), chat_history($d));
    out(['answer' => $reply, 'mode' => $mode]);
});
route('POST', '/api/chat', ['patient'], function () {
    $u = need(); $d = body(); $text = mb_substr(trim(sstr($d['q'] ?? '')), 0, 300);
    if (!throttle('chatu', 20, 60, true, 'u' . $u['id'])) out(['error' => 'Please wait a minute before asking more questions.'], 429);
    if ($text === '') out(['error' => 'Type a question'], 400);
    [$a, $mode] = patient_answer($text, (int)$u['id'], sstr($d['lang'] ?? 'en'), chat_history($d));
    out(['answer' => $a, 'mode' => $mode]);
});

/* ---------------- dispatch ---------------- */
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
// CSRF guard: writes must carry our custom header (a cross-site form or fetch cannot add it without a CORS preflight,
// which this server never grants) and, when the browser sends Origin, it must match this host.
if ($method !== 'GET') {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'docheck') out(['error' => 'Forbidden'], 403);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $hp = explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''));
        if (strcasecmp((string)parse_url($origin, PHP_URL_HOST), $hp[0]) !== 0 || (string)(parse_url($origin, PHP_URL_PORT) ?? '') !== ($hp[1] ?? '')) out(['error' => 'Forbidden'], 403);
    }
}

$allowed = [];
foreach ($ROUTES as [$m, $re, $roles, $h]) {
    if (!preg_match($re, $path, $mm)) continue;
    if ($m !== $method) { $allowed[] = $m; continue; }
    if ($roles) need(...$roles);
    $h(array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY));
    exit;
}
if ($allowed) { header('Allow: ' . implode(', ', array_unique($allowed))); out(['error' => 'Method not allowed'], 405); }
out(['error' => 'Not found'], 404);
