# GhanaFinePay: full demo (about 10 minutes)

## Start it (no MySQL, no Paystack key needed)
```bash
./run_demo.sh            # needs only PHP 8.1+ with pdo_sqlite. Opens on http://localhost:8000
```
It builds a fresh SQLite database with sample data and turns on **demo mode**, where "Pay with Paystack" opens a local fake checkout page instead of the real Paystack (no money moves). Run it again any time to reset the data. Use `PORT=9000 ./run_demo.sh` for another port.

Logins (password `123456`): citizen **0242222222** (Prince), citizen 0242222223 (Efua), officer **0241111111**, admin **0240000000**. The login page has a "Fill demo login" button.

## Script
**1. Citizen pays by Paystack** (screens `03` to `05`)
- Log in as Citizen 0242222222. Two unpaid fines (GH¢500 due) and one paid fine are shown.
- Click **Pay with Paystack** on SPEEDING. The demo checkout opens. Click **Approve on phone**.
- The callback page confirms the payment (the app re-verifies it server side, never trusting the browser). The fine is now PAID with a receipt.

**2. Citizen pays by manual MoMo** (screens `06` to `08`)
- On the other unpaid fine click **Manual MoMo**, enter 0241234567, pick MTN, **Approve**. The fine becomes PENDING: "Awaiting officer verification".
- Open **View receipt** on a paid fine to see the receipt.

**3. Officer** (screens `09` to `12`)
- Log out, log in as Officer. "Payments to verify" now lists the manual MoMo payment (Paystack payments never appear here; they settle automatically).
- Click **Verify**: the payment and fine become PAID and an audit log row is written.
- Issue a fine: plate `GT-1234-22`, offence SPEEDING, amount `999` shows the legal range error (GH¢120-300). Use `150` and it is issued, with offence #n counted over the last 24 months.

**4. ANPR camera** (JSON API)
```bash
curl -X POST http://localhost:8000/api/anpr/detect -H "Content-Type: application/json" -H "x-api-key: demo-key" \
  -d '{"plate_number":"GT-1234-22","location":"Tetteh Quarshie","camera_id":"CAM-01","confidence":0.97}'
```
- Plate `AS-9012-23` already has 5 camera fines (120/120/120/180/240) and one court referral, so a new detection returns "Court referral".
- A brand new plate gets GH¢120 and an unowned vehicle record, which is claimed automatically when its owner signs up.

**5. Admin** (screen `13`)
- Log in as Admin: revenue, verified payments, court cases, hotspots, repeat offenders (3+) and fines by offence. Refresh after steps 1 to 4 to watch the numbers move.

**6. Sign up and phone view**
- `/signup.php` registers a citizen and links a plate (try `GT-9999-24`). Resize the browser or open on a phone: the layout is responsive and the app is installable (PWA).

## Screenshots
`docs/screenshots/` has the whole walkthrough captured from this build (login to admin, plus a mobile view).

## New in the demo data
Officer (0241111111): 3 camera detections to review (one on dealer plate DV-2045-24, one on a foreign plate), 2 contests to decide (Efua and Awa), and overdue fines to refer to court. Citizen Prince (0242222222) can try "Contest". Admin (0240000000) shows the operations queue and SMS outbox.

## Admin: contests, officers, court cases
Log in as Admin (0240000000). The tabs at the top are Overview, Contests, Officer management and Court cases. Contests shows every contest and its outcome. "Add officer" creates an officer login, and Disable blocks it. Court cases lists referred fines, with a button to refer overdue ones.

## Foreign nationals
On the login page keep the role on Citizen and click a country next to "Foreign national" (password `123456`).

| Person | Login | Plate | What to show |
|---|---|---|---|
| Kossi Agbeko (Togo) | +22890123456 | TG-4521-AB | Pay the unpaid fine by Paystack; open the receipt on the paid one |
| Chinedu Okafor (Nigeria) | +2348031234567 | ABC-482-KJ | A MoMo payment is pending: log in as Officer and verify it |
| Awa Ouedraogo (Burkina Faso) | +22670123456 | GW-2210-23 (Ghana plate) | A contested fine: the Officer cancels or upholds it |

**Unregistered foreign plate:** the Officer has a camera detection for `1234-AB-01`. Approve it, then sign up with "Foreign (ECOWAS card)", choose Côte d'Ivoire and enter that plate: the fine appears on the new account.

Manual MoMo takes a 10-digit Ghana MoMo number, so a foreign visitor needs one for that option. All people and card numbers are made up.
