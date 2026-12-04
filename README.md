# Laravel API

Backend for the print-lab platform: `/api/v1/user` (customer app), `/api/v1/admin` (admin app and staff mobile app), public `/api/*` routes, the workshop machine (`/api/workshop/*`) and the accountant sync. Read `CLAUDE.md` and `../AGENTS.md` first.

## Deploy

```bash
composer install --no-dev -o
php artisan migrate --path=database/migrations
php artisan optimize:clear
php artisan queue:restart   # every deploy: workers keep the old classes
```

Never run `migrate:fresh`, `migrate:refresh`, `db:wipe` or the test suite on a server (see `.claude/skills/dev-workflow/SKILL.md`).

## Workers

```bash
php artisan queue:work --timeout=120
php artisan schedule:work   # or cron `schedule:run` every minute
```

## Tests

```bash
php artisan test --compact   # sqlite :memory:, never against a real database
```

Order statuses and their transitions live in `App\Models\Order` and the `order-flow` skill.
