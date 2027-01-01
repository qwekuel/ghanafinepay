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

## Two rules the system enforces
1. **No reported Mobile Money payment becomes PAID without matching evidence.** The payer enters the transaction ID. An officer can verify it only when ID, amount, network and number match an unused line on the provider statement, which officers cannot edit.
2. **No camera event becomes a fine without a person.** Repeats at one location within 10 minutes (`ANPR_REPEAT_MINUTES`) are ignored. The amount, offence number and ticket are set on approval, so unreviewed detections never raise a penalty.

## Features
- Fines with 10-digit ticket numbers, 14 days to pay or contest, one contest per fine, court referral
- Paystack (test) and matched MoMo payments, printable receipts, refund list kept out of revenue
- Guest check and payment by ticket and plate (`ticket.php`), simulated USSD menu (`ussd.php`)
- When a plate changes owner, earlier fines and receipts stay with the previous owner
- Foreign (ECOWAS card) sign-up, audit log, installable web app
- CSRF tokens, bcrypt, prepared statements, Content-Security-Policy, rate limits on the camera, USSD and ticket lookups

## Demonstration (after `php seed.php --fresh`)
1. Officer desk: three reported payments. One matches; one shows a smaller amount received; one is not on the statement. Only the first can be verified.
2. Citizen: Manual MoMo, open the simulated phone, send, enter the transaction ID. Officer verifies. Print the receipt.
3. Send the same camera event twice (below): the second answer says `"duplicate": true`.
4. Start two Paystack payments for one fine in two tabs and approve both: the second goes to Admin > Payments > To refund.
5. USSD demo: check a ticket, then report a payment.

## Camera endpoint
```bash
curl -X POST http://localhost:8080/api/anpr/detect -H "Content-Type: application/json" -H "x-api-key: local-camera-key" \
  -d '{"plate_number":"GT-1234-22","location":"Test road","camera_id":"CAM-01","confidence":0.94}'
```

## Put it online
See [HOSTING.md](HOSTING.md). Never host it with the local `.env`.

## USSD
`ussd.php` simulates a phone. `POST /api/ussd?key=<USSD_KEY>` answers in Africa's Talking's format, but has not been tested against their gateway. `*713*45#` is only an example code.

## Account security
- Phone confirmed by one-time code; password reset the same way. In the pilot the code is shown on screen (`PILOT_SHOW_CODES=1`), but never for staff. Officers get a temporary password from the admin.
- 5 wrong passwords lock an account for 15 minutes. Sessions end after 30 idle minutes and on password change.
- Staff can turn on two-step sign-in (authenticator app); `REQUIRE_STAFF_2FA=1` makes it compulsory. Lost phone: `php reset-2fa.php <phone>`.
- A plate is linked to an account only after an officer approves the request.

## Known limits
- On-screen codes let anyone who knows a citizen's phone number reset that password. Use `PILOT_SHOW_CODES=1` only on your own computer.
- The provider statement is simulated or pasted in by an admin; there is no live link to a network.
- Evidence images are links sent by the camera system, not stored here. Two-step secrets are stored unencrypted.
- Officer approval of plates relies on the officer checking ownership; there is no vehicle registry link.
- The offence list has 24 entries and must be checked against L.I. 2519. A fine referred to court cannot be closed in the system.
- An admin who forgets their password needs someone with server access.
