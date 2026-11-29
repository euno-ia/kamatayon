<?php
declare(strict_types=1);

/* DOCheck! - shared runtime (PHP port of models/db.py, controllers/guard.py and the auth helpers). */

const ROOT = __DIR__ . '/..';
const BARANGAYS = ['Bugsukan','Buntalid','Cabangahan','Cabas-an','Calagdaan','Consuelo','General Island','Lobo',
    'Magasang','Pag-antayan','Palasao','Parang','San Pedro','Tapi','Tigabong','Linintian','Magosilom'];
const STATUSES = ['On Duty','Off Duty','On Leave','Fully Booked'];
const NEW_UNITS = ['RHU Cantilan','RHU Madrid','Mata Health'];
const LANGS = ['en' => 'English', 'tl' => 'Tagalog', 'ceb' => 'Bisaya (Cebuano)'];
const LOCATION = 'Corner Urbiztondo & Copper Street, Purok 5, Barangay Magosilom, Cantilan, Surigao del Sur 8317, Philippines';
const SCHEMA_VERSION = 4;
const TERMS_VERSION = '2026-11-neon';
const NONRES = 'Outside Cantilan';
const SESSION_NAME = 'docheck_session';

/* ---------- environment (.env like the Flask edition) ---------- */
function load_env(): void {
    $f = ROOT . '/.env';
    if (!is_file($f)) return;
    foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k); $v = trim(trim($v), "\"'");
        if (getenv($k) === false) { putenv("$k=$v"); $_ENV[$k] = $v; }
    }
}
function env(string $k, string $d = ''): string { $v = getenv($k); return ($v === false || $v === '') ? $d : (string)$v; }
load_env();
function data_dir(): string { $d = env('DOCK_DATA_DIR'); return $d !== '' ? rtrim($d, '/') : ROOT . '/database'; }

/* Never show PHP errors/stack traces to visitors; log them server-side only. */
ini_set('display_errors', '0');
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e): void {
    error_log('[DOCheck ERROR] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') { fwrite(STDERR, "Error: " . $e->getMessage() . PHP_EOL); exit(1); }
    if (!headers_sent()) http_response_code(500);
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (str_starts_with($path, '/api')) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Something went wrong. Please try again.']);
    } else {
        if (!headers_sent()) header('Content-Type: text/plain; charset=utf-8');
        echo 'Something went wrong. Please try again later.';
    }
});

/* mbstring is optional on desktop PHP builds: small fallbacks keep the app working without it. */
if (!function_exists('mb_strlen')) { function mb_strlen(string $s, ?string $e = null): int { return preg_match_all('/./us', $s); } }
if (!function_exists('mb_substr')) { function mb_substr(string $s, int $start, ?int $len = null, ?string $e = null): string { preg_match_all('/./us', $s, $m); return implode('', array_slice($m[0], $start, $len)); } }
// The Flask edition used the server's local date; PHP defaults to UTC, which shifts "today" by a day in the Philippines.
date_default_timezone_set(env('DOCK_TIMEZONE', 'Asia/Manila'));

function lc(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/* ---------- output ---------- */
function out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function body(): array {
    $x = json_decode((string)file_get_contents('php://input', false, null, 0, 200000), true);
    return is_array($x) ? $x : [];
}
function sstr($v): string { return is_string($v) ? $v : (is_scalar($v) ? (string)$v : ''); }

/* ---------- database ---------- */
function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) throw new RuntimeException('Enable PHP pdo_pgsql');
    $url = parse_url(env('DATABASE_URL'));
    if (!$url || !in_array($url['scheme'] ?? '', ['postgres','postgresql'], true) || empty($url['host']) || empty($url['path'])) throw new RuntimeException('Set DATABASE_URL in private/.env');
    $host = $url['host']; $name = rawurldecode(ltrim($url['path'], '/')); $port = (int)($url['port'] ?? 5432);
    if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $name)) throw new RuntimeException('Invalid database host or name');
    $dsn = "pgsql:host=$host;port=$port;dbname=$name;sslmode=verify-full;connect_timeout=10";
    // Route Neon connections even on libpq builds without SNI support.
    if (str_ends_with(strtolower($host), '.neon.tech')) {
        $endpoint = explode('.', $host, 2)[0];
        if (!preg_match('/^ep-[a-z0-9-]+$/D', $endpoint)) throw new RuntimeException('Invalid Neon endpoint');
        $dsn .= ';options=endpoint=' . $endpoint;
    }
    $ca = env('PGSSLROOTCERT', 'system');
    if ($ca !== '') { if (str_contains($ca, ';')) throw new RuntimeException('Invalid CA path'); $dsn .= ';sslrootcert=' . $ca; }
    $pdo = new PDO($dsn, rawurldecode($url['user'] ?? ''), rawurldecode($url['pass'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    if (PHP_SAPI === 'cli' && defined('DOCK_SETUP')) {
        $pdo->beginTransaction();
        try { $pdo->exec('SELECT pg_advisory_xact_lock(72631842)'); init_db($pdo); $pdo->commit(); }
        catch (Throwable $e) { $pdo->rollBack(); $pdo = null; throw $e; }
    }
    return $pdo;
}
/** Run a statement. Returns rows for SELECTs (or the first row / null with $one), and the statement otherwise. */
function q(string $sql, array $args = [], bool $one = false) {
    $s = db()->prepare($sql);
    $s->execute(array_values($args));
    if ($s->columnCount() === 0) return $s;
    return $one ? ($s->fetch() ?: null) : $s->fetchAll();
}
function last_id(): int { return (int)db()->query('SELECT lastval()')->fetchColumn(); }
function marks(int $n): string { return implode(',', array_fill(0, $n, '?')); }

function work_days(int $n = 6, ?DateTimeImmutable $start = null): array {
    $d = $start ?? new DateTimeImmutable('today'); $out = [];
    while (count($out) < $n) {
        if ((int)$d->format('N') !== 7) $out[] = $d->format('Y-m-d');   // Mon-Sat only
        $d = $d->modify('+1 day');
    }
    return $out;
}
function next_no(): int {
    return (int)db()->query("SELECT nextval('patient_number_seq')")->fetchColumn();
}
function pno(int $n): string { return sprintf('PT-%04d', $n); }

function normalize_philhealth($v): ?string {
    if ($v === null) return null;
    if (!is_string($v)) throw new InvalidArgumentException('PhilHealth number must be entered as text');
    $v = trim($v);
    if ($v === '') return null;
    $n = preg_replace('/[\s-]/', '', $v);
    if (!preg_match('/^\d{12}$/', $n)) throw new InvalidArgumentException('PhilHealth number must contain exactly 12 digits');
    return $n;
}
function valid_email(string $e): bool { return strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function valid_date(string $d): bool { $b = DateTimeImmutable::createFromFormat('!Y-m-d', $d); return $b !== false && $b->format('Y-m-d') === $d; }
function clean(string $s, int $max): string {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}
function strong(string $p): bool {
    return strlen($p) >= 10 && strlen($p) <= 128 && preg_match('/[a-z]/', $p) && preg_match('/[A-Z]/', $p) && preg_match('/\d/', $p) && preg_match('/[^\w\s]/', $p);
}

/* ---------- passwords (also accepts werkzeug pbkdf2 hashes from the Flask edition) ---------- */
function verify_pw(string $hash, string $pw): bool {
    if (str_starts_with($hash, 'pbkdf2:')) {                 // pbkdf2:sha256:600000$salt$hex
        [$meta, $salt, $hex] = array_pad(explode('$', $hash, 3), 3, '');
        $p = explode(':', $meta);
        if (count($p) !== 3 || !in_array($p[1], hash_algos(), true) || $hex === '') return false;
        return hash_equals($hex, hash_pbkdf2($p[1], $pw, $salt, (int)$p[2], strlen($hex)));
    }
    return $hash !== '' && password_verify($pw, $hash);
}
function hash_pw(string $pw): string { return password_hash($pw, PASSWORD_DEFAULT); }

/* ---------- secret key + signed tokens (password reset) ---------- */
function secret_key(): string {
    static $k = null;
    if ($k !== null) return $k;
    $k = env('SECRET_KEY');
    if ($k === '') {
        $f = data_dir() . '/.secret';
        if (!is_file($f)) { if (!is_dir(dirname($f))) mkdir(dirname($f), 0770, true); file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
        $k = trim((string)file_get_contents($f));
    }
    return $k;
}
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function sign_token(array $payload): string {
    $p = b64u(json_encode($payload));
    return $p . '.' . hash_hmac('sha256', $p, secret_key());
}
function read_token(string $t, int $maxAge): ?array {
    $parts = explode('.', $t);
    if (count($parts) !== 2) return null;
    if (!hash_equals(hash_hmac('sha256', $parts[0], secret_key()), $parts[1])) return null;
    $d = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($d) || !isset($d['iat']) || time() - (int)$d['iat'] > $maxAge) return null;
    return $d;
}

/* ---------- field-level encryption (AES-256-GCM) for sensitive personal data ---------- */
function data_key(): string {
    static $k = null;
    if ($k !== null) return $k;
    $e = env('DATA_KEY');
    $k = $e !== '' ? hash('sha256', $e, true) : hash_hkdf('sha256', secret_key(), 32, 'docheck-data-v1');
    return $k;
}
function enc(?string $v): ?string {
    if ($v === null || $v === '' || str_starts_with($v, 'enc1:')) return $v;
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($v, 'aes-256-gcm', data_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) throw new RuntimeException('encryption failed');
    return 'enc1:' . b64u($iv . $tag . $ct);
}
function dec(?string $v): ?string {
    if ($v === null || $v === '' || !str_starts_with($v, 'enc1:')) return $v;   // legacy plaintext passes through
    $raw = base64_decode(strtr(substr($v, 5), '-_', '+/'));
    if ($raw === false || strlen($raw) < 29) return null;
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', data_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
/** Keyed hash so a value (e.g. a PhilHealth number) can be matched without storing it in readable form. */
function blind(string $v): string { return hash_hmac('sha256', 'bi:' . $v, data_key()); }
function pii_row(array $r): array {
    foreach (['philhealth_no', 'contact', 'address', 'notes', 'followup'] as $k)
        if (array_key_exists($k, $r)) $r[$k] = dec($r[$k] === null ? null : (string)$r[$k]);
    return $r;
}
function pii_rows(array $rows): array { return array_map('pii_row', $rows); }

/* ---------- client IP + rate limiting ---------- */
function client_ip(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $hops = (int)env('TRUSTED_PROXY_HOPS', '1');   // number of reverse proxies in front of the app (Render = 1)
    $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($hops > 0 && $xff !== '') {
        $parts = array_map('trim', explode(',', $xff));
        $i = count($parts) - $hops;
        if ($i >= 0 && filter_var($parts[$i], FILTER_VALIDATE_IP) !== false) $ip = $parts[$i];
    }
    return $ip;
}
/** Returns false when the caller is over the limit. $hit=false only checks, without recording an attempt. */
function throttle(string $bucket, int $max, int $window, bool $hit = true, ?string $who = null): bool {
    $key = $bucket . '|' . ($who ?? client_ip());
    $now = microtime(true);
    if (mt_rand(1, 50) === 1) q('delete from rate_limit where ts < ?', [$now - 86400]);
    $c = (int)q('select count(*) c from rate_limit where client=? and ts>?', [$key, $now - $window], true)['c'];
    if ($c >= $max) return false;
    if ($hit) q('insert into rate_limit(client,ts) values(?,?)', [$key, $now]);
    return true;
}

/* ---------- sessions ---------- */
function session_cookie_opts(int $lifetime): array {
    return ['lifetime' => $lifetime, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()];
}
function start_session(int $lifetime = 0): void {
    $dir = data_dir() . '/sessions';
    if (!is_dir($dir)) @mkdir($dir, 0770, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)(7 * 86400));
    session_name(SESSION_NAME);
    session_set_cookie_params(session_cookie_opts($lifetime));
    session_start();
}
function login_session(array $u, bool $remember): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    start_session($remember ? 7 * 86400 : 0);   // "remember me" = 7 days; otherwise a browser-session cookie
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$u['id'], 'role' => $u['role'], 'remember' => $remember, 't' => time(), 'v' => (int)($u['token_ver'] ?? 0)];
}
function logout_session(): void {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    setcookie(SESSION_NAME, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => is_https()]);
}
function boot_session(): void {
    if (empty($_COOKIE[SESSION_NAME])) return;   // no cookie = no session file for anonymous visitors/bots
    start_session();
    if (isset($_SESSION['uid'])) {   // 20 minute idle timeout unless "remember me" was ticked
        if (empty($_SESSION['remember']) && time() - (int)($_SESSION['t'] ?? 0) > 1200) { $_SESSION = []; return; }
        $_SESSION['t'] = time();
    }
}
function patient_eligible(array $u): bool {
    return $u['role'] !== 'patient' || ((in_array($u['barangay'] ?? null, BARANGAYS, true) || (($u['barangay'] ?? null) === NONRES && !empty($u['philhealth_idx']))) && !empty($u['eligibility_verified_at']));
}
function me_row(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = q('select id,name,email,role,barangay,patient_no,active,token_ver,consent_at,reg_type,philhealth_idx,eligibility_verified_at from users where id=?', [$_SESSION['uid']], true);
    // deactivated accounts, and sessions issued before a password change/reset, lose access immediately
    if (!$u || !patient_eligible($u) || (int)$u['active'] === 0 || (int)$u['token_ver'] !== (int)($_SESSION['v'] ?? 0)) { $_SESSION = []; return null; }
    return $u;
}
function bump_token(int $uid): int {
    q('update users set token_ver=coalesce(token_ver,0)+1 where id=?', [$uid]);
    return (int)q('select token_ver from users where id=?', [$uid], true)['token_ver'];
}
function need(string ...$roles): array {
    $u = me_row();
    if (!$u) out(['error' => 'Unauthorized'], 401);
    if ($roles && !in_array($u['role'], $roles, true)) out(['error' => 'Forbidden'], 403);
    return $u;
}
function audit(string $action, string $detail, ?int $who = null): void {
    q('insert into audit(who,action,detail) values(?,?,?)', [$who ?? ($_SESSION['uid'] ?? null), $action, $detail]);
}
function send_security_headers(): void {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-src https://www.google.com https://maps.google.com; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
}

/* ---------- masterlist matching + registration approval ---------- */
function name_tokens(string $n): array {
    $n = strtr(lc($n), ['ñ' => 'n']);
    $n = preg_replace('/[^a-z0-9\s]/u', ' ', $n) ?? '';
    $skip = ['jr', 'sr', 'ii', 'iii', 'iv', 'de', 'dela', 'del', 'la', 'y'];
    $t = [];
    foreach (preg_split('/\s+/', trim($n)) ?: [] as $x) if (strlen($x) > 1 && !in_array($x, $skip, true)) $t[] = $x;
    sort($t);
    return $t;
}
/** 2 = same name (any order), 1 = close (one name contains the other, or very similar), 0 = different */
function name_match_level(string $a, string $b): int {
    $ta = name_tokens($a); $tb = name_tokens($b);
    if (!$ta || !$tb) return 0;
    if ($ta === $tb) return 2;
    $common = count(array_intersect($ta, $tb));
    if ($common >= 2 && ($common === count($ta) || $common === count($tb))) return 1;
    similar_text(implode(' ', $ta), implode(' ', $tb), $pct);
    return $pct >= 90 ? 1 : 0;
}
/** Unclaimed masterlist records (no login yet) that could belong to the person in a registration request. */
function masterlist_candidates(array $req): array {
    $rows = q("select id,patient_no,name,birthdate,barangay,philhealth_idx from users where role='patient' and email is null and pw is null");
    $idx = (string)($req['philhealth_idx'] ?? '');
    $bd = (string)($req['birthdate'] ?? '');
    $out = [];
    foreach ($rows as $r) {
        $lvl = name_match_level((string)$req['name'], (string)$r['name']);
        $bdOk = $bd !== '' && (string)$r['birthdate'] === $bd;
        $phOk = $idx !== '' && (string)$r['philhealth_idx'] !== '' && hash_equals((string)$r['philhealth_idx'], $idx);
        if (!(($lvl > 0 && $bdOk) || $phOk)) continue;
        $brOk = $req['reg_type'] === 'resident' && (string)$r['barangay'] === (string)$req['barangay'];
        $score = ($phOk ? 4 : 0) + ($lvl === 2 ? 3 : ($lvl === 1 ? 1 : 0)) + ($bdOk ? 3 : 0) + ($brOk ? 1 : 0);
        $exact = $lvl === 2 && $bdOk && ($brOk || $req['reg_type'] !== 'resident');
        $out[] = ['id' => (int)$r['id'], 'patient_no' => $r['patient_no'], 'name' => $r['name'], 'barangay' => $r['barangay'],
                  'birthdate' => $r['birthdate'], 'match' => $exact ? 'exact' : 'possible', 'score' => $score];
    }
    usort($out, fn($x, $y) => $y['score'] <=> $x['score']);
    return array_slice($out, 0, 5);
}
function insert_user_from_request(array $r): int {
    $b = $r['reg_type'] === 'resident' ? $r['barangay'] : NONRES;
    for ($i = 0; ; $i++) {
        try {
            q("insert into users(email,pw,role,name,barangay,contact,patient_no,philhealth_no,philhealth_idx,birthdate,address,reg_type,consent_at,consent_ver,active)
               values(?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)",
              [$r['email'], $r['pw'], 'patient', $r['name'], $b, $r['contact'], pno(next_no()), $r['philhealth_no'], $r['philhealth_idx'],
               $r['birthdate'], $r['address'], $r['reg_type'], $r['consent_at'], $r['consent_ver']]);
            return last_id();
        } catch (PDOException $e) { throw $e; }   // patient_no collision under concurrent signups: retry
    }
}
/** Approves a pending request: links it to an existing masterlist record, or creates a verified new patient record. */
function approve_request(int $rid, ?int $linkTo, bool $createNew, ?int $by): void {
    $pdo = db();
    $pdo->beginTransaction();
    try {
    $pdo->exec('SELECT pg_advisory_xact_lock(72631843)');
    $r = q("select * from registration_requests where id=? and status='pending' FOR UPDATE", [$rid], true);
    if (!$by || !$r || !in_array($r['reg_type'], ['resident','philhealth'], true) || ($r['reg_type'] === 'resident' ? (!in_array($r['barangay'], BARANGAYS, true) || (!$linkTo && !$createNew)) : empty($r['philhealth_idx']))) throw new RuntimeException('Link a verified Cantilan masterlist record or verify nonresident PhilHealth membership');
    if (!$r) throw new RuntimeException('Request not found or already processed');
    if (!empty($r['philhealth_idx']) && q('select 1 from users where philhealth_idx=? and pw is not null and email is not null', [$r['philhealth_idx']], true)) throw new RuntimeException('PhilHealth number already belongs to a portal account');
    if (q('select 1 from users where email=?', [$r['email']], true)) throw new RuntimeException('That email already has an account');
        if ($linkTo) {
            $t = q("select id,name,birthdate,barangay,philhealth_idx from users where id=? and role='patient' and email is null and pw is null FOR UPDATE", [$linkTo], true);
            if (!$t) throw new RuntimeException('That masterlist record is not available (already linked, or not found)');
            if ($t['barangay'] !== ($r['reg_type'] === 'resident' ? $r['barangay'] : NONRES) || $t['birthdate'] !== $r['birthdate'] || name_match_level($t['name'], $r['name']) !== 2 || (!empty($r['philhealth_idx']) && !empty($t['philhealth_idx']) && $t['philhealth_idx'] !== $r['philhealth_idx'])) throw new RuntimeException('Masterlist identity or eligibility does not match; correct the record first');
            q("update users set email=?,pw=?,reg_type=?,consent_at=?,consent_ver=?,active=1,failed=0,locked_until=0,
                philhealth_no=case when philhealth_no is null or philhealth_no='' then ? else philhealth_no end,
                philhealth_idx=case when philhealth_idx is null or philhealth_idx='' then ? else philhealth_idx end,
                contact=case when contact is null or contact='' then ? else contact end,
                birthdate=case when birthdate is null or birthdate='' then ? else birthdate end
               where id=?",
              [$r['email'], $r['pw'], $r['reg_type'], $r['consent_at'], $r['consent_ver'], $r['philhealth_no'], $r['philhealth_idx'], $r['contact'], $r['birthdate'], $linkTo]);
            $uid = $linkTo;
        } elseif ($r['reg_type'] === 'philhealth' || $createNew) {
            if ($r['reg_type'] === 'resident') {
                foreach (q("select name,birthdate from users where role='patient' and (birthdate=? or birthdate is null or birthdate='')", [$r['birthdate']]) as $existing) {
                    if (name_match_level($existing['name'], $r['name']) === 2) throw new RuntimeException('A patient record may already exist. Review the masterlist before creating a new record.');
                }
                if (masterlist_candidates($r)) throw new RuntimeException('Review existing possible masterlist matches first');
            }
            $uid = insert_user_from_request($r);
        } else {
            throw new RuntimeException('Choose the matching masterlist record; add verified family members to the masterlist first');
        }
        q('update users set eligibility_verified_at=?, eligibility_verified_by=? where id=?', [date('c'), $by, $uid]);
        q("update registration_requests set status='approved',pw='',matched_user_id=?,decided_by=?,decided_at=? where id=?", [$uid, $by, date('c'), $rid]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/* ---------- outbound http + SMTP ---------- */
function http_post_json(string $url, array $headers, array $body): array {
    $json = json_encode($body);
    $hdr = array_merge(['Content-Type: application/json'], $headers);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $hdr), 'content' => $json, 'timeout' => 30, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $ctx); $code = 200;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
    }
    if ($raw === false || $raw === null || $code >= 400) { error_log('[AI ERROR] HTTP ' . $code); throw new RuntimeException('ai'); }
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) throw new RuntimeException('ai');
    return $j;
}

function smtp_send(string $to, string $subject, string $text): bool {
    $host = env('SMTP_HOST'); $user = env('SMTP_USER'); $pass = env('SMTP_PASSWORD');
    $from = env('SMTP_FROM', $user); $port = (int)env('SMTP_PORT', '587');
    if ($host === '' || $from === '' || ($user !== '' && $pass === '')) return false;
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 15);
    if (!$fp) return false;
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c, string $ok) use ($fp, $read) { fwrite($fp, $c . "\r\n"); return str_starts_with($read(), $ok); };
    try {
        if (!str_starts_with($read(), '220')) return false;
        if (!$cmd('EHLO docheck.local', '250')) return false;
        if ($port !== 465) {
            if (!$cmd('STARTTLS', '220')) return false;
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return false;
            if (!$cmd('EHLO docheck.local', '250')) return false;
        }
        if ($user !== '') {
            if (!$cmd('AUTH LOGIN', '334') || !$cmd(base64_encode($user), '334') || !$cmd(base64_encode($pass), '235')) return false;
        }
        if (!$cmd("MAIL FROM:<$from>", '250') || !$cmd("RCPT TO:<$to>", '250') || !$cmd('DATA', '354')) return false;
        $msg = "From: $from\r\nTo: $to\r\nSubject: $subject\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n"
             . preg_replace('/^\./m', '..', str_replace("\n", "\r\n", $text)) . "\r\n.";
        $ok = $cmd($msg, '250');
        $cmd('QUIT', '221');
        return $ok;
    } finally { fclose($fp); }
}

/* ---------- schema + first-run provisioning (port of init_db) ---------- */
function ensure_col(PDO $pdo, string $table, string $col, string $ddl): void {
    $pdo->exec("ALTER TABLE $table ADD COLUMN IF NOT EXISTS $col $ddl");
}
/** Encrypts any legacy plaintext sensitive fields in place (safe to run repeatedly). */
function migrate_pii(PDO $pdo): void {
    $up = $pdo->prepare('UPDATE users SET philhealth_no=?,contact=?,address=?,philhealth_idx=? WHERE id=?');
    foreach ($pdo->query('SELECT id,philhealth_no,contact,address,philhealth_idx FROM users')->fetchAll() as $r) {
        $needs = false;
        foreach (['philhealth_no', 'contact', 'address'] as $k)
            if ($r[$k] !== null && $r[$k] !== '' && !str_starts_with((string)$r[$k], 'enc1:')) $needs = true;
        $plainPh = dec($r['philhealth_no'] === null ? null : (string)$r['philhealth_no']);
        $idx = $r['philhealth_idx'];
        if ($plainPh !== null && $plainPh !== '' && ($idx === null || $idx === '')) { $idx = blind($plainPh); $needs = true; }
        if (!$needs) continue;
        $up->execute([enc($plainPh), enc(dec($r['contact'])), enc(dec($r['address'])), $idx, $r['id']]);
    }
    $uc = $pdo->prepare('UPDATE checkups SET notes=?,followup=? WHERE id=?');
    foreach ($pdo->query('SELECT id,notes,followup FROM checkups')->fetchAll() as $r) {
        $plain = false;
        foreach (['notes', 'followup'] as $k) if ($r[$k] !== null && $r[$k] !== '' && !str_starts_with((string)$r[$k], 'enc1:')) $plain = true;
        if ($plain) $uc->execute([enc(dec($r['notes'])), enc(dec($r['followup'])), $r['id']]);
    }
}
function init_db(PDO $pdo): void {
    $pdo->exec((string)file_get_contents(ROOT . '/database/schema.sql'));
    ensure_col($pdo, 'users', 'nickname', 'TEXT');
    ensure_col($pdo, 'users', 'reg_type', 'TEXT');
    ensure_col($pdo, 'users', 'consent_at', 'TEXT');
    ensure_col($pdo, 'users', 'consent_ver', 'TEXT');
    ensure_col($pdo, 'users', 'token_ver', 'INTEGER DEFAULT 0');
    ensure_col($pdo, 'users', 'philhealth_idx', 'TEXT');
    $pdo->exec("SELECT setval('patient_number_seq', GREATEST((SELECT last_value FROM patient_number_seq), COALESCE((SELECT max(CAST(substr(patient_no,4) AS integer)) FROM users WHERE patient_no ~ '^PT-[0-9]+$'),0),1))");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_phidx ON users(philhealth_idx)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_bd ON users(birthdate)');
    $ins = $pdo->prepare('INSERT INTO rhu_units(name) VALUES(?) ON CONFLICT DO NOTHING');
    foreach (NEW_UNITS as $n) $ins->execute([$n]);
    migrate_pii($pdo);
}
function run_provisioning(PDO $pdo, bool $verbose = false): void {
    $say = function (string $m) use ($verbose) { error_log($m); if ($verbose) fwrite(STDOUT, $m . PHP_EOL); };
    $one = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetch() ?: null; };
    $exec = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s; };

    $ae = lc(trim(env('BOOTSTRAP_ADMIN_EMAIL'))); $ap = env('BOOTSTRAP_ADMIN_PASSWORD');
    if ($ae && $ap) {
        if ($one("SELECT 1 FROM users WHERE role='admin'")) $say('[BOOTSTRAP] Administrator already exists; bootstrap does not reset accounts.');
        elseif ($one('SELECT 1 FROM users WHERE lower(email)=?', [$ae])) $say('[BOOTSTRAP] Admin email belongs to an existing account; role not changed.');
        elseif (strlen($ap) < 16 || !valid_email($ae)) $say('[BOOTSTRAP] Admin account not created: valid email and 16+ character password required.');
        else { $exec("INSERT INTO users(email,pw,role,name) VALUES(?,?,'admin','RHU Administrator')", [$ae, hash_pw($ap)]); $say('[BOOTSTRAP] Initial administrator account created.'); }
    }
    $se = lc(trim(env('BOOTSTRAP_STAFF_EMAIL'))); $sp = env('BOOTSTRAP_STAFF_PASSWORD');
    if ($se && $sp) {
        if (strlen($sp) < 16) $say('[BOOTSTRAP] Staff account not created: password must have at least 16 characters.');
        elseif (!valid_email($se)) $say('[BOOTSTRAP] Staff account not created: invalid email address.');
        elseif ($one('SELECT 1 FROM users WHERE email=?', [$se])) $say('[BOOTSTRAP] Staff email already belongs to an existing account; no changes made.');
        else { $exec("INSERT INTO users(email,pw,role,name,active) VALUES(?,?,'staff','RHU Staff',1)", [$se, hash_pw($sp)]); $say('[BOOTSTRAP] Initial staff account created successfully.'); }
    }
    foreach (['admin', 'staff'] as $role) {   // one-time recovery of an EXISTING account
        $pre = 'RECOVER_' . strtoupper($role);
        $em = lc(trim(env($pre . '_EMAIL'))); $pw = env($pre . '_PASSWORD'); $tok = trim(env($pre . '_TOKEN'));
        if (!$em && !$pw && !$tok) continue;
        if (!($em && $pw && $tok)) { $say("[RECOVERY] $role: missing recovery settings; no changes made."); continue; }
        if (strlen($pw) < 16 || !preg_match('/^[a-zA-Z0-9_-]{32,}$/', $tok)) { $say("[RECOVERY] $role: password must be 16+ characters and token 32+ alphanumeric characters; no changes made."); continue; }
        $t = $one('SELECT id,role FROM users WHERE lower(email)=?', [$em]);
        if (!$t || $t['role'] !== $role) { $say("[RECOVERY] $role: no existing account with the matching role and email; no changes made."); continue; }
        $dg = hash('sha256', $role . ':' . $tok);
        if ($one('SELECT 1 FROM account_recovery_events WHERE token_digest=?', [$dg])) { $say("[RECOVERY] $role: recovery token already used; no changes made."); continue; }
        $exec('UPDATE users SET pw=?,failed=0,locked_until=0,active=1 WHERE id=? AND role=?', [hash_pw($pw), $t['id'], $role]);
        $exec('INSERT INTO account_recovery_events(token_digest,account_id) VALUES(?,?)', [$dg, $t['id']]);
        $say("[RECOVERY] $role: existing account password reset successfully. Remove recovery environment variables now.");
    }
    $ce = lc(trim(env('CREATE_ADMIN_EMAIL'))); $cp = env('CREATE_ADMIN_PASSWORD'); $ct = trim(env('CREATE_ADMIN_TOKEN'));
    if ($ce || $cp || $ct) {
        $dg = hash('sha256', 'create-admin:' . $ct);
        if (!($ce && $cp && $ct)) $say('[ADMIN ACCESS] Missing CREATE_ADMIN_* settings; no changes made.');
        elseif (!valid_email($ce)) $say('[ADMIN ACCESS] Invalid email; no changes made.');
        elseif (strlen($cp) < 16 || !preg_match('/[a-z]/', $cp) || !preg_match('/[A-Z]/', $cp) || !preg_match('/\d/', $cp) || !preg_match('/[^\w\s]/', $cp)) $say('[ADMIN ACCESS] Password must have 16+ characters including upper/lowercase, number and symbol.');
        elseif (!preg_match('/^[A-Za-z0-9_-]{32,}$/', $ct)) $say('[ADMIN ACCESS] Token must be 32+ random URL-safe characters; no changes made.');
        elseif ($one('SELECT 1 FROM account_recovery_events WHERE token_digest=?', [$dg])) $say('[ADMIN ACCESS] One-time token already used; no changes made.');
        elseif ($one('SELECT id FROM users WHERE lower(email)=?', [$ce])) $say('[ADMIN ACCESS] Email already belongs to an account; no changes made.');
        else {
            $exec("INSERT INTO users(email,pw,role,name,active,failed,locked_until) VALUES(?,?,'admin','RHU Administrator',1,0,0)", [$ce, hash_pw($cp)]);
            $exec('INSERT INTO account_recovery_events(token_digest,account_id) VALUES(?,?)', [$dg, (int)$pdo->query('SELECT lastval()')->fetchColumn()]);
            $say('[ADMIN ACCESS] New administrator account created successfully. Remove CREATE_ADMIN_* environment variables now.');
        }
    }
    // Optional demonstration roster (DEMO ONLY, not real RHU availability).
    if (lc(env('SEED_DEMO_DOCTORS')) === 'true' && !$one('SELECT 1 FROM doctors LIMIT 1')) {
        $unit = $one('SELECT id FROM rhu_units WHERE name=?', ['RHU Cantilan']);
        if ($unit) {
            $ex = [['DEMO - Dr. Ana Reyes', 'Obstetrics and Gynecology'], ['DEMO - Dr. Carlo Navarro', 'Family Medicine'], ['DEMO - Dr. Eduardo Bautista', 'Geriatrics'],
                   ['DEMO - Dr. Jose Dela Cruz', 'Pediatrics'], ['DEMO - Dr. Liza Mercado', 'Dentistry'], ['DEMO - Dr. Maria Santos', 'General Medicine'],
                   ['DEMO - Dr. Patricia Lim', 'Dermatology'], ['DEMO - Dr. Ramon Villanueva', 'Internal Medicine']];
            foreach ($ex as $i => [$name, $spec]) {
                $exec('INSERT INTO doctors(name,specialty,rhu_id) VALUES(?,?,?)', [$name, $spec, $unit['id']]);
                $did = (int)$pdo->query('SELECT lastval()')->fetchColumn();
                foreach (work_days(14) as $di => $day) {
                    $rot = ($di + count($ex) - $i) % 7;
                    $st = $rot === 2 ? 'On Leave' : (in_array($rot, [3, 6], true) ? 'Off Duty' : 'On Duty');
                    $exec('INSERT INTO schedules(doctor_id,date,shift,status,rhu_id) VALUES(?,?,?,?,?) ON CONFLICT DO NOTHING', [$did, $day, $st === 'On Duty' ? '08:00-17:00' : '—', $st, $unit['id']]);
                }
            }
        }
    }
}
