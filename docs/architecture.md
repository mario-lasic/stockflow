# Architecture and Inventory Data Model

## Application structure

StockFlow is a Laravel modular monolith, organized around explicit application actions, policies, domain models, inventory queries and Livewire page components.

```mermaid
flowchart TD
    UI[Livewire and Blade] --> A[Application actions]
    UI --> Q[Scoped read queries]
    A --> P[Policies and validation]
    Q --> P
    A --> V[Quantity value object]
    A --> T[Database transactions and shared lock]
    T --> DB[(PostgreSQL)]
    Q --> DB
```

The UI submits document IDs, reviewed versions and line data. Actions re-read current state, authorize operations and enforce domain rules. Read queries apply current warehouse visibility before filtering and aggregating.

## Logical data model

This diagram shows key relations, not every database column or index.

```mermaid
erDiagram
    USERS ||--o{ USER_WAREHOUSE : assigned
    WAREHOUSES ||--o{ USER_WAREHOUSE : contains
    CATEGORIES ||--o{ PRODUCTS : categorizes
    WAREHOUSES ||--o{ STOCK_DOCUMENTS : records
    SUPPLIERS o|--o{ STOCK_DOCUMENTS : supplies
    USERS ||--o{ STOCK_DOCUMENTS : creates
    STOCK_DOCUMENTS ||--o{ STOCK_DOCUMENT_LINES : contains
    PRODUCTS ||--o{ STOCK_DOCUMENT_LINES : identifies
    PRODUCTS ||--o{ INVENTORY_BALANCES : tracks
    WAREHOUSES ||--o{ INVENTORY_BALANCES : holds
    PRODUCTS ||--o{ INVENTORY_MINIMUMS : configures
    WAREHOUSES ||--o{ INVENTORY_MINIMUMS : configures
    STOCK_DOCUMENTS ||--o{ STOCK_MOVEMENTS : records
    STOCK_DOCUMENT_LINES ||--o{ STOCK_MOVEMENTS : originates
    USERS ||--o{ STOCK_MOVEMENTS : executes
    PRODUCTS ||--o{ STOCK_MOVEMENTS : affects
    WAREHOUSES ||--o{ STOCK_MOVEMENTS : affects
    STOCK_DOCUMENTS ||--o| STOCK_DOCUMENT_REVERSALS : compensated
    USERS ||--o{ STOCK_DOCUMENT_REVERSALS : authorizes
    STOCK_DOCUMENT_REVERSALS o|--o{ STOCK_MOVEMENTS : compensates
    STOCK_MOVEMENTS o|--o| STOCK_MOVEMENTS : reverses
```

Receipt headers require a supplier; issue headers require a reason. Lines identify product, unit and positive quantity. A posted document records actor, timestamp and historical labels. Original movements have a positive receipt or negative issue delta; a reversal movement links to the original and has the opposite sign.

## Inventory invariants

- A product/warehouse pair has at most one persisted balance and at most one configured minimum.
- An absent balance is read as zero; an absent minimum means no alert.
- Balances cannot be negative. Quantity validation rejects nonfinite values, non-whole piece quantities and quantities outside the supported numeric range.
- Posting never directly changes stock outside the controlled transaction. It creates one original movement per document line, updates the exact balance, records snapshots and marks the document Posted.
- Reversal is a full-document operation that adds compensating movements and metadata without rewriting the original movement history. The original document becomes Reversed.
- A receipt cannot be reversed if any affected quantity would become negative. Issue reversal cannot overflow the permitted quantity range.
- Positive stock prevents product archive or warehouse deactivation. Historical movements prevent changing the product's base unit, even if current stock is zero.

The quantity value object represents thousandths with integers and a scale of three decimal places. PostgreSQL numeric aggregation calculates scoped totals and reconciliation without floating-point conversion.

## Concurrency and authorization

Posting and reversal acquire a shared transaction-level PostgreSQL advisory lock (key 1001), then lock the current document and relevant balance rows. Relevant stock, catalog and access mutations use the same coordination boundary. After the lock, actions re-evaluate current eligibility, assigned warehouse scope, document state, version and relevant active references. The explicit shared boundary simplifies serialization reasoning but limits concurrent write throughput.

An optimistic `lock_version` detects stale edits and stale transition reviews. Database uniqueness and constraints provide additional integrity barriers. Regular Eloquent movement/reversal updates and deletions are rejected; privileged raw SQL can bypass application-level guards and must be restricted operationally.

## Authorization boundary

Administrators have global warehouse access. Active, verified Managers and Operators have access only to assigned warehouses. Draft authorship restricts Operator edits/deletions. Reversal is reserved for Administrators and assigned Managers. Current authorized warehouse IDs constrain direct document queries and inventory totals, not merely visible UI controls.

## Scope

The current portfolio architecture intentionally excludes transfers, physical count adjustments, an expanded ledger reporting module, financial valuation and multi-tenancy. The application is a local portfolio demonstration; production operational readiness has not been certified.
