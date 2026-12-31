# GhanaFinePay (academic pilot)

A final year project: a traffic fine system with citizen, officer and admin roles, written in plain PHP with MariaDB/MySQL.

**This is a pilot, not an official service.** It is not affiliated with the Ghana Police Service. Use invented data only.
Payments are simulated or use Paystack **test** keys; live keys are refused. SMS is only logged, or sent to Africa's Talking's sandbox.

## Run on XAMPP (Windows)
See `XAMPP.md`.

## Run with Docker
```bash
docker compose up -d --wait
docker compose exec app php seed.php     # invented test data
```
Open http://localhost:8080.

## Test accounts (password `123456`)
| Role | Phone |
|---|---|
| Citizen | 0242222222 |
| Officer | 0241111111 |
| Admin | 0240000000 |

## Database
- `php migrate.php` applies new files in `migrations/` and keeps your data.
- `php seed.php` adds test data to an empty database. `php seed.php --fresh` **erases everything** and reloads it.
- Never edit a migration that has been applied. Add `003_description.sql`.

## Tests
Every push runs syntax checks, static analysis, the tests (PHP 8.2 and 8.3, MariaDB) and a Docker start-up check.
To run locally with [Composer](https://getcomposer.org): `composer install`, then `composer test`.
The tests erase the database `ghanafinepay_test`.

## Features
- Sessions, CSRF tokens, bcrypt, prepared statements
- Officer-issued fines and camera detections reviewed by an officer
- 14 days to pay or contest, one contest per fine, court referral
- Paystack (test) and officer-verified manual MoMo payments, receipts
- Foreign (ECOWAS card) sign-up, audit log, installable web app

## Camera endpoint
```bash
curl -X POST http://localhost:8080/api/anpr/detect -H "Content-Type: application/json" -H "x-api-key: local-camera-key" \
  -d '{"plate_number":"GT-1234-22","location":"Test road"}'
```

## Account security
- Phone confirmed by one-time code; password reset the same way. In the pilot the code is shown on screen (`PILOT_SHOW_CODES=1`).
- 5 wrong passwords lock an account for 15 minutes. Sessions end after 30 idle minutes and on password change.
- Staff can turn on two-step sign-in (authenticator app); `REQUIRE_STAFF_2FA=1` makes it compulsory. Lost phone: `php reset-2fa.php <phone>`.
- A plate is linked to an account only after an officer approves the request.

## Known limits
Camera images are not displayed yet (phase 3). Two-step secrets are stored unencrypted. Officer approval relies on the officer
checking ownership; there is no vehicle registry link.
