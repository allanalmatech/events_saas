# EventSaaS System Design (Core PHP, No MVC)

## 1) Architecture

- Stack: Core PHP 7+, MySQL, mysqli, HTML/CSS/JS.
- Pattern: Module-first, include-driven, no MVC framework.
- Isolation: every tenant-owned business table carries `tenant_id` and must be queried with tenant scope.
- Shared hosting target: simple deployment, browser installer, lock file protection.

## 2) Folder Responsibilities

- `includes/`: config/bootstrap/helpers/guards/services (`auth.php`, `rbac.php`, `tenant.php`, `subscription.php`, `feature_limits.php`).
- `templates/`: layout building blocks (`header.php`, `topbar.php`, `sidebar.php`, `footer.php`).
- `modules/`: feature pages grouped by business domain.
- `actions/`: POST handlers, API-like endpoints, and command actions.
- `migrations/`: ordered SQL schema + seeds for setup.
- `uploads/`: tenant-owned uploaded assets (logos, profiles, items, catalogues).

## 3) Access & Roles

- Director (platform authority): approves tenant accounts, controls plans, locks/unlocks tenants, monitors platform analytics.
- Super Admin (tenant owner): manages tenant users, operations, branding, inventory, bookings, billing.
- Staff: access constrained via RBAC (`roles`, `permissions`, `role_permissions`, optional `user_permissions`).

## 4) Core Engines

- Authentication engine: director + tenant user login, session guards, status checks.
- Tenant context engine: resolves active tenant and enforces row-level scope in every query.
- RBAC engine: module/action based access checks.
- Audit engine: captures actor, action, module, before/after, IP, user agent, timestamp.
- Subscription/feature engine: plan checks for limits + booleans before create/export actions.

## 5) Data Model Highlights

- Operational layer: customers, items/services, bookings, returns, invoices, receipts, payments.
- Accountability layer: booking workers, worker accountability, event status history, audit logs.
- Community layer: marketplace profiles/catalogue, tenant messaging, broadcasts, ticketing.
- SaaS billing layer: plans, plan features, subscriptions, billing invoices/payments/reminders, account locks, feature overrides, usage stats.

## 6) Installer Design

- Entry point: `setup.php`.
- Runs preflight checks (PHP version, mysqli extension, folder permissions, migrations).
- Creates/selects DB, runs SQL migrations in order, seeds defaults.
- Creates initial director account.
- Writes `includes/config.php` and `includes/db.php`.
- Writes `storage/install.lock` to prevent re-install.
- Re-running setup after lock shows a blocked message unless lock is manually removed.

## 7) UI Baseline

- Theme direction follows the provided brown glass style.
- Default design tokens align to the supplied screens: earthy browns, glass surfaces, rounded corners, soft glow gradients.
- Installer UI follows this baseline for visual consistency while remaining lightweight for shared hosting.

## 8) Tenant Isolation

Three layers, so one missed check does not expose another business:

- Session: `auth_refresh()` re-reads the account on every request, so tenant id, role and status always come from the database.
- Actions: every record id sent by a browser goes through `require_tenant_record()` or a query filtered by `tenant_id`.
- Database: `includes/tenant_links.php` lists each child-to-parent link. Composite foreign keys on `(tenant_id, parent_id)` reject a row that points at another tenant's record. Add new tenant tables to that list, with a new migration that calls `apply_tenant_links()`.

Run `DB_USER=... DB_PASS=... php tests/tenant_isolation.php` after changing an action or a query. It uses its own temporary database.

## 9) Entry Point and Accessibility

- `index.php` is the landing page for visitors and forwards signed-in people to the dashboard. `login.php` serves directors, owners and staff. An email used in several businesses gets a choice after the password is checked.
- Accessibility options (text size, contrast, motion, font, link underlines) live in `assets/js/accessibility.js` and `assets/css/base.css` and are stored on the device.
- Pop-up forms use `.modal-backdrop` and `.modal-card`. `assets/js/app.js` gives them focus handling, so new ones need no extra code.

## 10) Updating an Installed Copy

1. Back up the database.
2. Deploy the files, sign in as Director and choose "Update the database" on the dashboard, or run `php tools/migrate.php`.
3. Set the `EVENTSAAS_CRON_TOKEN` environment variable. The scheduled subscription endpoints refuse to run without it.
4. Password reset emails use PHP `mail()`. Without working email, run `php tools/create_reset_link.php <email>` on the server.

After the bookkeeping update (migration 010), give staff roles the new `books.*` and `expenses.*` permissions if they need them, and check the Receipts page for old receipts that matched no payment.

## 11) Bookkeeping and Stock

- Money in is recorded payments and money out is recorded expenses. Neither is edited or deleted, only cancelled with a reason.
- An invoice's paid and balance figures come from its payments through `refresh_invoice_balance()`. Do not write them directly. Drafts are not counted as owed.
- A payment always creates its receipt. Numbers come from `next_document_number()`.
- `quantity_total` = in store + hired out + damaged + lost. Adding an item to a booking only reserves it. `set_booking_status()` moves stock when the booking goes out, and `process_return.php` brings it back.
- Run `DB_USER=... DB_PASS=... php tests/bookkeeping.php` after changing money or stock code. It shares `tests/harness.php` with the isolation test.

## 12) Operations

- Statuses that mean "out" are in `booking_out_statuses()`. `set_booking_status()` signs the team out when a booking goes out and back in when it is completed.
- `stock_available()` counts a confirmed booking from its event date to its return date. A booking that is out counts until its return is recorded, whatever the date.
- An invoice with a `return_id` charges for damage or loss. It is left out of what the booking is worth and what was paid for it.
- Damaged and lost stock is settled through `stock_outcomes()`, which keeps the stock total correct.
- The database connection uses the app's time zone, so `NOW()` and PHP dates agree.
- Run `DB_USER=... DB_PASS=... php tests/operations.php` after changing any of this.

## 13) Booking Between Businesses

- `hire_requests`, its lines, events and ratings are the only records two businesses share. Read them through `hire_request_for()` or `hire_requests()`, which check that the business is part of the request and hide the other side's booking. Never put staff names, customers, stock counts or booking references in them.
- `hire_request_stock` holds the owner's choice of its own stock and is private to the owner.
- The two sides take turns (`waiting_tenant_id`). Only the side whose turn it is can agree, and only to the price last offered.
- `agree_hire()` and `cancel_hire()` are the only code that writes to another business's records. They use what is saved on the request, never values from the browser.
- An agreed hire is a confirmed booking for the owner and an `outsourced_items` row for the asker. While it stands, neither booking can be cancelled, deleted or moved off its days.
- `listing_is_free()` answers yes or no for the owner's smallest order. Do not let the visitor choose the quantity, because that would reveal the stock count.
- Run `DB_USER=... DB_PASS=... php tests/partner_hires.php` after changing any of this.

## Running in Docker

`docker compose up -d --build` starts the app and its own MariaDB. Put `APP_URL`, `DB_PASS`, `EVENTSAAS_CRON_TOKEN` and optionally `APP_PORT` in `.env`, which is never committed. The app listens on 127.0.0.1 only, so a reverse proxy with HTTPS goes in front. Database updates run at each start. Create the first Director with `docker compose exec app php tools/create_director.php <email> "<name>"`. Uploads and the database live in the `storage` and `database` volumes: back up both.

Photos on the landing and sign-in pages are from Pexels (free licence): 9703892, 29655731, 30562607.
