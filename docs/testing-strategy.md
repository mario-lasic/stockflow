# Testing Strategy

## Overview

StockFlow uses automated testing, static analysis, and code formatting checks to maintain software quality and protect application correctness.

Test-driven development (TDD) is the primary approach for implementing business logic.

## Quality Tools

| Tool | Purpose |
|---|---|
| PHPUnit | Unit and feature testing |
| Laravel Pint | Code formatting |
| Larastan (Level 7) | Static analysis |
| GitHub Actions | Continuous integration |
| PostgreSQL | Database-backed testing |

## Database Isolation

Automated tests use a dedicated PostgreSQL database and login role named `stockflow_test`.

A safety guard in `Tests\TestCase` verifies the application environment, database driver, configured database identity, and actual PostgreSQL connection identity before database refresh operations.

Database migrations required by automated tests are managed through Laravel's `RefreshDatabase` trait.

Tests must never execute destructive operations against the development database.

Parallel PHPUnit execution is not currently verified. The concurrency suites use independent PostgreSQL worker processes within controlled, sequential test cases.

## Local Quality Checks

| Command | Purpose |
|---|---|
| `composer install` | Install locked PHP dependencies |
| `composer lint:check` | Verify code formatting |
| `composer types:check` | Run static analysis |
| `npm ci` | Install locked frontend dependencies |
| `npm run build` | Compile frontend assets |
| `php artisan test` | Execute automated tests |

## Continuous Integration

The GitHub Actions workflow is defined in `.github/workflows/tests.yml`.

The workflow is configured to use:

- Ubuntu runner
- PHP 8.5
- Node.js 26
- PostgreSQL 19.0
- Dedicated database with restricted application credentials
- Reproducible dependency installation using lockfiles
- Individually named quality check steps
- Sequential automated test execution

The CI pipeline has been verified through successful execution, deliberate formatting failure detection, and successful recovery after restoring the correct source code.

The main branch uses the required CI status check. Feature changes are reviewed through pull requests before merge.

## CI Failure Diagnosis

When a workflow fails, identify the first failed step and inspect its execution logs. Reproduce the corresponding command locally whenever possible.

Database initialization failures require verification of service availability, credentials, role privileges, and database identity.

Dependency deprecation warnings should be investigated using `npm explain` and reviewed during dependency maintenance.

Failed checks must be resolved before merging a pull request. Quality gates and database safety checks must not be bypassed to obtain a successful workflow result.

## Portfolio acceptance coverage

- Run `php artisan test --filter=PortfolioStockWorkflowTest` to exercise receipt, issue, reversal, exact ledger reconciliation and warehouse-scoped access across two warehouses.
- Run `php artisan test --filter=PortfolioDemoTest` to verify local demo fixture creation, direct database reconciliation, scope, credential handling and safe refusal of duplicate or invalid demo creation.
- Run `composer ci:check` for the full formatting, static analysis and automated suite. Run `npm run build` separately to verify frontend assets.
- Rehearse the [interactive demo](demo-walkthrough.md) manually before a portfolio release. Automated component/HTTP tests are not a substitute for checking the rendered application in a browser.
