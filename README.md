# GhanaFinePay (PHP)

Plain-PHP port of the original React + Node/Express app. PHP 8.1+ with `pdo_mysql` and `curl`, MySQL 8.0.13+ or MariaDB 10.4+ (XAMPP). No Composer packages.

Roles: citizen, MTTD officer, admin. Sessions + CSRF tokens, bcrypt (`password_hash`), validated input, transactional fine issuing,
progressive ANPR camera fines (120/120/120/180/240/court), Paystack + officer-verified MoMo payments, audit log.

## XAMPP (Windows)
See `XAMPP.md`: copy the folder to `htdocs`, start Apache and MySQL, then open `http://localhost/ghanafinepay/public/setup.php`.

## Quick demo (no MySQL needed)
`./run_demo.sh` then follow `DEMO.md`. It uses SQLite and a fake Paystack checkout.

## Run it (MySQL, real setup)
```bash
mysql -u root -p < schema.sql
cp .env.example .env          # edit DB_PASSWORD, ANPR_API_KEY, PAYSTACK_SECRET_KEY, APP_URL
php seed.php                  # demo users (password 123456) + one sample fine
php -S localhost:8000 -t public public/router.php
```
Open http://localhost:8000. On Apache/Nginx, point the document root at `public/` (`public/.htaccess` routes `/api/*`; for Nginx send `/api/` to `public/api/index.php`).

Demo logins (password `123456`): citizen 0242222222, officer 0241111111, admin 0240000000.

## What maps to what
| Original | PHP |
|---|---|
| `backend/src/routes/auth.js` | `public/login.php`, `signup.php`, `logout.php` (sessions instead of JWT) |
| `routes/fines.js` | `public/officer.php` (issue fine), `citizen.php` (my fines), `admin.php` (analytics), `api/index.php` (`/api/fines/offences/list`) |
| `routes/payments.js` | `citizen.php` (Paystack start), `momo.php` (manual MoMo), `officer.php` (verify), `receipt.php`, `payment_callback.php`, `api/index.php` (webhook) |
| `routes/anpr.js` | `public/api/index.php` -> `POST /api/anpr/detect` |
| `utils/offences.js`, `utils/paystack.js` | `lib/offences.php`, `lib/paystack.php` |
| `middleware/auth.js` | `lib/app.php` (`require_login`) + API key check in `api/index.php` |
| `config/db.js`, `seed.js`, `schema.sql` | `config/db.php`, `seed.php`, `schema.sql` (unchanged) |
| React pages/components, `styles.css`, PWA files | server-rendered pages, `includes/`, `public/assets/styles.css`, `manifest.webmanifest`, `sw.js`, `offline.html` |

## Test the ANPR endpoint
```bash
curl -X POST http://localhost:8000/api/anpr/detect \
  -H "Content-Type: application/json" -H "x-api-key: <ANPR_API_KEY>" \
  -d '{"plate_number":"GT-1234-22","location":"Tetteh Quarshie","camera_id":"CAM-01","confidence":0.97}'
```

## Paystack
Put the secret key in `.env`. The citizen is redirected to Paystack, then back to `/payment_callback.php`, which confirms with Paystack and marks the fine PAID.
Optional webhook: `https://YOUR-HOST/api/payments/paystack/webhook`. Set `APP_URL` to your public URL so the callback works.

## Differences from the Node version
- Browser users authenticate with PHP sessions; the JSON endpoints that remain are the machine-facing ones (health, offences list, ANPR, Paystack webhook).
- The `GET /api/fines/check/:plate` lookup had no UI in the React app and was not ported.
- Still not implemented (same as before): real MTN MoMo API, real SMS, PDF receipts, rate limiting. Use HTTPS and set `COOKIE_SECURE=1` in production.

## Look and feel
Dark aurora theme in the three flag colours (red, gold, green) with the black star, floating glass cards and an original kente-inspired colour strip. It follows the device's light/dark setting.
**Coat of arms:** the app does not draw it. Put the official image at `public/assets/coat-of-arms.png` (or `.svg` / `.webp`) and it replaces the star in the logo everywhere. Check the usage rules for the state emblem before publishing.

## v3: the 14-day rule, camera review, contests, SMS

- **Pay or contest within 14 days.** Every fine gets a `due_date` 14 days out. After that it shows as OVERDUE (no late fee). The citizen can no longer contest it, and an officer can refer it to court.
- **Camera fines need an officer.** `/api/anpr/detect` now creates `REVIEW` fines (hidden from citizens). An officer approves (14-day clock starts, owner is texted) or rejects. A 6th offence in 24 months is a court referral that also waits for approval.
- **Contests.** Citizens use "Contest" on an unpaid fine with a reason. An officer either cancels the fine or upholds it (assumption: upholding gives a fresh 14 days to pay).
- **Dealer plates.** `DV-1234` / `DP-1234` are accepted and tagged DEALER. Only the format is recognised; no special fine rules are applied because the rule was not specified.
- **Plate lookup** on the Officer desk (`?plate=`): kind, owner status, 24-month count and fines.
- **SMS** via Africa's Talking (`AT_USERNAME`, `AT_API_KEY`, optional `AT_SENDER_ID`). Without keys, or in demo mode, messages are only written to `sms_log` (shown in the Admin overview).
- **Upgrading an existing MySQL database:** run `migrate_v2.sql` in phpMyAdmin. Fresh installs use `schema.sql`.

Not done: direct MTN MoMo API (Paystack covers MoMo), officer verification of plate ownership claims. MySQL queries and live SMS are untested here; only the SQLite demo was run end to end.

### Foreign plates
Plates that are not Ghana format (e.g. `TG-4521-AB`, `NG-ABC123DE`) are accepted only when explicitly marked foreign: the "Foreign plate" box on the Officer desk, or `"foreign": true` in the camera API call. They are stored as vehicle type `foreign`, tagged FOREIGN, and follow the same rules (24-month ladder, officer review of camera fines, contests, overdue). Foreign nationals can register their own account with an **ECOWAS card** (see below), after which fines on their plate are linked to them, shown on their dashboard and texted to them.

### Foreign sign-up with an ECOWAS card
On the sign-up page choose "Foreign (ECOWAS card)", then pick the issuing country, enter the card number, an international phone (`+22890123456`, which is also the login) and the plate (Ghana or foreign format). The card is stored as `CC-number` (e.g. `TG-A1234567`) with `id_type=ECOWAS_CARD` and `nationality`. Only the *format* is checked: there is no live verification of the card, same as the Ghana Card. The country list is `ECOWAS_COUNTRIES` in `lib/rules.php`; edit it if membership changes. Existing MySQL databases: re-run the `users` ALTER at the bottom of `migrate_v2.sql`. Demo login: `+22890123456` / `123456` (Kossi, Togo).
