# Putting the demo online (alwaysdata, free plan)

Only for showing the project. Every page needs a shared password, payments are simulated, and all data is invented.

## First time
1. Create an account at https://www.alwaysdata.com. The account name becomes the address: `ACCOUNT.alwaysdata.net`.
2. **Databases > MySQL**: add a database named `ACCOUNT_gfp` and give your user full rights. Note the host, user and password.
3. **Remote access > SSH**: edit your user and allow signing in with a password.
4. Open `https://ssh-ACCOUNT.alwaysdata.net` in the browser, sign in, and run:
   ```
   git clone https://github.com/qwekuel/ghanafinepay.git
   cd ghanafinepay
   cp .env.hosted.example .env
   chmod 600 .env
   nano .env
   ```
   Fill in every CHANGE line. Save with Ctrl+O, Enter, then Ctrl+X.
5. Load the sample data: `php seed.php`
6. **Web > Sites**: edit the site for `ACCOUNT.alwaysdata.net`. Type **PHP**, version 8.1 or newer, root directory `/ghanafinepay/public/`. Under SSL, redirect HTTP to HTTPS.
7. Open the address. It must ask for the site password. Then sign in with a sample account and `SEED_PASSWORD`.

## Update it after new code reaches `main`
```
cd ghanafinepay && git pull && php migrate.php
```

## Reset the sample data (erases everything)
```
cd ghanafinepay && php seed.php --fresh
```

## Problems
| Problem | Fix |
|---|---|
| "This demo is not set up yet" | The page names the `.env` settings to change |
| 500 error, or "could not connect" from `seed.php` | Check the five `DB_` lines against Databases > MySQL |
| Page without colours | Keep `APP_BASE=/` in `.env` |
| File list or 404 | The root directory must end in `/public/` |

Take the site down when the project has been marked.
