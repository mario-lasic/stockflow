# StockFlow

**Multi-Warehouse Inventory Management System**

StockFlow is a web-based inventory management application designed for small and medium-sized businesses operating multiple warehouses.

The project focuses on reliable inventory operations, transactional consistency, data integrity, secure authorization, and maintainable software architecture.

## Project Status

**In active development — targeting v1.0.0**

The development environment, isolated testing infrastructure, and continuous integration pipeline have been established. Inventory management features are under development.

## Technology Stack

| Technology | Purpose |
|---|---|
| PHP 8.5 | Backend programming language |
| Laravel 13 | Application framework |
| Livewire 4 | Reactive user interfaces |
| Blade | Server-side templates |
| Tailwind CSS 4 | User interface styling |
| PostgreSQL 19 | Relational database |
| Vite Plus | Frontend asset pipeline |
| Node.js 26 | Frontend tooling |
| PHPUnit | Automated testing |
| Laravel Pint | Code formatting |
| Larastan | Static analysis |
| GitHub Actions | Continuous integration |

## Planned Features

The initial release will include the following modules:

- Identity and Access Management
- Product Catalog
- Warehouse Management
- Supplier Management
- Inventory Management
- Stock Receipts
- Stock Issues
- Stock Transfers
- Stock Adjustments
- Stock Movement History
- Dashboard and Reporting

StockFlow is designed for a single company operating multiple warehouses. Multi-tenancy, accounting, financial inventory valuation, and e-commerce integrations are outside the initial release scope.

## Architecture

StockFlow follows a modular monolith architecture built on Laravel.

The application is designed around the following principles:

- Clear separation of business logic and presentation concerns.
- Explicit business rules and domain constraints.
- Database-level integrity and transactional consistency.
- Resource-level and warehouse-level authorization.
- Automated verification of critical business operations.
- Maintainable and understandable application code.

## Inventory Design

The planned inventory model combines current inventory balances with an immutable stock movement ledger.

Inventory quantities will be modified exclusively through controlled stock operations rather than direct balance editing.

Stock documents will support a defined lifecycle: Draft, Posted, and Reversed.

Posted documents will remain historically traceable. Corrections will be performed through linked reversal records, preserving the original stock movements.

Database transactions and concurrency protection will ensure that inventory operations remain consistent.

## Engineering Practices

The project follows an incremental development approach with an emphasis on software quality.

- Test-driven development for business logic.
- Dedicated PostgreSQL testing database.
- Database safety checks before destructive test operations.
- Static analysis at Larastan level 7.
- Automated code formatting verification.
- Reproducible dependency installation using lockfiles.
- Feature branches and pull request reviews.
- Continuous integration through GitHub Actions.
- Architecture Decision Records for significant technical decisions.

## Local Development

### Requirements

- PHP 8.5
- Composer 2
- Node.js 26
- npm
- PostgreSQL 19
- Git

The primary local development environment is Windows 11 with Laravel Herd.

### Installation

Clone the repository:

```bash
git clone https://github.com/mario-lasic/stockflow.git
cd stockflow
```

Create a local environment configuration from `.env.example`.

Configure the PostgreSQL connection using a dedicated development database and login role named `stockflow_dev`.

Install PHP dependencies and generate the application key:

```bash
composer install
php artisan key:generate
```

After verifying that the application is connected to the development database, execute the migrations:

```bash
php artisan migrate
```

Install frontend dependencies and compile assets:

```bash
npm ci
npm run build
```

Serve the application using Laravel Herd or the Laravel development server:

```bash
php artisan serve
```

## Testing

Create a separate PostgreSQL database and login role named `stockflow_test`.

Create `.env.testing` from `.env.testing.example`, configure the testing database credentials, and generate a dedicated application key:

```bash
php artisan key:generate --env=testing
```

Execute the automated test suite:

```bash
php artisan test
```

The testing database must remain isolated from the development database.

## Code Quality

Verify code formatting:

```bash
composer lint:check
```

Run static analysis:

```bash
composer types:check
```

The continuous integration pipeline verifies dependency installation, code formatting, static analysis, frontend compilation, and automated tests against PostgreSQL.

## Documentation

- [Testing Strategy](docs/testing-strategy.md)

Technical documentation will expand alongside the implementation.

## Author

**Mario Lasić**

[GitHub](https://github.com/mario-lasic)
