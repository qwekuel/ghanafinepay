# Running GhanaFinePay on XAMPP (Windows)

You need XAMPP with **Apache** and **MySQL** (PHP 8.1 or newer; any current XAMPP download works).

## 1. Put the project in htdocs
Unzip so the folder is `C:\xampp\htdocs\ghanafinepay` (you should see `public`, `lib`, `schema.sql` directly inside it).

## 2. Start the servers
Open the **XAMPP Control Panel** and click **Start** next to **Apache** and **MySQL** (both turn green).

## 3. Create the database (one click)
Open **http://localhost/ghanafinepay/public/setup.php**
- The page checks PHP for you. If a check shows a red cross, open `C:\xampp\php\php.ini`, remove the `;` in front of that extension line (for example `extension=pdo_mysql`, `extension=curl`) and restart Apache.
- Click **Create database and demo users**. It builds the `ghanafinepay` database and tables and adds demo users.
- If MySQL has a password (XAMPP's default is none for `root`), create the file `C:\xampp\htdocs\ghanafinepay\.env` containing `DB_PASSWORD=yourpassword`.

## 4. Use the app
Open **http://localhost/ghanafinepay/public/**
Demo logins (password `123456`): citizen **0242222222**, officer **0241111111**, admin **0240000000**.
Foreign nationals: **+22890123456** (Togo), **+2348031234567** (Nigeria), **+22670123456** (Burkina Faso). Already set up earlier? Import `migrate_v2.sql` only if your database predates ECOWAS sign-up, then run `C:\xampp\php\php.exe seed.php` in the project folder to add them.

Run it again from the beginning any time: in **phpMyAdmin** (http://localhost/phpmyadmin) drop the `ghanafinepay` database, delete `data\setup.lock`, and repeat step 3.

## 5. Settings in `.env` (optional)
Copy `.env.example` to `.env` and edit:
- `ANPR_API_KEY`: the secret your camera system sends in the `x-api-key` header. **Set your own value.** Without it the camera endpoint refuses every request.
- `PAYSTACK_SECRET_KEY`: your Paystack **test** key (`sk_test_...`) for real Paystack checkout.
- Leave `DEMO_MODE` unset (or `0`) to use real Paystack. Set `DEMO_MODE=1` to use the fake checkout page instead, with no key needed.
- `APP_URL`: only needed if the site is reached from other devices or over the internet, for example `https://your-site.example/ghanafinepay/public`. Paystack sends customers back to this address.

## Test the backend
**Health check:** http://localhost/ghanafinepay/public/api/health should show `GhanaFinePay API running`.

**Camera detection** (PowerShell or Command Prompt):
```
curl.exe -X POST http://localhost/ghanafinepay/public/api/anpr/detect -H "Content-Type: application/json" -H "x-api-key: YOUR_ANPR_API_KEY" -d "{\"plate_number\":\"GT-1234-22\",\"location\":\"Tetteh Quarshie\"}"
```
A correct key returns the new fine (`201`); a wrong key returns `401`.

## Try it on your phone (same Wi-Fi)
1. Find your PC's IP address: in Command Prompt run `ipconfig` and read **IPv4 Address** (like 192.168.1.20).
2. Allow Apache through Windows Firewall when Windows asks.
3. On the phone open `http://192.168.1.20/ghanafinepay/public/`.
Installing it as a phone app needs HTTPS, so that step only works once it is online with a certificate.

## If something goes wrong
| Problem | Fix |
|---|---|
| Apache will not start (port 80 busy) | Close Skype or other web servers, or change Apache's port in XAMPP, then use `http://localhost:8080/ghanafinepay/public/` |
| Setup says "Connection refused" | Start MySQL in the XAMPP Control Panel |
| Setup says "Access denied" | Put the correct MySQL password in `.env` as `DB_PASSWORD` |
| Page shows links that go to "Not found" | Add `APP_BASE=/ghanafinepay/public` to `.env` |
| Paystack says "SSL certificate problem" | In `php.ini` set `curl.cainfo="C:\xampp\php\extras\ssl\cacert.pem"` and restart Apache |
| Blank page | Open `C:\xampp\apache\logs\error.log` and read the last lines |

When you publish it for real: delete `public/setup.php`, use HTTPS, set `COOKIE_SECURE=1`, and change the demo passwords.

## Upgrading from the first version
If you already imported the old `schema.sql`, import `migrate_v2.sql` (phpMyAdmin → Import) instead of re-creating the database. It adds the new statuses, the dealer vehicle type, and the `contests` and `sms_log` tables. For SMS add `AT_USERNAME` and `AT_API_KEY` to `.env`.
