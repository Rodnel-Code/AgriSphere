# Deploy AgriSphere on Vercel

The repository uses the [Vercel Container preset](https://vercel.com/changelog/deploy-a-container-from-a-plain-dockerfile) with [FrankenPHP](https://vercel.com/kb/guide/deploy-php-on-vercel-with-docker). Vercel builds the root Dockerfile. Caddy serves the app from /app/public. PHP handles /index.php and the protected maintenance route. Static files stay under /assets. XAMPP still uses public/index.php directly.

## 1. Prepare MongoDB

Use a MongoDB Atlas cluster or another reachable replica set that supports transactions. Choose a Vercel function region close to the cluster. Configure the [Atlas network access list](https://www.mongodb.com/docs/atlas/security/ip-access-list/) for your deployment's outbound addresses. Your laptop's IP only covers local access. [Vercel Static IPs](https://vercel.com/docs/networking/static-ips) are a paid option on Pro and Enterprise. If your plan lacks stable egress, arrange a supported network path before using production data.

Run the following from the project root with the intended database name and URI configured in your shell. The local XAMPP URI file also works for local CLI commands. The container cannot read files from your PC.

- **Existing AgriSphere database**. Run `php bin/check.php` and confirm zero missing collections. Keep the same database name and recovery key. Skip initialization. A deployment does not copy local MongoDB records into Atlas.
- **New empty database**. Use `php bin/migrate.php` once with setup privileges. Run `php bin/check.php` again. Set AIES_ADMIN_EMAIL and AIES_ADMIN_PASSWORD in the local shell, run `php bin/admin.php` once, then unset both. Use a unique passphrase of at least 15 characters. Keep these bootstrap values out of Vercel.

Use a runtime database account limited to the application database. See the [installation instructions](../README.md#installation) for permissions. Use a separate database and key for previews.

## 2. Import the GitHub repository

Commit and push the reviewed project files, including public/assets/images/image.png, composer.lock, the deployment files and all templates. Check that local secrets are excluded. In Vercel, select **Add New > Project**, import the repository and leave the root at the repository root. Use **Container** and leave build, install and output overrides unset. For an existing project, change the framework preset to Container.

## 3. Set environment variables before deploying

Enter these in Vercel project settings for Production. The .env.example file lists the names only. The application reads process environment variables directly.

| Name | Value |
| --- | --- |
| AIES_MONGODB_URI | Atlas driver URI with database credentials and any special characters in the credentials URL-encoded |
| AIES_DB | Existing database name, default agrisphere |
| AIES_KEY | Existing recovery key, or a permanent random value for a new database |
| CRON_SECRET | Independent random value for Vercel maintenance requests |
| AIES_GMAIL_USER | Optional Gmail sender address |
| AIES_GMAIL_APP_PASSWORD | Optional app password for that sender |
| AIES_LOGIN_URL | Optional final HTTPS home URL for account emails |

For a new secret, run `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"` locally. Generate each value separately and store it privately. Keep the recovery key stable. Changing it invalidates existing recovery code verifications.

The container sets AIES_SECURE=1 and AIES_SAMPLE_DATA=0. Existing records are preserved. Only set AIES_SAMPLE_DATA=1 on a dedicated demonstration database if you want the app to populate sample records. XAMPP keeps its previous defaults. Redeploy after changing settings.

## 4. Verify the release

1. Click **Deploy**. Check the build log for "Runtime requirements satisfied." The GitHub Actions workflow **Check AgriSphere container** also builds and checks the image on pull requests or manual dispatch without production credentials.
2. Open the project URL and confirm the login form and illustration load. Open /index.php?r=options to confirm that the PHP service can read branch and role data. A working login page alone does not confirm database access.
3. Sign in, refresh, check the dashboard and inventory, then sign out. Verify email delivery with a designated test account if enabled.
4. Check the [Vercel cron logs](https://vercel.com/docs/cron-jobs/manage-cron-jobs) after the first scheduled run. The daily target is 17:00 UTC, or 01:00 Singapore time the following day. The endpoint rejects requests without a matching CRON_SECRET. Avoid running a second daily scheduler against the same database.

## Local container check

With Docker running, build using `docker build -t agrisphere-check .`. Start it with `docker run --rm -p 127.0.0.1:8080:80 agrisphere-check`. In a second terminal run `node tests/vercel-smoke.mjs`. This check uses no database or mail credentials.
