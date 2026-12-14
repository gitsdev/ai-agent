# Guild AI Lead Intelligence

B2B lead discovery, enrichment, AI qualification and outreach for Guild IT Solutions.
Laravel 12 · Livewire 3 (Volt) · Tailwind · MySQL 8 · designed for Bluehost shared hosting.

- Requirements: [`requirement.txt`](requirement.txt)
- Implementation plan: [`PLAN.md`](PLAN.md)

## Local setup (Windows / XAMPP)

```bash
# PHP 8.2+ with zip and intl enabled in C:\xampp\php\php.ini
php C:/xampp/php/composer.phar install
npm install && npm run build          # Node is needed locally only, never on Bluehost
cp .env.example .env && php artisan key:generate
# create databases guild_leads and guild_leads_test (utf8mb4)
php artisan migrate --seed            # creates roles + an admin (ADMIN_EMAIL / ADMIN_PASSWORD in .env)
php artisan guild:env-check           # verify the environment
php artisan test
```

App URL under XAMPP: `http://localhost/AI-Lead-generation/public`

## Roles
| Role | Can |
|---|---|
| admin | everything, including users, settings, sources, AI budget and the audit log |
| manager | lists, discovery, review, export, campaigns and campaign approval |
| researcher | lists, discovery, review, draft campaigns |

Public sign-up is disabled (`GUILD_ALLOW_REGISTRATION=false`); admins create users.

## Bluehost checks
Run `php artisan guild:env-check` over SSH on the server before the first deploy. It reports the PHP version, required
extensions, disabled process functions (which decide the cron strategy), the database version, writable paths and drivers.
