# Deploying Ecom Foundation

Push to `staging` or `production`, then in cPanel open **Git Version Control > Manage > Pull or Deploy**, click **Update from Remote** and then **Deploy HEAD Commit**. The checked-out branch decides which site is updated.

`deploy.sh` installs the PHP packages, backs up the code and database, turns on maintenance mode, updates the files, runs the migrations, clears caches and checks that the site answers 200. If a step fails after the site was touched, it puts the previous code back.

Hosting accounts also limit the number of files (inodes). Packages that did not change stay in place, so a normal update adds only a few files. When `composer.lock` changes, the new packages are there next to the old ones for a moment (about 57,000 files). The script checks this first and stops, without touching the site, when the account has no room.

It never changes `.env`, `storage`, existing uploads, `public/assets` or files git does not know. It deletes only files that git removed since the last deploy.

## One-time setup

Do this for staging first. For production, use `production` instead of `staging` and the live folder and URL.

1. **Site:** create the staging subdomain and a **separate, empty** database with its own user.
2. **Repository:** in cPanel > Git Version Control, clone `git@github.com:binaryhub360/ecomfoundation.git` into `repositories/ecom-staging`, outside the site folder. GitHub must have this cPanel account's public SSH key as a read-only deploy key. Then choose the `staging` branch under Manage.
3. **Environment:** create `.env` in the staging site folder. Start from the live one, then change `APP_URL`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. Remove the live mail, SMS and payment keys.
4. **Data:** import a database. Do not import live customer data without masking it.
5. **Files not in git:** copy these from the live site to the staging folder: `public/assets`, `public/uploads`, `public/download`, `public/favicon.ico` and `public/robots.txt`.
6. **Target settings:** in the cPanel Terminal:

   ```bash
   mkdir -p ~/.deploy && chmod 700 ~/.deploy
   cat > ~/.deploy/ecom-staging.conf <<'CONF'
   APP_DIR="$HOME/staging-ecom.menevatech.com"
   SITE_URL="https://staging-ecom.menevatech.com"
   # Commit the site files came from. Only used by the first deploy.
   FIRST_DEPLOY_FROM="a5240d68089d937824f814a59e585e0bb61474b7"
   CONF
   ```

   Leave `FIRST_DEPLOY_FROM` empty when the site folder starts empty. For production it must be `a5240d68089d937824f814a59e585e0bb61474b7`, the code that was live on 2026-12-23.
7. Deploy.

Without the `.conf` file the script stops, so a site cannot be deployed by accident. It also stops when staging points at the live folder or the live database.

## Optional settings in the .conf file

| Setting | Default | Meaning |
|---|---|---|
| `PHP_BIN` | `php` | PHP used on the command line |
| `COMPOSER_BIN` | `~/bin/composer` | Composer |
| `KEEP_BACKUPS` | `5` | Backups kept per site |
| `RUN_CORE_MIGRATIONS` | `no` | Also run `database/migrations` |

## Password-protecting staging

cPanel's Directory Privacy lines in `.htaccess` survive a deploy. The staging POS and store also need to reach each other, and the script needs to load the site, so add `Require ip <server IP>` below the `Require valid-user` line.

## When something goes wrong

- Logs: `~/.deploy/logs/`
- Backups: `~/backups/deploy/ecom-<branch>/<date>/` (`code.tar.gz`, `database.sql.gz`, `env`)
- The database is never restored automatically, because that would lose orders made since the backup.
- Deploy the store before the POS when both change.
