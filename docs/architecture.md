# Teryaq Market architecture

> **Backend now in Django** (`backend-django/`, same API and database; see its PORTING.md). This document was written for the first, Laravel version: its file paths and class names refer to that code, kept under the git tag `laravel-final`. The module design, data model and decisions still apply.

Teryaq Market is a multi-vendor marketplace for Syria. This document records how the system is shaped and why. The decision records at the end explain choices that a newcomer might question.

## Shape

```text
apps/mobile            Flutter customer app ──────────────┐
apps/storefront        Next.js customer website ──────────┤
apps/seller-dashboard  Next.js seller dashboard ──────────┼──► backend  /api/v1  (Laravel)
apps/admin-dashboard   Next.js admin dashboard ───────────┘        │
packages/*             shared types, API client, brand tokens (web) ├── PostgreSQL 17 (data, constraints, row locks)
                                                                   ├── Redis (cache, queues, sessions, rate limits)
                                                                   ├── Meilisearch (product search, Phase 4)
                                                                   └── S3-compatible storage (SeaweedFS locally)
```

The backend is a modular monolith: one Laravel app, split into business modules under `backend/app/Modules`. Each module owns its models, enums, services, HTTP layer and routes. Modules may call each other's services and read each other's models, but they never write to another module's tables directly.

| Module | Phase | Owns |
|---|---|---|
| Identity | 1–2 | users, roles, permissions, tokens, SMS verification codes, staff user management |
| Sellers | 1–2 | sellers, seller documents, stores, store staff |
| Catalog | 1–3 | categories, brands, products, variants, specs, images, seller offers |
| Inventory | 1–5 | warehouses, stock, reservations |
| Search | 4 | Meilisearch index and Arabic normalization |
| Cart, Checkout, Orders | 4–5 | carts, parent orders and seller orders, status history |
| Payments | 5 | cash on delivery first, through a provider interface |
| Shipping | 7 | delivery zones, shipments, events; pickup points in Stage B |
| Notifications | 2–7 | the SMS adapter (Phase 2); push and in-app notifications later |
| Reviews, Analytics | 4–7 | as named |

`backend/app/Shared` holds cross-cutting code: the response format, error rendering, domain exceptions, Syrian phone handling, upload content checks (`FileSniffer`) and the audit log (`Audit`).

Module routes (`Modules/*/routes/api.php`) are mounted under `/api/v1` by `ModuleServiceProvider`. Migrations live in `backend/database/migrations`, one migration per module concern, prefixed by phase date.

## Data model, Phase 1

- **users**: everyone. The login identifier is a Syrian mobile number in E.164 format; email is optional. Platform roles are assigned through `role_user` and grant permissions through `permission_role`.
- **sellers**: the business behind one or more **stores**. A seller is approved, suspended and paid as a whole. Customers see stores, and **store_users** says who works in which store (owner, manager or staff).
- **seller_documents**: verification files. Only their paths are stored in the database. The files sit on the private bucket and are never given a public URL.
- **categories**: an unlimited tree. Alongside `parent_id`, each category stores a materialized `path` (`/1/4/9/`) and a `depth`, so a whole subtree comes back from one indexed `LIKE`. Moving a category re-roots its descendants, and cycles are refused.
- **products** are canonical: one page per product, whoever sells it. **product_variants** are the buyable forms (`128GB · أسود`), and every product has exactly one default variant, enforced by a partial unique index. **product_attributes** are specs defined per category (RAM for phones, material for shirts). They hold everything comparison and filters need, including "is higher better". **product_attribute_values** hold a product's value for each attribute.
- **seller_offers**: one store's terms for one variant (price, previous price, condition, warranty, handling days). Several stores may offer the same variant, but each store only once.
- **warehouses** and **inventory**: stock per offer per warehouse, tracked as on-hand `quantity` and `reserved`. CHECK constraints guarantee `0 <= reserved <= quantity`. Overselling is therefore impossible even if application code is wrong. Checkout (Phase 5) reserves stock under `SELECT … FOR UPDATE`.

## Data model, Phase 2

- **verification_codes**: one-time 6-digit SMS codes for `phone_verification` and `password_reset`. Only an HMAC of the code is stored (keyed with `APP_KEY`). A code expires after 10 minutes and is single use. Five wrong guesses lock it. Issuing a new code cancels the old one. Sending is capped at one code per minute and five per hour per number, on top of the route throttles. Laravel's unused `password_reset_tokens` table was dropped.
- **audit_logs**: who did what to which record, with IP and user agent. Secrets are redacted before writing (password, token, code...). A PostgreSQL trigger refuses UPDATE and DELETE, so the log is append-only even for raw SQL.
- **sellers** and **stores** gained `suspension_reason`. **seller_documents** got CHECK constraints on type and status.

### Seller lifecycle

```text
customer ──PUT /seller/application──► pending ──approve──► approved ◄──reinstate── suspended
   (phone must be confirmed)            │  ▲                  │                       ▲
                                    reject  └──edit & resubmit │ suspend ──────────────┘
                                        ▼                      ▼
                                     rejected          seller role + stores
```

Approval needs at least one document that isn't rejected. It grants the owner the `seller` role, which opens the seller dashboard. Suspending a seller hides all their stores from customers (`Store::visible()`) without touching each store's own status. Reinstating brings them back as they were.

### Inside a store

The platform role `seller` only lets someone into the seller dashboard. What they may do in a given store comes from `store_users` and is checked by `StoreAccess` on every request:

| | owner | manager | staff |
|---|---|---|---|
| View the store and its staff | ✓ | ✓ | ✓ |
| Edit details, open/close, logo | ✓ | ✓ | |
| Add, change or remove staff | ✓ | ✓ | |
| Add, change or remove managers | ✓ | | |
| Products, inventory, orders, reports | ✓ | ✓ | only if granted one by one |
| Finance and settlements | ✓ | | |

Someone who doesn't work in a store gets 404 for it, not 403, so store ids can't be probed. A store suspended by Teryaq (or one whose seller is not approved) is read-only for its staff.

## Catalog, Phase 3

- **Products are canonical and belong to the seller business that proposed them** (`created_by_seller_id`). They are managed from any of its stores by people with `products.manage` there. Other stores sell the same product by adding an **offer** on one of its variants (`/seller/stores/{id}/catalog-search` finds it), so one product page lists every store's price.
- **Review flow.** `draft → pending_review → active | rejected`. The seller can withdraw a product from review. Editing a published product (details, specs, variants or photos) puts it back to `draft`, and it disappears from customers until it is reviewed again. Staff can take any product down with a reason. Only `active` products are public.
- **Specs** are attributes defined per category and inherited down the tree, plus global ones. A product's values are checked against the attribute type (number, yes/no, option from a list, or text) and stored in typed columns, ready for filters and comparison in Phase 4. Required specs must be filled before review. An attribute's code and type are fixed once created.
- **Variants** hold their options (`{"storage": "128GB", "color": "أسود"}`) in a `json` column, which keeps the order the seller gave (ADR-12). Exactly one variant is the default.
- **Photos** go to the public bucket under random names, after a content check and a minimum size of 300 px. Their width and height are stored. A product has up to 10 photos, and staff see them in review.
- **Offers** carry the price in minor units, an optional higher "was" price, condition, warranty and handling days. Stock lives in the store's main warehouse. It can't be set below what open orders have reserved, and the database CHECKs refuse it too. Staff can block an offer; the seller can't unblock it. Pricing needs `products.manage` and stock needs `inventory.manage`, so a stock keeper can't change prices.
- **What customers see** is decided in one place (`CatalogQuery`): an offer is visible when it is active, on an active variant, and from an active store of an approved seller. A product card's price is the lowest visible offer with stock. The public page shows exact stock only when 5 or fewer are left.

## Customer experience, Phase 4

- **Search module** (`app/Modules/Search`):
  - **Normalization.** `ArabicNormalizer` makes spellings comparable. It is applied when indexing and to every query.
  - **Indexing.** `ProductIndexer` keeps the `products` index in step. It stores normalized names, brand and category words, SKUs and option values, plus filter fields (category lineage, brand, stores with buyable offers, lowest price, stock, popularity).
  - **Live updates.** `PendingSearchSync` listens to model events (products, variants, specs, offers, stock, stores, sellers, brands, categories, favorites). It re-indexes once per request, after the response, so a write never fails because search is down.
  - **Rebuilding.** A daily `search:reindex` repairs anything missed.
  - **Querying.** `SearchService` asks Meilisearch for ids and facets, then re-reads prices from the database, so a card never shows a stale price. With Meilisearch down, it falls back to a database search.
  - **Popular searches.** Counted per normalized query, never per person. Recent searches stay on the device.
- **Favorites** (`favorites`): one row per customer and product. Only published products can be saved, and the product page says whether it is a favorite.
- **Cart** (`Cart` module):
  - **Lines.** One cart per customer. Each line points at an offer, so one cart spans many stores, and lines are shown grouped by store.
  - **Re-pricing.** Every read re-prices the cart and checks each line: buyable, out of stock, not enough stock, or no longer available. It also reports a price that changed since the item was added.
  - **Totals.** Only buyable lines count. Checkout is allowed only when every line is fine.
  - **Reservations.** Nothing is reserved in the cart. Stock is reserved at checkout (Phase 5).
- **Comparison**: 2–4 products. It has general rows (lowest price, brand, longest warranty, number of stores, availability) and the comparable specs of their categories. Each row says which columns are best (from the attribute's `better`) and whether the products differ.
- **Home page**: configured banners until promotions exist (Phase 6), categories, the biggest discounts in stock, new arrivals, the stores with the most active offers, and recommendations from the customer's favorite categories.

## Checkout and orders, Phase 5

```text
cart ─► GET /checkout (preview) ─► POST /checkout (Idempotency-Key)
          │                                 │  one transaction:
          │                                 │  lock cart, lock inventory rows (id order)
          │                                 │  verify offers, stock, prices, coupon
          │                                 │  reserve stock, create order + seller orders + items
          │                                 │  start payment (COD), redeem coupon, empty cart
          ▼                                 ▼
     per store: delivery,             orders ─┬─ seller_order (store A) ─ items ─ reservations
     discount share, ETA                      └─ seller_order (store B) ─ items ─ reservations
```

- **Orders and seller orders.** An **order** is what the customer placed, and it is split into one **seller order** per store. Each store confirms, prepares, ships and delivers its own part. The order's status, totals and payment status are always derived from its parts (`Order::refreshFromParts()`).
- **State machine.** A seller order goes `pending → confirmed → processing → shipped → delivered → completed`, and can be `cancelled` before it ships. `SellerOrderStatus::allows()` says who may make each move:
  - **Customer:** cancel before preparation, or confirm receipt.
  - **Store:** run fulfilment, or cancel with a reason.
  - **System:** expire unconfirmed orders after 48 hours, and complete deliveries after 7 days.
  - **Staff:** any valid move.

  Every move is written to `order_status_history`.
- **Stock reservations.**
  - **At checkout**, units are reserved: `inventory.reserved` goes up, with one `inventory_reservations` row per line and warehouse.
  - **Cancelling** releases them.
  - **Shipping** consumes them: the units leave `quantity` and `reserved` together.
  - **Partial fulfilment** (a store cancels some units of a line) releases just those units and recomputes the totals.
  - **Locking.** Inventory rows are always locked `FOR UPDATE` in id order, and the `0 <= reserved <= quantity` CHECK is the last guard.
- **Concurrency.** Two customers buying the last unit are serialized by the row lock: one gets it, the other gets `409 cart_changed`. This is tested end to end against the dev server with parallel requests.
- **Idempotency.** `POST /checkout` needs an `Idempotency-Key`. `(user_id, idempotency_key)` is unique, so a retry or double tap returns the order already placed, even when both requests arrive at once.
- **Price changes.** The app sends `expected_total_minor`. If prices changed since the preview, the answer is `409 totals_changed` and nothing is placed.
- **Money.**
  - **Delivery** is priced per store (same city or not, free over a threshold) until delivery zones (Phase 7).
  - **Coupons** are paid by the marketplace. The discount is shared across seller orders by subtotal.
  - **Commission** is taken on the subtotal. `seller_payable = subtotal − commission + shipping`.
  - **Revenue.** The marketplace earns `commission − discount`.
- **Payments.**
  - **Interface.** They go through `PaymentProvider`.
    - **Cash on delivery** is pending until every remaining part is delivered, then paid.
    - **Teryaq Pay** (`teryaq_pay`, from the bank's Phase 3) is paid from a Teryaq Bank wallet (ADR-18).
  - **Rollback.** A provider is started inside the checkout transaction, so a failure leaves no order and no reservation.
  - **No card data.** Card details are never stored; only a provider reference would be.
- **Snapshots.** Orders keep copies of the address, product names, SKUs, images and prices, so catalog edits never change past orders.

All money is stored as `bigint` in minor units, alongside a currency code. Floats are never used for money.

## Dashboards, Phase 6

- **Shared kit.** `packages/dashboard-kit` holds what both dashboards use:
  - `server`: the session and proxy route handlers (ADR-17).
  - `ui`: tables, forms, dialogs, toasts and status badges.
  - `chart`: a single-series column chart.
  - `shell`: the sidebar layout, the session hook and the sign-in form.
  - `format`: SYP, dates in Damascus time, phones.
- **What the menus show** follows the user's role. In the seller dashboard it's the store role (owner, manager, staff with chosen permissions); in the admin dashboard it's a copy of the server's role → permission map. This is only presentation. The API checks every request, and the end-to-end check confirms staff are refused what their role lacks.
- **Reports** live in the `Analytics` module (`ReportService`), computed from seller orders on demand:
  - `GET seller/stores/{store}/reports?period=7d|30d|90d`: orders by status, sales, revenue, average order, cancellation rate, daily series (Damascus days), best sellers and low stock. The finance figures (commission, payable) are only included for roles with `finance.view` in the store.
  - `GET admin/reports` (`finance.view`): GMV, delivered sales, discounts, shipping, commissions, platform revenue, seller payables, new customers, daily series, top stores and products.
  - `GET admin/queues` (`users.view`): counts of pending applications, products to review, open and late orders, stores and customers.
- **Charts** show one measure each (no dual axis), in the brand green, with a hover/focus tooltip and a screen-reader table.
- **Private documents** open in the admin dashboard as a blob fetched through the session (ADR-10). They never get a URL of their own.

## API conventions

- Versioned under `/api/v1`. The OpenAPI contract is in `docs/api/openapi.yaml`.
- Success responses look like `{"data", "meta"}`. Errors look like `{"error": {"code", "message", "details"}}`, rendered for every exception by `ApiExceptionRenderer`. Error messages are Arabic, and stack traces never leave the server.
- Authentication uses Sanctum bearer tokens. Tokens expire (`SANCTUM_TOKEN_EXPIRATION`) and can be revoked for this device or for all devices. A suspended account is locked out on its very next request.
- Authorization is enforced on the server, never only in the UI. Routes use `role:` and `permission:` middleware, and `super_admin` passes every check. These run before route model binding, so an unauthorized caller gets 403 whether or not the id exists. Store-level checks use `StoreAccess` (see "Inside a store").
- Staff act only on people below them (support < admin < super_admin), never on their own account. The `customer` and `seller` roles are never granted by hand.
- Rate limits apply to the whole API, with a stricter `auth` limiter for login, registration and password recovery: 10 per minute per IP and 5 per minute per phone number. The `otp` limiter counts sending codes (3 per minute) apart from checking them (10 per minute).
- Uploads are checked by their content (libmagic), not by name or declared type, and stored under random names. Verification documents go to the private bucket and are only ever streamed through the API. Store images go to the public bucket.

## Decision records

**ADR-1. Modular monolith, not microservices.** The team is small and the domain is still moving. One deployable unit with strict module boundaries gives most of the benefits of separation for a fraction of the operating cost. A module can be split out later along its existing interface.

**ADR-2. A separate backend from the Teryaq Maps API.** Following the spec, Teryaq Market has its own Laravel app and its own database. Both use the same Syrian phone format, so linking accounts later (single sign-on through Teryaq accounts) is a matter of matching phone numbers. Until then, an account in one app does not exist in the other.

**ADR-3. SeaweedFS instead of MinIO for local S3.** MinIO no longer publishes community Docker images, so `minio/minio` can't be pulled. SeaweedFS has an S3 gateway and published images, and the backend only speaks plain S3. Production can use any S3 service (AWS, Cloudflare R2, Hetzner Object Storage, a self-hosted SeaweedFS) by changing environment variables alone.

**ADR-4. Tests run on PostgreSQL, not SQLite.** CHECK constraints, partial indexes and row locks are part of the design and have to be tested for real. The suite uses a separate `teryaq_market_test` database. `tests/TestCase.php` refuses to run against any database whose name doesn't end in `_test`, because the dev database was wiped once that way.

**ADR-5. The mobile app is Flutter, not React Native.** The spec asked for React Native and Expo. The product owner chose Flutter instead (2026-11-15), to match the existing Teryaq app and to keep one mobile stack across the ecosystem. The cost is that the mobile app can't import the TypeScript packages. Its Dart models (`apps/mobile/lib/core/api/models.dart`) and brand colours (`lib/core/theme.dart`) mirror `packages/shared-types` and `packages/design-tokens` by hand. `docs/api/openapi.yaml` is the source of truth for both. Tokens live in the platform keychain or keystore (`flutter_secure_storage`). The Cairo font is bundled.

**ADR-6. Our own small RBAC instead of a permissions package.** The rules (roles → permissions, plus super_admin) are simple enough not to need another dependency. The permission catalogue is code (`App\Modules\Identity\Permissions`), and a seeder syncs the database to it.

**ADR-7. TypeScript 5.9 for now.** TypeScript 7, the native compiler, is current but young, and the tooling around Next.js still assumes the 5.x JavaScript API. Upgrade once both officially support it.

**ADR-8. Phone verification and SMS go through an adapter.** No SMS provider is assumed for Syria. `App\Modules\Notifications\Sms\SmsSender` has two drivers, chosen with `SMS_DRIVER`: `log` writes messages to the log in development and refuses to run in production, and `array` keeps them in memory for tests. A real provider is a new class bound in `AppServiceProvider`. In the `local` environment, while no real provider is configured, the API returns the code as `meta.dev_code` so the apps can be tried end to end.

**ADR-9. The audit log is append-only in the database.** A trigger refuses UPDATE and DELETE on `audit_logs`, and the model refuses them too. Entries are written in the same transaction as the change they describe. Retention purges are a deliberate operation by a database owner, never something the app can do.

**ADR-10. Private documents are streamed, not shared by URL.** Seller verification files are read through `GET /admin/sellers/{seller}/documents/{document}/file`. That endpoint checks the reviewer's permission, logs every view and sends `Cache-Control: no-store`. A pre-signed S3 URL would work for anyone it leaked to until it expired, and the local S3 endpoint isn't reachable from browsers anyway.

**ADR-12. Variant options are `json`, not `jsonb`.** PostgreSQL's `jsonb` re-orders object keys (shortest first), which lost the order of the option pickers a seller chose (storage, then color). Plain `json` keeps the text as sent. Filters over options will use the typed spec columns or the search index, not JSON operators.

**ADR-13. Meilisearch finds, the database prices.** The index is allowed to lag a moment behind; what a customer pays never comes from it. Search results are re-read from PostgreSQL by id, with the same visibility rules as everywhere else (`CatalogQuery`).

**ADR-14. No search SDK.** The few Meilisearch calls (settings, documents, search, task polling) go through Laravel's HTTP client in `MeiliClient`, which waits for each write task to finish. That is one less dependency to keep current.

**ADR-15. One order, one part per store.** A multi-vendor order is one parent `orders` row, which is what the customer sees and pays, plus one `seller_orders` row per store, which is what each store fulfils and is paid for. Status and totals flow up from the parts, never down. This keeps each store's work, commission and payable separate while the customer tracks one order.

**ADR-16. Reserve at checkout, deduct at shipping.** Stock is held when the order is placed (not in the cart) and leaves the shelf count only when the parcel ships. A cancelled order gives everything back, and orders a store never confirms expire after 48 hours. Cash-on-delivery orders can sit for days before shipping, and this keeps the stock numbers honest during that time.

**ADR-17. The dashboards are a backend-for-frontend.** A staff or seller token is powerful, so the browser never holds it. Each dashboard's own Next.js server signs in to the API and keeps the token in an `HttpOnly; SameSite=Strict` cookie (`Secure` in production). The pages call `/api/proxy/...`, which attaches the token, forwards only an allow-list of path prefixes (`seller/`, `catalog/` … for sellers; `admin/`, `catalog/` … for staff), refuses writes not coming from the same origin, and clears the cookie when the API answers 401. The admin dashboard refuses to start a session for a user without a staff role and revokes the token it just got. Script injection on a dashboard page can then act within that tab, but can't steal a token to use elsewhere. The mobile app, which has a keystore, keeps using bearer tokens directly.

**ADR-11. Uploads are checked by content.** Laravel's `mimes` rule relies on the declared type in some paths, notably in tests. `FileSniffer` reads the file's first bytes and decides the stored extension from what the file really is. A script renamed `.pdf` is refused.

**ADR-18. Paying with Teryaq Bank.** The market is an ordinary merchant of the separate Teryaq Bank service and uses its public merchant API (`App\Modules\Payments\TeryaqBank\TeryaqBankClient`).

1. **Checkout.** `TeryaqPay::start()` creates a payment request at the bank inside the checkout transaction. If the bank refuses or can't be reached, no order is placed and no stock is held. The order shows `payment_action.qr_payload` (`teryaqpay://pay/{id}`) for the bank app.
2. **Payment.** The bank's signed webhook (`POST /api/v1/payments/teryaq-bank/webhook`) marks the payment paid. The signature is checked, with 5 minutes of tolerance. Repeats are harmless.
3. **Expiry.** An expired or cancelled request cancels the order and releases the stock.
4. **Before payment.** Stores can't confirm, prepare or ship an unpaid online order (`awaiting_payment`).
5. **Cancellations.** After any cancellation (whole order, one store's part, or some items), `OnlinePayments::reconcile()`, called from `Order::refreshFromParts()`, refunds exactly what is no longer owed. Its idempotency keys are derived from the running refund total.
   - **Refused refund:** if the bank refuses a refund, the cancellation rolls back.
   - **Paid while cancelled:** an order cancelled while the customer was paying is refunded in full when the payment arrives.

The mobile app shows unpaid Teryaq Pay orders with «افتح ترياق بنك للدفع», which opens the `teryaqpay://` link in the bank app (`url_launcher`), plus the same link as a QR code for paying from another phone.

Configuration goes in `services.teryaq_bank` and `MARKET_PAYMENT_METHODS=cod,teryaq_pay`. The bank's README explains how to make the key.
