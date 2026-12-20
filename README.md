# StockFlow

**Multi-warehouse inventory management · Portfolio project**

StockFlow is a Laravel application for a single company operating multiple warehouses. It focuses on reliable stock operations, warehouse-scoped authorization, exact quantities and traceable inventory corrections.

[Local setup](#local-development) · [Interactive demo](docs/demo-walkthrough.md) · [Architecture](docs/architecture.md) · [Testing](docs/testing-strategy.md)

[![CI](https://github.com/mario-lasic/stockflow/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/mario-lasic/stockflow/actions/workflows/tests.yml)

## Application preview

### Inventory overview

![StockFlow inventory overview](docs/screenshots/inventory.png)

<details>
<summary>Explore the product catalog, receipt and reversal screens</summary>

### Product catalog

![StockFlow product catalog](docs/screenshots/catalog.png)

### Stock receipt

![StockFlow receipt detail](docs/screenshots/receipt.png)

### Issue reversal

![StockFlow issue reversal detail](docs/screenshots/issue-reversal.png)

</details>

## Features

- **Identity and access:** administrator-provisioned accounts, email verification, role management, account deactivation and session revocation.
- **Warehouses:** directory, warehouse assignments and resource-level access controls.
- **Catalog:** products, unique normalized SKUs, categories, units of measurement, suppliers and lifecycle management.
- **Inventory:** warehouse balances, scoped totals, search, pagination and configurable minimum-stock alerts.
- **Receipts and issues:** multi-line drafts, reviewed versions, atomic posting, and insufficient-stock protection.
- **Reversals:** authorized full-document compensation with a required reason and linked original and compensating movements.
- **Historical evidence:** read-only posted document details, product and warehouse snapshots, actor and timestamp information, and ledger reconciliation tests.

## Role capabilities

| Capability | Administrator | Manager | Operator |
|---|---|---|---|
| Warehouse access | All warehouses | Assigned warehouses | Assigned warehouses |
| Manage users and warehouse assignments | Yes | No | No |
| Create/edit products and suppliers | Yes | Yes | No |
| Manage categories and catalog lifecycle | Yes | No | No |
| View inventory and documents | All | Assigned | Assigned |
| Configure stock minimums | All | Assigned | No |
| Create and post receipts/issues | All | Assigned | Assigned |
| Edit/delete drafts | All | Assigned | Own drafts in assigned warehouses |
| Reverse posted documents | All | Assigned | No |

Account eligibility, warehouse membership, document state and relevant lifecycle constraints are enforced server-side.

## Technology

| Layer | Technology |
|---|---|
| Backend | PHP 8.5, Laravel 13 |
| Frontend | Livewire 4, Blade, Flux, Tailwind CSS 4 |
| Database | PostgreSQL 19 |
| Assets | Node.js 26, Vite Plus |
| Verification | PHPUnit, Laravel Pint, Larastan (level 7), GitHub Actions |

## Engineering highlights

- **Exact arithmetic:** bounded quantities stored as PostgreSQL `NUMERIC(15,3)`; integer thousandths in the quantity value object; no floating-point balance calculations.
- **Consistent writes:** stock posting and reversal run atomically with a shared PostgreSQL transaction-level advisory lock and document/balance row locks. This deliberately favors correctness and simplicity over maximum write throughput.
- **Optimistic versioning:** reviewed document versions prevent lost draft changes and stale posting/reversal requests.
- **Historical integrity:** signed stock movements and compensating records retain original evidence; database constraints and application write paths protect invariants.
- **Test isolation:** the test harness verifies the actual PostgreSQL database and login identity before destructive refresh operations.
- **Real concurrency tests:** separate PostgreSQL connections exercise conflicting stock writes and catalog/access changes. A cross-workflow regression compares every persisted balance with its exact signed movement sum.

## Local development

The project is developed on Windows 11 with Laravel Herd. The documented and CI-verified toolchain is PHP 8.5, Composer 2, PostgreSQL 19, Node.js 26 and npm.

### 1. Clone and configure

```powershell
git clone https://github.com/mario-lasic/stockflow.git
cd stockflow
composer install
Copy-Item .env.example .env
```

Create a dedicated development database and restricted PostgreSQL login. If they do not already exist, use an administrative PostgreSQL session (`psql -U postgres -d postgres`), then execute:

```sql
CREATE ROLE stockflow_dev LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE;
\password stockflow_dev
CREATE DATABASE stockflow_dev OWNER stockflow_dev;
```

The `\password` command is specific to psql and prompts for a password. Enter that password in your local `.env`; keep the file private.

```dotenv
APP_ENV=local
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=stockflow_dev
DB_USERNAME=stockflow_dev
DB_PASSWORD=
MAIL_MAILER=log
```

Set `APP_URL` to the actual local application URL. The example uses `http://stockflow.test`.

### 2. Initialize the application

```powershell
php artisan key:generate
php artisan config:clear
php artisan migrate
npm ci
npm run build
```

Open the Herd site or use `php artisan serve` and visit the URL shown in the terminal.

### 3. Choose demo data or a clean application

**Portfolio demonstration:** from an empty, migrated local development database, run:

```powershell
php artisan stockflow:demo
```

Choose a local demo-only password at the hidden prompt. The command creates fictional, verified accounts:

| Role | Email |
|---|---|
| Administrator | `admin@stockflow.example` |
| Manager | `manager@stockflow.example` |
| Operator | `operator@stockflow.example` |

All three use the password you entered. No default demo password is committed. The Manager and Operator are assigned to `WH-A`; the Administrator can also see `WH-B`.

The command creates opening stock through receipt posting, not direct balance insertion, and refuses to seed nonempty domain tables or an unexpected database identity. It is not a production account-provisioning tool.

See the [interactive walkthrough](docs/demo-walkthrough.md) for a complete receive/issue/reversal scenario, expected quantities and demo reset instructions.

**Clean application:** instead of importing the demo, run `php artisan stockflow:bootstrap-admin` to provision the initial administrator. Public registration is disabled. Local mail is written to application logs by default. Never publish activation or reset links from those logs.

### 4. Run automated tests

Create a separate database and login from an administrative PostgreSQL session:

```sql
CREATE ROLE stockflow_test LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE;
\password stockflow_test
CREATE DATABASE stockflow_test OWNER stockflow_test;
```

```powershell
Copy-Item .env.testing.example .env.testing
```

Set the testing database password in `.env.testing` and keep its database/login names unchanged. Then run:

```powershell
php artisan key:generate --env=testing
composer ci:check
npm run build
```

`composer ci:check` clears the cached configuration, checks formatting, runs static analysis and executes the suite. Tests refresh the isolated testing database; never configure them against the development database.

For a focused demo regression:

```powershell
php artisan test --filter=PortfolioDemoTest
php artisan test --filter=PortfolioStockWorkflowTest
```

## Scope and limitations

This portfolio milestone demonstrates the first four chapters of the StockFlow roadmap. It is not a claim that the full original product is complete or production-certified.

Stock transfers, physical stock adjustments, expanded movement reporting, accounting/valuation, multi-tenancy and external integrations are outside this release's scope. Operational database access must remain restricted: application-level immutability guards do not protect against privileged arbitrary SQL. Production deployment, monitoring, backups and recovery are separate operational responsibilities.

## Documentation

- [Demo walkthrough](docs/demo-walkthrough.md)
- [Architecture and data model](docs/architecture.md)
- [Testing strategy](docs/testing-strategy.md)
- [Changelog](CHANGELOG.md)

## Author

**Mario Lasić** · [GitHub](https://github.com/mario-lasic)
