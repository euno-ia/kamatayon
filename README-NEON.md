# DOCheck — Neon PostgreSQL

Neon hosts the database only. PHP runs locally or on a separate PHP host. This package removes Render deployment files. Use a fresh Neon database; no existing SQLite patient data was supplied or migrated.

## Windows / XAMPP setup
1. Extract to C:\xampp\htdocs\docheck (or preferably outside htdocs, e.g. C:\docheck). Never expose the private directory on a public web server. If under htdocs, add the supplied root .htaccess protection or move it outside htdocs.
2. In C:\xampp\php\php.ini enable extension=pdo_pgsql and extension=pgsql (remove leading semicolons). Check `C:\xampp\php\php.exe -m`. PHP 8.1+ is required. Enable openssl and optionally curl and mbstring.
3. In Neon create a database, click Connect, select the direct connection (disable pooling), copy the PostgreSQL URL. Copy private/.env.example to private/.env and set DATABASE_URL. The app requires verify-full TLS, even if the URL says require. If libpq does not support PGSSLROOTCERT=system, set PGSSLROOTCERT to the absolute path of a trusted CA PEM bundle from your OS or IT administrator. Do not disable certificate validation.
4. Generate two independent secrets using `C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` twice. Set SECRET_KEY and DATA_KEY. Keep these stable and private. Set DOCK_ADMIN_EMAIL and DOCK_ADMIN_PASSWORD (at least 12 characters, preferably 16+). Optionally set staff bootstrap credentials (16+ characters).
5. In Command Prompt, cd to the extracted project directory. Run `C:\xampp\php\php.exe private\setup.php`. This creates the PostgreSQL tables, RHU units and initial admin. Remove provisioning passwords from .env after success. Do not upload .env to Git.
6. Run `C:\xampp\php\php.exe -S localhost:8080 -t public_html public_html\router.php` and open http://localhost:8080. Keep the terminal open. No local MySQL needed. For Apache production, set DocumentRoot to public_html, enable rewrite and AllowOverride, configure HTTPS and FORCE_HTTPS=true, and set DOCK_BASE_URL to your real origin. Do not use PHP's development server publicly.

## Access / acceptance checks (run against a test Neon database)
 - Eligibility test: resident without PIN must register and link to their own masterlist record; verified family members must first be added under their household by staff. Nonresidents require verified PIN and address. Pending accounts cannot log in. Test both routes, invalid PIN, no masterlist match, duplicate account, and role isolation. Existing approvals remain valid if their current eligibility route qualifies.
- PIN format does not establish membership. No official PhilHealth API is included. The RHU must decide whether dependents qualify and how to verify them; current approval prevents sharing a PIN across portal accounts. Do not use the portal restriction to deny medical care.
- Password-reset email requires SMTP. External AI requires its own API key. Test with synthetic data only. Review privacy, hosting, backup and access policies before real health records.

## Verification limitations
PHP syntax checked; PostgreSQL/Neon integration and browser role flows not executed in this environment (no PDO PostgreSQL driver, PostgreSQL server or Neon credentials). Not a guarantee of bug-free operation. Use a dedicated test database before production. The original SECURITY-REVIEW.md describes the upstream version, not a new security certification.
