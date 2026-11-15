# LUVZY backend and administration

Existing Laravel 12 application with a separate Inertia React administration area. Prototype flows remain client-only until their public API and provider contracts are approved.

## Requirements

- PHP 8.4 and Composer
- Node.js and npm
- Configured MySQL database for local use

Use the existing local `.env`; never replace it with an example file. The current local connection points to `luvzy_db`.

## Local setup

```bash
composer install
npm install
php artisan migrate
php artisan db:seed --class=AdminAccessSeeder
npm run dev
```

Create the first administrator interactively. The command prompts for a unique email and a confirmed password of at least 14 characters; it does not create default credentials.

```bash
php artisan admin:create
```

Open `/admin/login`. Configure a real mail transport before using password reset. In production, run migrations through the reviewed deployment process, seed access templates, and provision the first administrator through an authorized operator.

To populate the admin panel with synthetic records for local workflow testing, run this explicit seeder after migrations. It creates up to 51 records in each supported data module and is blocked outside `local` and `testing` environments. It does not create administrator accounts or run from the default `db:seed` command.

```bash
php artisan db:seed --class=AdminDemoDataSeeder
```

## Current admin slices

- Separate admin session guard, throttled login, password reset, configurable role/permission templates, audit records, and responsive violet Inertia shell.
- Database-backed dashboard registration counts/trends plus permission-scoped moderation, story, wallet, and withdrawal summaries. Wallet assets remain separate; withdrawal approvals are not represented as payouts.
- User list/detail with filter allowlists, status-history actions, permission-gated profile/contact fields, and field-level profile coverage analytics (no inferred completion score).
- User report queue with reasoned transitions. Report identity and evidence are excluded from normal GET responses; separate purpose-required access is permission checked and audited.
- Story metadata list/detail, expiry/status analytics, reasoned removal, and story report queue/review; story content/media and report evidence are not exposed.
- Audited, permission-checked user CSV export with PII minimization, formula escaping, and a 5,000-row cap.
- Scoped audit log browser; finance managers are limited to finance events.
- Administrator role review/assignment with privilege-boundary and last-Super-Admin protections.
- Coin package configuration using integer paise and prospective-only price changes.
- Wallet account/ledger views, reasoned idempotent adjustments, immutable entries, and read-only reconciliation.
- Withdrawal request review records with audited approval/rejection decisions; no payout execution.
- In-app notification copy drafts with reasoned edits and audit fingerprints; no recipient segmentation, scheduling, or delivery.
- Administrator role permission editor with reason/audit and protected recovery permissions.

These slices are not a complete production launch. See [implementation progress](docs/IMPLEMENTATION_PROGRESS.md), [module status](ADMIN_MODULES.md), and [pending business decisions](docs/ai/decisions.md).

## Verification

```bash
php artisan route:list
php artisan migrate:status
php artisan test
vendor/bin/pint --test
npx tsc --noEmit
npm run build
```

Laravel tests use the isolated SQLite in-memory connection configured by `phpunit.xml`. Never run destructive test database resets against the configured development database. Additive migrations are reviewed with `php artisan migrate --pretend --path=...` before application.

## Architecture and policy

See [architecture](ARCHITECTURE.md), [database design](DATABASE_DESIGN.md), [security](SECURITY.md), [testing](TESTING.md), [RBAC draft](docs/RBAC_MATRIX.md), [analytics definitions](docs/ANALYTICS_DEFINITIONS.md), and [API integration plan](docs/API_INTEGRATION_PLAN.md). The Zaria project was inspected as a read-only reference and is not a dependency or source of LUVZY data/branding.
