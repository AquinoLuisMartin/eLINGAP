<p align="center">
  <a href="https://laravel.com">
    <img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel logo">
  </a>
</p>

# eLINGAP: AN INTEGRATED WEB-BASED RECORDS MANAGEMENT AND AUTOMATED SMS NOTIFICATION SYSTEM FOR THE OFFICE OF THE SENIOR CITIZENS AFFAIRS

eLINGAP is a web-based staff portal for the Office of the Senior Citizens Affairs (OSCA) of Santa Maria, Bulacan. It brings senior citizen records, OSCA ID issuance, benefits and payouts, reporting, and SMS notifications into one workspace.

Staff sign in with their assigned employee IDs. Role-based permissions govern access to records and administrative actions, and audit logs record office activity.

## Contents

- [System modules](#system-modules)
- [Technology stack](#technology-stack)
- [Local setup](#local-setup)
- [Background services](#background-services)
- [SMS configuration](#sms-configuration)
- [Development checks](#development-checks)
- [Deployment](#deployment)
- [Project structure](#project-structure)

## System modules

| Module | Capabilities |
| --- | --- |
| Senior Masterlist | Maintains searchable senior citizen records, supporting documents, profile updates, transfers, and death declarations or corrections. |
| Registrations and OSCA IDs | Reviews applications and supporting documents, issues OSCA IDs, and prepares individual or batch prints with QR verification. |
| Benefits and payouts | Manages program assignments, benefit eligibility, recipient lists, payout schedules, claims, and payment reversals. |
| SMS Messaging | Supports individual messages, broadcasts, templates, payout notifications, birthday greetings, delivery history, and failed-message retries. |
| Reports | Provides demographic, beneficiary, payout, and staff activity reports with Excel, CSV, and PDF exports where available. |
| Administration | Manages staff accounts, password recovery, reference data, and office settings. |
| Public information | Publishes office information and program listings. |

## Technology stack

| Layer | Technology |
| --- | --- |
| Application | PHP 8.4 and Laravel 13 |
| User interface | Blade, Livewire 4, and Alpine.js 3 |
| Frontend assets | Tailwind CSS 4 and Vite 8 |
| Database | PostgreSQL |
| Documents and exports | Dompdf, PhpSpreadsheet, and QR code generation |
| Development tools | PHPUnit 12, Node.js test runner, and Laravel Pint |

## Local setup

### Prerequisites

- PHP 8.4.27 or a newer PHP 8.4 patch release, with Composer.
- The PHP extensions required by the project, including PDO PostgreSQL, GD, DOM, and ZIP. Run `composer check-platform-reqs` after installing dependencies.
- A PostgreSQL database for local development.
- Node.js `^20.19.0` or `>=22.12.0`, with npm.

Use the same PHP version for the web server, command line, and queue worker.

### 1. Install dependencies

From the repository root, run the following commands.

```bash
composer install
npm ci
```

### 2. Configure the environment

Copy `.env.example` to `.env` and generate the application key.

```bash
cp .env.example .env
php artisan key:generate
```

On Windows PowerShell, use `Copy-Item .env.example .env` for the copy step. Set `APP_URL` and the `DB_*` values for your local PostgreSQL database in `.env`. Store credentials outside version control.

### 3. Initialize the database and administrator

For a fresh installation, run the migrations and seed the reference data. Then follow the interactive prompts to create the first administrator using an assigned employee ID.

```bash
php artisan migrate
php artisan db:seed
php artisan app:create-admin
```

The default seeders populate roles, office locations, barangays, benefit programs, and program SMS templates. For an existing installation migrating from username-based sign-in, review the employee ID migration procedure before applying schema changes.

### 4. Start the application

```bash
npm run build
php artisan serve
```

Open [localhost:8000](http://localhost:8000) and sign in with the administrator's employee ID and password. For frontend development, run `npm run dev` in another terminal or use `composer dev`.

## Background services

Run the queue worker and scheduler in separate terminals.

| Service | Local command | Purpose |
| --- | --- | --- |
| Queue worker | `php artisan queue:work database-atomic --queue=default --timeout=60` | Processes SMS delivery and benefit recipient preparation. |
| Scheduler | `php artisan schedule:work` | Synchronizes automatic program assignments and centenarian milestones daily, expires password recovery requests, and prunes operational logs. |

The `database-atomic` connection keeps SMS records and queue jobs in the same PostgreSQL transaction. Use a supervised worker in production. An open staff payout draft can also advance recipient preparation while queue jobs are waiting.

## SMS configuration

SMS delivery requires a compatible gateway and a running queue worker for queued messages.

| Environment variable | Purpose |
| --- | --- |
| `SMS_GATEWAY_URL` | Gateway base URL |
| `SMS_GATEWAY_TOKEN` | Gateway authentication token |
| `SMS_GATEWAY_TIMEOUT` | Request timeout in seconds. Defaults to 10. |

The driver sends an authenticated `POST /messages` request with `to` and `message` fields and an `Idempotency-Key` header. When the gateway returns a message ID in `id`, eLINGAP records it. A **Sent** status reflects gateway acceptance. Handset delivery confirmation depends on the provider.

## Development checks

Create the dedicated PostgreSQL test database `db_elingap_testing`, as configured in `phpunit.xml`, before running database-backed tests. The test suite can reset its database tables.

```bash
composer test
node --test tests/Js/*.test.js
vendor/bin/pint --test
npm run build
```

Run a focused test with `php artisan test --filter=RegistryFiltersTest`. On Windows PowerShell, use `vendor\bin\pint.bat --test` for the formatter and `npm.cmd` if script execution blocks `npm`.

## Deployment

The deployment profile covers HTTPS, PHP-FPM, worker supervision, scheduling, and persistent storage. [Hostinger deployment profile](deploy/hostinger/deployment-profile.md)

Run the deployment checks on the target host before a release.

```bash
php artisan app:check-deployment
php artisan app:check-deployment --database
```

Keep uploaded documents private, verify backups, and restart supervised queue workers after a release.

## Project structure

| Directory | Purpose |
| --- | --- |
| `app/Http/`, `app/Livewire/` | Request handling and interactive workflows |
| `app/Models/`, `app/Policies/`, `app/Services/` | Data models, authorization, and application logic |
| `app/Jobs/`, `app/Console/Commands/` | Background jobs and operational commands |
| `database/` | Migrations, seeders, and factories |
| `resources/` | Blade templates, stylesheets, and JavaScript |
| `routes/` | Application routes and scheduled tasks |
| `tests/` | Feature, unit, and JavaScript tests |
| `deploy/` | Deployment configuration and environment profiles |

## Contributing

Follow the existing conventions, keep changes focused, and include the checks you ran when submitting a pull request. Keep personal information, production records, and credentials out of contributions. Report security issues privately to the project maintainers.

## License

The project declares MIT in [composer.json](composer.json).
