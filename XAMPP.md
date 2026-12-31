# Running the pilot on XAMPP (Windows)

You need XAMPP with PHP **8.1 or newer**.

1. Put the project in `C:\xampp\htdocs\ghanafinepay` (it should directly contain `public`, `lib` and `migrations`).
2. In the XAMPP Control Panel, start **Apache** and **MySQL**.
3. Copy `.env.example` to `.env`. Keep `DEMO_MODE=1` for simulated payments.
4. New database: open http://localhost/ghanafinepay/public/setup.php and click the button.
5. Sign in at http://localhost/ghanafinepay/public/ (password `123456`: citizen 0242222222, officer 0241111111, admin 0240000000).

## After pulling new code
```
cd C:\xampp\htdocs\ghanafinepay
C:\xampp\php\php.exe migrate.php
```

## Reset the test data before a presentation (erases everything)
```
C:\xampp\php\php.exe seed.php --fresh
```

## Problems
| Problem | Fix |
|---|---|
| Apache or MySQL stops at once | Another program holds port 80, 443 or 3306. Run `netstat -ano` to find it |
| "Access denied" for the database | Put your MySQL password in `.env` as `DB_PASSWORD` |
| Links lead to "Not found" | Add `APP_BASE=/ghanafinepay/public` to `.env` |
| Paystack "SSL certificate problem" | In `php.ini` set `curl.cainfo="C:\xampp\php\extras\ssl\cacert.pem"` |
