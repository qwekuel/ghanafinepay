# Putting the demo online

Only for showing the project. Every page needs a shared password, payments are simulated, and all data is invented.

## Railway (no bank card)

The site sets itself up: it connects to the database, creates the tables and loads the sample data.

1. Sign in at https://railway.com with GitHub.
2. New project > GitHub repo > this repository. The first start will show "not set up yet". That is expected.
3. In the same project: Create > Database > MySQL. Keep the service name `MySQL`.
4. Open the website service > Settings > Networking > Generate Domain. If it asks for a port, use the one in the deploy log, normally 8080.
5. Website service > Variables > Raw Editor. Paste everything from [.env.railway.example](.env.railway.example) and change the last three values:
   `SITE_PASSWORD` (10 characters or more), `SEED_PASSWORD` (10 or more, different) and `ANPR_API_KEY` (20 or more).
6. Deploy the changes, wait for the green status, and open the address. It must ask for the site password.

**"The database is not ready yet":** the site cannot reach MySQL. Check that the MySQL service is running and that the `DB_` variables show real values. The deploy log gives the reason, and says "Database ready." once it works.
**Using a fork:** open your fork on GitHub and choose Sync fork > Update branch to get new changes.

**Reset the sample data:** add the variable `RESET_DEMO` with the value `1`, deploy, then delete the variable and deploy again. This erases everything.
**Update:** Railway deploys again by itself when `main` changes.

## alwaysdata (may ask for a bank card)

### First time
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

### Update it after new code reaches `main`
```
cd ghanafinepay && git pull && php migrate.php
```

### Reset the sample data (erases everything)
```
cd ghanafinepay && php seed.php --fresh
```

### Problems
| Problem | Fix |
|---|---|
| "This demo is not set up yet" | The page names the `.env` settings to change |
| 500 error, or "could not connect" from `seed.php` | Check the five `DB_` lines against Databases > MySQL |
| Page without colours | Keep `APP_BASE=/` in `.env` |
| File list or 404 | The root directory must end in `/public/` |

Take the site down when the project has been marked.
