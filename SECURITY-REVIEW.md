# Security review of DOCheck!

Method: manual source review of all PHP and the front-end script. The code could **not be executed** in the review
environment (no PHP available), so nothing here is runtime-tested. Run the test list in DEPLOY-RENDER.md before use.

## Fixed in this version
| # | Issue found | Fix |
|---|---|---|
| 1 | Anyone could self-register and get immediate access, with no residency/PhilHealth check | Registration only files a request; staff verify against masterlist/PhilHealth before the account exists |
| 2 | Registration/forgot-password answers revealed which emails exist | Identical response either way; pending status shown only to someone who knows the password |
| 3 | Sensitive data (PhilHealth no., contact, address, check-up notes) stored as readable text | AES-256-GCM field encryption; PhilHealth lookups use a keyed hash; existing data is encrypted automatically |
| 4 | Password-reset token exposed part of the password hash, and the reset link was written to server logs | Token holds a keyed hash only; link never logged in production |
| 5 | Sessions stayed valid after password reset/change | Per-account session version; all sessions revoked on reset, other devices on change |
| 6 | No rate limiting on login/register/reset; chat limit shared by all users behind Render's proxy | Per-IP limits (real client IP via proxy hops), per-user chat limit |
| 7 | Login timing revealed whether an account exists/is locked | Equalized work for unknown/locked accounts |
| 8 | CSRF protection relied on an optional Origin header | Required `X-Requested-With` header on every write plus Origin check |
| 9 | No CSP/HSTS/Permissions-Policy; frame embedding allowed from same origin | CSP, HSTS, `X-Frame-Options: DENY`, nosniff, referrer and permissions policies |
| 10 | PHP errors/stack traces could reach visitors | `display_errors` off, generic JSON error, details only in server log |
| 11 | Anonymous visitors/bots each created a session file | Sessions only for requests that carry a session cookie |
| 12 | "Remember me" = 30 days on health data | 7 days |
| 13 | Login form rejected valid non-.com emails (bug); reset/KB inputs unbounded | Fixed; length/format validation on all inputs |
| 14 | No record of who viewed patient data | Audit log: patient list/history views, approvals, logins, KB edits |
| 15 | Chatbot answered registration/login questions incorrectly (e.g. "where do I create an account" returned the address); text mentioned a "server console" | Replaced by concept-based RAG; unanswerable questions are refused |
| 16 | AI could invent doctors/times or leak data | Context limited to retrieved data; answers rejected if they contain a doctor, date, time, long number or email not in the context |
| 17 | Possible duplicate patient numbers under simultaneous sign-ups | Retry on collision |

## Still your responsibility / known limits
* **Free Render disk is temporary** (see DEPLOY-RENDER.md). Back up `docheck.sqlite` on a paid plan.
* `DATA_KEY`/`SECRET_KEY` must be kept and backed up; losing `DATA_KEY` makes encrypted fields unreadable.
* Birthdate and name are stored unencrypted (needed to match the masterlist). Staff can see all patient records by design; the audit log records access, but there is no admin screen for it yet (table `audit`).
* Password reset by email needs SMTP. Without it, patients cannot self-reset (staff accounts can be reset by the admin).
* PhilHealth numbers cannot be verified automatically.
* CSP still allows inline scripts (the page uses inline handlers); moving them to external files would tighten it.
* Account lockout (5 wrong passwords) can be abused to lock someone out for 15 minutes; IP limits reduce this.
* The Terms/Privacy text is a template based on RA 10173. Have the RHU/municipal Data Protection Officer review it, register as required with the National Privacy Commission, and consider a data-sharing agreement before enabling the AI provider (questions typed by users are sent to it).
