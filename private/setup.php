<?php
declare(strict_types=1);
/* Optional CLI provisioning. The database is also created automatically on first request.
   First administrator:  DOCK_ADMIN_EMAIL + DOCK_ADMIN_PASSWORD (12+ chars), then:  php setup.php
   Other one-time options (BOOTSTRAP_*, RECOVER_*, CREATE_ADMIN_*, SEED_DEMO_DOCTORS) are described in .env.example. */
define('DOCK_SETUP', true);
require __DIR__ . '/app/bootstrap.php';

$pdo = db();
run_provisioning($pdo, true);
$email = lc(trim(env('DOCK_ADMIN_EMAIL'))); $pw = env('DOCK_ADMIN_PASSWORD');
if ($email === '' && $pw === '') { echo "Database ready. Set DOCK_ADMIN_EMAIL and DOCK_ADMIN_PASSWORD to create the first administrator.\n"; exit(0); }
if (!valid_email($email) || strlen($pw) < 12) { fwrite(STDERR, "DOCK_ADMIN_EMAIL must be a valid email and DOCK_ADMIN_PASSWORD at least 12 characters.\n"); exit(1); }
if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn() > 0) { echo "An admin already exists; no changes made.\n"; exit(0); }
if ($pdo->query('SELECT 1 FROM users WHERE lower(email)=' . $pdo->quote($email))->fetchColumn()) { fwrite(STDERR, "That email already belongs to another account; no changes made.\n"); exit(1); }
$st = $pdo->prepare("INSERT INTO users(email,pw,role,name) VALUES(?,?,'admin','RHU Administrator')");
$st->execute([$email, hash_pw($pw)]);
echo "Administrator created.\n";
