# Portfolio Demo Walkthrough

This guide uses fictional data only. It demonstrates real stock operations and warehouse-level authorization rather than precomputed inventory balances.

## Prepare the demo

Follow the [local setup](../README.md#local-development). After migrations, run:

```powershell
php artisan stockflow:demo
```

Enter a unique demo-only password (12–72 bytes) at the hidden prompt. The command requires an empty migrated local `stockflow_dev` database with the matching restricted database login. It accepts the isolated `stockflow_test` identity only in the testing environment for automated coverage.

If you intentionally want to replace existing **development** data, back it up first if needed. Confirm that your active environment is local and that the connection targets `stockflow_dev`, not any shared or production database. Then, and only then, use:

```powershell
php artisan config:clear
php artisan db:show
php artisan migrate:fresh
php artisan stockflow:demo
```

**Warning:** `migrate:fresh` drops all tables and permanently deletes their contents in the selected database, including accounts and inventory history. It is not an ordinary upgrade command.

## Sign in

| Account | Role | Warehouse scope |
|---|---|---|
| `admin@stockflow.example` | Administrator | WH-A and WH-B |
| `manager@stockflow.example` | Manager | WH-A |
| `operator@stockflow.example` | Operator | WH-A |

Use the locally entered password for each account. Sign out between roles or use separate browser profiles.

## Initial inventory

Search for the indicated SKU in Inventory. Rows with a configured minimum may appear even before any stock has been received.

| SKU | Unit | WH-A | WH-B |
|---|---|---:|---:|
| DEMO-BOLT | pcs | 0.000 (minimum 3.000) | 24.000 |
| DEMO-NUT | pcs | 55.000 (minimum 10.000) | — |
| DEMO-WASHER | pcs | 18.000 | — |
| DEMO-CABLE | m | 12.000 | 30.125 |
| DEMO-OIL | l | 4.500 (minimum 5.000) | — |

A dash means no persisted balance or configured minimum for that pair. The Administrator sees both warehouses, while assigned users see WH-A only. For example, the Administrator sees a total of 42.125 m of cable; a WH-A user sees 12.000 m.

Receipts `DEMO-OPEN-A` and `DEMO-OPEN-B` establish opening stock. Issue `DEMO-USE-A` consumes stock, and issue `DEMO-CORRECTION` is already reversed to demonstrate original and compensating movement history.

## Rehearse the complete stock workflow

Use the prepared drafts and search by external reference.

| Step | Account | Action | DEMO-BOLT in WH-A |
|---|---|---|---:|
| 1 | Manager | Open Inventory and search DEMO-BOLT | 0.000 |
| 2 | Manager | Receipts → DEMO-WALKTHROUGH-RECEIPT → Post receipt | 8.000 |
| 3 | Operator | Issues → DEMO-WALKTHROUGH-ISSUE → Post issue | 2.000 |
| 4 | Manager | Reopen the receipt → enter reversal reason → Reverse document | 2.000 (rejected) |
| 5 | Manager | Open the posted issue → enter reversal reason → Reverse document | 8.000 |
| 6 | Manager | Reopen the posted receipt → enter reversal reason → Reverse document | 0.000 |
| 7 | Administrator | Open Inventory, filter WH-B and search DEMO-BOLT | WH-B remains 24.000 |

Confirm each action when prompted. At step 4, expect an insufficient-stock error, no compensating record and a receipt that remains Posted. After steps 5 and 6, inspect both Reversed documents and their original and compensating movements, actor, time and reason. A document cannot be reversed twice. Refresh the inventory overview between changes.

The Operator must not see the reversal action. WH-A users must not see WH-B receipts or quantities, even if an Administrator copies the WH-B document URL for them to try. Do not copy real session, password reset or activation links.

## Capture actual portfolio screenshots

Use screenshots from the running application after successful verification, not mockups. Suggested filenames:

- `docs/screenshots/inventory.png` — administrator inventory showing both warehouses, totals and low-stock indicator.
- `docs/screenshots/catalog.png` — product catalog with fictional SKUs.
- `docs/screenshots/receipt.png` — posted or reversed receipt with original lines.
- `docs/screenshots/issue-reversal.png` — reversed issue with original/compensating movement evidence.

Capture screenshots at a consistent desktop width; also inspect a narrow viewport for overflow. Hide private tabs, browser account details, notifications, real emails, database credentials and secrets. Record the tested commit and role in the final screenshot captions. Do not commit any screenshot before inspecting it.

## Reset the demo

The fixture command intentionally refuses a second run rather than overwriting historical documents. To replay from the beginning, use the deliberate development-only reset steps above after checking the database identity and backing up any data you want to keep.
