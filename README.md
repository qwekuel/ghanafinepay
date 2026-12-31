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

## Known limits
Plate ownership and phone numbers are not verified, there is no login lockout or password reset, and camera images are not displayed.
These are phases 2 and 3 of the build plan.
