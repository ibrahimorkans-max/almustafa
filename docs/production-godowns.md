# Production, godowns and stock movement

Paddy is traced from receipt, through godowns and production, to finished stock. This was added to the
existing ERP. It reuses the stock ledger, the godown and product masters, the production batches, the
document numbers, the permissions, the audit log and the report catalog. Nothing existing was removed:
direct batches, requisitions and paddy stock entries work as before.

## How it fits together

```
 Gate slip / Paddy stock entry ──► paddy lot (PL) ──► stock ledger row (receipt, lot_id) ──► godown A
                                                          │
 Stock transfer (SM): approve ─► dispatch: A ──► "In transit" ──► receive ──► production floor
                                     (short / damaged stay in transit until an approver resolves them)
                                                          │
 Staged batch: plan ─► approve ─► start ─► lines (paddy, outputs, moisture) ─► complete ─► POST
                                  POST, one transaction: paddy out of the floor, lot by lot, oldest first
                                                         every output into its godown
                                                         yield frozen, outputs valued
                                  REVERSE (second person): opposite rows, originals kept
```

* **Single source of truth.** Every quantity is a row in `stock_ledger`, written only by
  `App\Domain\Inventory\StockLedger` under a row lock, with `stock_balances` kept in step. Balances never go
  negative, and `StockLedger::verify()` checks the balances against the ledger. Rows are append-only:
  corrections are opposite rows.
* **Lots.** `paddy_lots` holds one row per paddy receipt. `stock_ledger.lot_id` names the lot each kg belongs
  to. Paddy leaving a godown is taken from the lot asked for, or else from the oldest lot first.
  Older paths that take paddy out without naming a lot (sale slips, adjustments, quick bills) are counted
  against the oldest lots when lot balances are worked out, so the lots of a godown never add up to more
  than its balance.
* **Transit.** Each mill has a system godown, **In transit**, of type `transit`. It is created the first
  time it is needed, can't be edited, and can't be picked on a form.
* **Categories** (`Product::CATEGORIES`): paddy, rice (finished goods), by_product, recoverable_waste, waste,
  packing, consumable, other. A mill can add any number of products in each category on the Products
  screen; recovery is worked out from the category.
* **Godown types** are the mill's own list (`godown_types`). It starts with Godown, Silo, Open yard, Bin,
  Paddy godown, Raw material godown, Production floor, Finished rice godown, Short green godown, By-product
  godown, Waste godown, General store and Transit warehouse.

## Weight account of a batch (`App\Domain\Production\Recovery`)

```
Paddy input = rice + by-products + waste + moisture loss + process loss

rice recovery %   = rice ÷ paddy input × 100
by-product %      = by-products ÷ paddy input × 100
waste %           = (recoverable + non-recoverable waste) ÷ paddy input × 100
moisture %        = moisture loss ÷ paddy input × 100        (entered, measured — never "waste")
process loss      = paddy input − all outputs − moisture loss (shown, never turned into stock)
total recovery %  = (rice + by-products + recoverable waste) ÷ paddy input × 100
```

Posting is refused when more was weighed out than went in. A process loss above
`RICEMILL_UNACCOUNTED_LOSS_BP` (default 150 = 1.5 %) needs the approver's reason, which is kept on the batch
and printed. Outputs that are not stock items (untracked waste) count in the yield without moving stock.

## Costing (`App\Domain\Production\BatchCosting`)

Paddy is costed at its average cost, frozen at posting. To that are added the batch's own costs: labour,
electricity, machinery, processing, packaging and other. By-products and waste carry their value per kg (a
product setting). The rest of the cost is spread over the rice by weight. The same rule values the outputs
in stock at posting (`StockValuation::recordBatch`). Costs are costing only: no voucher is made, so
nothing is booked twice.

## Rights

| Right | Lets a person |
|---|---|
| `production.log` | Plan a batch, enter its lines, start, complete, reopen, ask for a reversal |
| `production.approve` (new) | Approve or reject a batch, post it, approve a reversal; change an output's destination godown — never on their own batch or request |
| `production.cost.view` (new) | See batch costing and the production cost report |
| `requisition.create` | Make, dispatch and receive stock transfers; close receiving |
| `requisition.approve` | Approve or reject transfers; resolve shortages and damage — not as the receiver |
| `stock.adjust` | Receive paddy (paddy stock entries) |
| `master.manage` | Godowns and godown types |

New role templates: **Mill Manager**, **Production Operator** and **Store Keeper**. The Supervisor role
gains `production.approve`, and the Accountant and Finance Manager roles gain `production.view` and
`production.cost.view`. Every check is made in the domain services, so the screens and the API follow
the same rules.

## Screens (Stock & production)

| Screen | What it is for |
|---|---|
| Production dashboard | KPIs and charts from the ledger: paddy received, available and consumed; rice, short green, by-products and waste; average recovery; batches and pending batches; daily consumption against rice; recovery and waste trend; production by product; stock by godown; batch against batch. Filters: dates, godown, product, batch, supplier. |
| Godown stock | One godown: on hand, reserved, available, on the way, paddy lots, value (with cost rights); search and category filter. |
| Stock transfers | Tabs by stage with counts (pending, to dispatch, in transit, partially received, discrepancies, completed …). Create with any number of products. Approve, dispatch, receive in parts, close receiving, resolve discrepancies. Printable voucher. |
| Paddy lots | Every lot with what is still in stock and what was milled; **Trace** shows where it is, which batches milled it and every movement. |
| Milling batches | **Plan a batch (approval and posting)**, the staged workflow. **Create batch** is the original direct one. The batch page shows the weight account, lines, lots milled and costing; printable production voucher. |
| Stock ledger | Date, transaction type, reference, product, lot, godown, stock in, stock out, running balance, batch, created by; filters for dates, product, godown, type, batch, lot, supplier and reference / movement number. |
| Godowns / Godown types / Products | Godown type, location, responsible person, contact, capacity, allowed products. The mill's godown types. New product categories and each product's default destination godown. |

Reports (All reports → **Production and godowns**, on screen, PDF and Excel): daily production,
batch-wise, paddy consumption, lot traceability, product-wise, rice recovery, by-product recovery, waste,
moisture loss, process loss, godown stock, godown movement, stock ledger, in-transit stock,
supplier-wise recovery, mill-wise (by mill unit), and production cost by batch. Product stock valuation
is the existing **Stock value** report.

## API (`/api/v1`, bearer token; see docs/api/openapi.yaml)

| Method and path | Purpose |
|---|---|
| `GET /godowns`, `POST /godowns`, `GET /godowns/{id}/stock` | Godowns and one godown's stock |
| `GET /inventory/godown-stock`, `GET /inventory/ledger` | Stock per product and godown, stock ledger with filters |
| `POST /paddy-receivings` | Receive paddy (posts at once, returns the lot) |
| `GET/POST /stock-movements`, `GET /stock-movements/{id}` | List, create, show |
| `POST /stock-movements/{id}/{submit,approve,reject,dispatch,receive,close,cancel}` | Workflow steps |
| `POST /stock-movement-items/{id}/resolve` | write_off / return / accept a discrepancy |
| `GET/POST /production/batches`, `GET /production/batches/{id}` | List, plan, show (lines, recovery, lots, costing) |
| `POST /production/batches/{id}/{submit,approve,reject,start,inputs,outputs,moisture,costs,complete,reopen,post,reverse,approve-reversal,cancel}` | Workflow steps and lines |
| `GET /production/reports/recovery`, `GET /production/reports/summary` | Recovery per batch and the dashboard figures |

## Database (migration `2026_12_17_000100_paddy_lots_transfers_staged_production`)

New tables: `godown_types`, `paddy_lots`, `stock_movements`, `stock_movement_items`,
`stock_movement_receipts` (append-only), `production_batch_lines` and `production_batch_costs`. All have
forced row-level security per mill.

New columns:
* `godowns`: description, responsible_person, contact_number, allowed_categories, is_system; `type` widened to 30.
* `products.default_godown_id`.
* `stock_ledger.lot_id`, indexed with `godown_id`.
* `production_batches`: workflow, shift, machine, operator, moisture %, source and floor godown, the
  timestamps of each step, approver, poster, the loss note and the reversal fields.

Quantities are `decimal(15,3)` kg and money is `bigint` paise.

## Deploying

```bash
cd /srv/ricemill/current/app
sudo -u ricemill php artisan migrate --force          # the tables and columns above
sudo -u ricemill php artisan access:sync              # new rights and the three new roles in every mill
sudo -u ricemill php artisan optimize:clear
```

The new stylesheet (`public/css/millnexa/screens.css`) is committed; the server needs no Node build. Godown
types and the In-transit godown are created by themselves the first time they are needed. Existing
stock stays as it is: paddy received before this change has no lot and is used after the lots.

## Limits

* Moving paddy to the production floor is a stock transfer the store keeper makes. The batch does not
  move it by itself.
* Reservations are checked when a transfer is submitted and approved. A production issue or sale slip
  made in between can still use reserved stock. Dispatch then refuses if the stock is gone.
* Reversing a posted batch puts the stock back but does not recompute the average costs from that time.
* "Mill-wise" is per mill unit inside one company. For several companies, run the report in each one, or
  use the Owner's "all firms" view.
* Product categories are fixed kinds (rice, by-product, recoverable waste, waste …), because the recovery
  figures depend on them. Any number of products can be added in each.
* The long guide text is in English and Urdu. Pashto and Sindhi show the English text for these new
  screens.
