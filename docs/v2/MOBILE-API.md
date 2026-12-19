# Sharet mobile API v1

Base: `https://sharet.africa/api/mobile/v1`. JSON in, JSON out. Every call sends `X-Device-Id` (a stable id the app
makes once and keeps). Signed-in calls also send `Authorization: Bearer <device token>`.

| Method | Path | Notes |
|---|---|---|
| GET | `config` | Public. API version, minimum app version, currency, test mode. |
| POST | `auth/login` | `identifier` (phone or email), `password`, `device_name`, `platform` → `201 {token, user}`. Old token for the same phone is revoked. 5 tries per identifier. |
| POST | `auth/logout` | Revokes this phone's token. |
| GET | `devices` / DELETE `devices/{id}` | Signed-in phones; revoke one. |
| GET | `me` | User, wallet balance, M-PESA number, handle, has PIN. |
| GET | `activity?page=` | Payments, newest first. |
| GET | `lookup?q=` | Find a Sharet member by @handle or phone → display name. |
| POST | `pin` | Set the 4-digit Sharet PIN (first time). |
| GET | `orders/{uuid}` | One payment and its status (poll after confirm). |

**Money calls** (need `Idempotency-Key`, 30 a minute, refused with 423 while the ledger is frozen):

| Method | Path | Body |
|---|---|---|
| POST | `send/sharet` | `to`, `amount`, `pin` |
| POST | `quote` | `phone`, `amount` → fee, excise, total, order uuid |
| POST | `orders/{uuid}/confirm` | `pin` |
| POST | `add-money` | `amount` (M-PESA prompt on the user's own phone) |

## Idempotency

- No key → `428`. Same key + same body → the first successful answer again, with `Idempotent-Replay: true`.
- Same key, different body → `409 idempotency_key_reused`; first call still running → `409 in_progress` (retry).
- Refusals (any 4xx/5xx) are not remembered, so fix the input (e.g. wrong PIN) and retry with the same key.
- The PIN is left out of the body comparison.

## Tokens

Stored hashed (`device_tokens`), tied to the device id, 90 days sliding, revoked on sign-out, on a new sign-in from
the same phone, or from the devices list. A blocked user's tokens stop working at once.

Tests: `tests/Feature/Mobile/MobileApiTest.php`. App: `~/mobile/sharet`.

## Android download (`/app/android`)

The APK is served from `/home/sharet.africa/downloads/android/` (config `mobile.android_dir`), outside the release
folders, so website deploys and rollbacks never touch it.

- `GET /app/android` downloads the 64-bit APK (most phones); `/app/android/armv7` downloads the build for older 32-bit phones.
- The homepage ("Get the Android app") and footer ("Android app") show the link only once an APK is uploaded.
- `GET /api/mobile/v1/config` returns `android: {version, build, url}`, so the app can tell people about updates.

**Every app update:** bump `version:` in `~/mobile/sharet/pubspec.yaml` (the `+N` build number must go up), then
run `~/mobile/sharet/scripts/release-android.sh`. It builds signed APKs, uploads them with `android.json`, keeps
the previous release and checks the live link. No website deploy is needed.

The release key is in `~/mobile/sharet-keys/` (never in git). **Back it up**: without it, no update can ever be
installed over the current app.

## Business (Phase 2)

A person acts for a company wallet through `business_members` (owner, maker, checker, viewer); the person who
registered the business is its owner. Code: `app/Business/*`, `app/Http/Controllers/Mobile/BusinessController.php`.
Figures: `config/business.php`.

| Method | Path | Who | Notes |
|---|---|---|---|
| GET | `business` | anyone | `{business: null}` when on no team; else name, Sharet ID, balance, role, limit, batches waiting, what you can do. |
| GET | `business/batches?status=` | team | Newest first, 20 a page. |
| POST | `business/batches` | owner, maker | `name` + `lines: [{name, to: {type, phone…}, amount}]` or `csv` ("name, number or account, amount"; `@name`, `SH-…`, `247247#ACC`, `till 123456`, `kcb:0123…`). Priced from the business tariff, flags duplicates and new payees. Nothing moves. |
| GET | `business/batches/{id}` · `/report` | team | Lines, status, references; the report is CSV. |
| POST | `business/batches/{id}/repeat` | owner, maker | Same lines as a new batch (`name`). |
| POST | `business/batches/{id}/reject` · `/cancel` | checker, owner · maker, owner | Reject needs a `reason`. |
| GET | `business/payees` | owner, maker | Everyone paid before. |
| GET/POST/PATCH/DELETE | `business/team[/{id}]` | owner (changes, with `pin`) | `who` (phone, @name or email), `role`, `approval_limit`. |
| GET | `business/statement?month=YYYY-MM[&format=csv]` | team (viewers too) | In, out, fees; both references per line. |

**Money:** `POST business/batches/{id}/approve` (`pin`, Idempotency-Key). Never the maker; within the checker's limit;
above `business.two_checkers_above` two different checkers; a batch with new payees waits `new_payee_hours` unless the
owner approves. The last approval pays every line as its own order; a failed line returns to the wallet in full.

## My businesses (v2.29)

Everyone starts personal. A verified person adds businesses, switches between them and funds them. The current context is
`users.company_id` (null = Personal); every Business/Trade/Merchant endpoint acts on it (Team::membership follows it).
All need the device token. 403 `not_a_member` when the business is not theirs.

- `GET /api/mobile/v1/businesses` ->
  `{current: {id,name,type,role,verified,handle,sharet_id,balance,current:true}|null, personal: {name,balance,current}, businesses: [{id,name,type,role,verified,handle,sharet_id,balance,current}], types: [{key,label}], can_add, cannot_add_reason}`.
  Show "Personal" plus `businesses`; `current` is the badge ("Business" + name) for the header. `types` keys: `sole_proprietor|partnership|limited_company|merchant`.
- `POST /api/mobile/v1/businesses` `{name, type}` -> 201 `{business: {...as above}, next: "verify_business", message}`; the person is its owner and is switched into it. 422 `errors.owner` when not personally verified; 422 `errors.type|name`. Then send them to Business settings on the web (KYB) for details and documents.
- `POST /api/mobile/v1/businesses/{id}/switch` (`id` = company id, `0` or `personal` for Personal) -> 200 the same body as GET plus `message`; 403 `not_a_member`.
- `GET /api/mobile/v1/businesses/{id}/fund` -> `{business: {id,name,role,verified,handle,balance}, personal_balance, account_number: {paybill,account,formatted}|null, can: {mpesa, move_in, move_out}}`.
- Money (Idempotency-Key, ledger freeze), all 201 `{order, message}`:
  - `POST /api/mobile/v1/businesses/{id}/fund/mpesa` `{amount}`: M-PESA prompt to the owner's phone, credited to the business wallet (businesses pay the money-in charge). Roles owner/maker/checker; business must be verified.
  - `POST /api/mobile/v1/businesses/{id}/fund/move-in` `{amount, pin}`: personal wallet to business wallet, free and instant. Roles owner/maker/checker.
  - `POST /api/mobile/v1/businesses/{id}/fund/move-out` `{amount, pin}`: business wallet to the owner's personal wallet. Owner only, inside their approval limit (403 `over_approval_limit`) and at most business.two_checkers_above (403 `needs_two_approvers`: use a payment batch).
  - Use a UUID as the Idempotency-Key: it is also the order id, so a replay can never post twice.

## Trade (Phase 2)

Code: `app/Trade/*`, `app/Http/Controllers/Mobile/TradeController.php`.

| Method | Path | Notes |
|---|---|---|
| GET | `trade` | `to_pay`, `to_invoice`, `orders`, `finance` (off), `abroad` (not available). |
| POST | `trade/orders` | LPO: `supplier` (Sharet ID or @name of a **verified** business), `items`, `amount`, `terms` (on_delivery, 30_days, 60_days). |
| POST | `trade/orders/{id}/invoice` · `/decline` · `/cancel` | Supplier invoices (`number`, `amount` ≤ LPO, `due`) or declines (`reason`); importer cancels. |
| POST | `trade/orders/{id}/finance` | `409 not_available` until lender agreements and a credit licence check exist. |
| POST | `trade/fx-quotes` | `currency` (USD, UGX, TZS, RWF), `amount` (supplier's currency), `supplier_name`, `country`, `invoice_reference` → KES cost at today's reference + markup, locked `fx.quote_minutes`. Fiat only. |

**Money:** `POST trade/orders/{id}/pay` (`pin`): owner, or a checker who didn't raise the LPO; wallet to wallet with
"Invoice N · LPO N" on the payment. `POST trade/fx-quotes/{id}/pay` always answers `409 not_available` (no partner
abroad yet) or `409 quote_expired`; nothing is taken.

Tests: `tests/Feature/Business/BusinessAppTest.php`, `tests/Feature/Trade/TradeAppTest.php`.

## Merchant and cashier (Phase 2)

**Owner** (signed in as usual, the shop's owner only; otherwise `403 no_shop`), prefix `merchant/`:

| Method | Path | Notes |
|---|---|---|
| GET | `merchant` | `shop` (null if none), today's sales / fees / net, balance, recent sales, refunds waiting, tills |
| POST | `merchant/setup` | `name`, `kra_pin` → creates the shop (verified personal accounts only); takes money once Sharet verifies it |
| GET | `merchant/get-paid` | Account number on Sharet's paybill and the counter QR payload |
| GET | `merchant/sales?day=&till=` | A day's sales and totals |
| GET | `merchant/sales/{uuid}` · POST `…/cancel` | One sale with its refunds |
| POST | `merchant/charges` | `amount`, `method` (`mpesa` + `phone` · `link` + `description` · `qr`) |
| GET | `merchant/refunds` | `waiting` and `done` |
| POST | `merchant/refunds/{uuid}/approve` | `pin` · POST `…/decline` |
| POST | `merchant/sales/{uuid}/refund` | `amount`, `reason`, `pin`: refund directly |
| GET/POST | `merchant/team` | Tills; add a cashier `name`, `phone` → `code` (also by SMS) |
| POST | `merchant/tills/{n}/{pause\|resume\|remove\|code\|close}` | |
| GET/POST | `merchant/settlement` | `mode` (`keep`/`bank`/`mpesa`), `bank`, `account`, `phone`, `settle_at`, `pin` |

**Cashier** (shop phone: `Authorization: Bearer <till token>` + `X-Device-Id`), prefix `cashier/`:

| Method | Path | Notes |
|---|---|---|
| POST | `cashier/link` | Public. `phone`, `code`, `pin`, `pin_confirmation`, `device_id` → `201 {token, till}` |
| GET | `cashier/me` | Shop, till, cashier, `open` (PIN entered this shift) |
| POST | `cashier/sign-in` · `sign-out` · `unlink` | `pin` opens the till (`401 till_locked` until then; `403 till_paused`) |
| POST | `cashier/charges` | `amount`, `method` (`mpesa` + `phone`, or `qr` → `pay_url` to show as a QR) |
| GET | `cashier/sales/{uuid}` | Poll while waiting: `pending` → `paid` / `failed` |
| POST | `cashier/sales/{uuid}/{cancel\|receipt\|refund}` | refund: `reason`, optional `amount` (asks the owner) |
| GET | `cashier/today` | This till's sales since its last close, refunds asked, today's totals |
| POST | `cashier/close` | End of day for this till; locks the phone |

Money calls (need `Idempotency-Key`): `merchant/charges`, `merchant/refunds/{uuid}/approve`, `merchant/sales/{uuid}/refund`, `cashier/charges`. Tests: `tests/Feature/Mobile/MerchantCashierTest.php`.

## Scheduled and budgets (v2.32)

All under `/api/mobile/v1` with the device token. Money routes (Idempotency-Key header, ledger freeze) are marked **money**. Amounts are strings like `"15,000.00"` (KES, whole shillings in); `*_cents` fields are integers. Dates are Africa/Nairobi.

### Tag and category on every payment
- `POST quote` (and the web `pay/quote`, `pay/transfer`) accept optional `tag` (`personal|business`) and `category` (Payees categories). Default: the saved payee's, else what the person chose last time for that destination, else Business for business-lane people.
- Every order in `present()` (activity, orders/{uuid}, receipts) now has `tag`, `category` and `taggable` (true for the person's own outgoing payments).
- `PATCH orders/{uuid}/tag` `{tag?, category?, always?}` -> `{order, message}`. `always: true` also tags the saved payee (created if missing). 404 for orders that are not the person's own outgoing payments; 422 with neither field.

### Activity filters and Business statement
- `GET activity?tag=personal|business&category=Rent&from=2026-12-01&to=2026-12-31` (any combination; Personal also includes money in). Failed rows keep their `flow: none` styling data.
- `GET statements/business?from=&to=&format=csv|pdf|json` (or `month=2026-12`; default this month; max 13 months, else 422). Business-tagged payments that went through: date, payee, what for, amount, fee on its own column, total, Sharet reference, M-PESA/bank reference. `csv`/`pdf` download; `json` -> `{from, to, count, data[]}`.
- Web: Activity (`/pay`) has All/Personal/Business, category, date range and an Export button (`/pay/statement/business`).

### Payee detail
- `GET payees/{id}` -> the payee (as `GET payees`) plus `month_total`, `year_total`, `history[]` (`uuid, date, amount, signed, tag, category, url`, newest first, up to 50) and `schedules[]`. 404 if not theirs.
- `DELETE payees/{id}`: if the payee has active or paused schedules -> `409 {error: "has_schedules", message, schedules[]}`; repeat with `?cancel_schedules=1` (or JSON `cancel_schedules: true`) to delete it and end them. History stays (the schedule keeps the payee's name).
- Web page: `/payees/{id}` (Send, Edit, Pin, Make recurring -> `/pay/scheduled?payee={id}`, Delete).

### Scheduled payments
Schedule object: `{id, payee_id, payee, initials, subtitle, amount, amount_cents, tag, category, frequency, interval, day, frequency_label, start_date, end:{mode,after,date}, mode, mode_label, status, paused_reason, next_date, next_label, days_until, failure_count}`.
`frequency`: `once | weekly | every_n_weeks (interval 2-12) | monthly_day (day 1-31; 29-31 mean the last day of a shorter month) | last_day_of_month`. `end.mode`: `never | after_n (end_after) | on_date (end_date)`. `mode`: `auto_pay | remind_me`. `status`: `active | paused | ended`; `paused_reason`: `user | account_restricted`.

| Method | Path | Notes |
|---|---|---|
| GET | `scheduled` | `{data: [schedule], upcoming: {...}, categories}` (active and paused). |
| GET | `scheduled/upcoming?days=30` | `{days, items[{schedule, date, label, amount, amount_cents}], count, total, total_cents, balance, short_by (null when covered), short_by_cents, short_note}`. Balance is the available balance (excludes Savings). |
| **POST** | `scheduled` | **money**. `payee_id, amount, frequency, interval?, day?, start_date, end_mode?, end_after?, end_date?, mode, tag?, category?, pin`. `pin` is required for `auto_pay` (checked once, never stored; only that it was approved is kept). 201 `{schedule, message}`; 422 `errors.pin|start_date|amount|...`. Start today or later. |
| **PATCH** | `scheduled/{id}` | **money**. Any of the fields above; changing an auto-pay's payee/amount (or switching to auto-pay) needs `pin` again. |
| POST | `scheduled/{id}/pause` · `resume` · `skip` | `skip` = this date only. `resume` is refused (422) while the account is restricted. |
| DELETE | `scheduled/{id}` | Cancels (status `ended`). |

What the server does (`schedules:run`, every 15 minutes, idempotent):
- **Auto-pay** at 08:00 on the date: a normal wallet payment (quote + confirm: limits, AML, fees, freeze apply). One run per (schedule, date) is enforced by a unique key, so it can never pay twice. Short balance: nothing is paid; retries at 18:00 and 08:00 next morning (3 tries), then the run is `missed` and the person is told by SMS and email.
- **Remind me** on the date: SMS and email with a link `GET /pay/scheduled/{id}/open` (web) that opens Home's money panel prefilled; they pay with their PIN.
- **Day-before notice** (08:00-21:00, once): "KES 15,000 rent to Landlord tomorrow. Balance KES 9,200. Add KES 5,800 so it goes through." No messages 21:00-08:00.
- A frozen, disabled or unverified account: every schedule is paused (`paused_reason: account_restricted`) and the person is told once.

### Budgets and Savings
Budget object: `{id, kind: fun|monthly|business|savings, name, amount, amount_cents, categories, percent, state: ok|amber|red, text}`; spending kinds add `spent, spent_cents, remaining, over_by`; `savings` adds `target, saved_this_month, pot, pot_cents, streak, round_ups, rhythm`. Amber from 80%, red from 100%. Budgets never block a payment; one message at 80% and one at 100% each month.
Counting: Monthly = every Personal payment; Business = every Business payment; Fun = Personal payments in its categories (default Food, Transport, Other); categories can be changed per budget. A payment's own tag/category wins, else its payee's.

| Method | Path | Notes |
|---|---|---|
| GET | `budgets` | `{month, month_label, days_left, budgets[4], note, recap_available}`. Seeds suggested defaults the first time (shaped by last month's spending). |
| GET | `budgets/summary` | For Home: `{available, available_cents, savings (null if 0), savings_cents, savings_line ("+ KES 3,000 in Savings"), rings[{kind,name,percent,state}], next_scheduled: {id,payee,amount,date,days_until,mode,text}|null}`. |
| PATCH | `budgets/{fun\|monthly\|business\|savings}` | `amount` (limit; for savings the monthly target), `name`, `categories[]` (spending budgets), `rhythm`, `round_ups` (savings). Returns the overview. |
| GET | `budgets/savings` | Budget fields plus `moves[]` (`direction, amount, signed, source: manual\|roundup, date`), `next_reminder`, `note`. |
| **POST** | `budgets/savings/add` | **money**. `{amount, pin}` wallet -> pot, 201 `{message, pot, wallet}`. 422 if the wallet is short or the PIN is wrong. |
| **POST** | `budgets/savings/withdraw` | **money**. `{amount, pin}` pot -> wallet, free, any time. 422 if more than the pot holds. |
| POST | `budgets/savings/round-ups` | `{enabled: bool}`. Rounds each wallet payment up to the next KES 10 into Savings (default off). |
| POST | `budgets/savings/reminders` | `{rhythm: weekly\|monthly\|off}`. At most one reminder a day, none 21:00-08:00, none once this month's target is met. |
| GET | `budgets/recap?month=2026-11` | Default last month: `{month, month_label, spent, payments, vs_last_month:{cents,text}, top_categories[], budgets_on_track, budgets_total, saved, streak}`. Shown on the 1st. |

The Savings pot is real, ring-fenced money (ledger account 2120, journal Dr wallet / Cr savings). **The wallet balance everywhere (`me.wallet.balance`, `GET budgets/summary.available`, payments) excludes it**, so no payment can spend it. Show it as "+ KES X in Savings" under the balance.

Tests: `tests/Feature/Mobile/ScheduledBudgetsApiTest.php`, `tests/Feature/Schedules/SchedulesTest.php`, `tests/Feature/Budgets/BudgetsTest.php`.

## v2.33: For a business, and fingerprint for Savings and Scheduled

### Paying for Personal or a business
`for` is `"personal"` or a company id (number or string) of a business the person belongs to (any role, from `GET businesses`). A business they are not in: `403`; anything else: `422 errors.for`. Business = `tag: "business"` plus `for_company_id`; Personal = `tag: "personal"`.
- `POST quote` (and web `pay/quote`, `pay/transfer`) accept optional `for`. Default: the payee's saved `for`, else the last choice for that destination, else Personal (business-lane people default to Business with no specific business). `for` wins over `tag`.
- Every order (`present()`: activity, orders/{uuid}, receipts, quote and confirm responses) carries `for: {id, name} | null` next to `tag`. A business the person has since left reads as `null`.
- `PATCH orders/{uuid}/tag` accepts `for` (with or without `tag`, `category`, `always`). `always: true` stores it on the payee as its default. Works on a still-quoted order, so the app can tag after the review step and before confirm.
- Payees: `payees` / `payees/{id}` carry `for_company_id` and `for: {id, name}|null`; `POST/PATCH payees` accept `for`. Scheduled payments carry `for` too (accepted on create/update; default the payee's).
- `GET activity?for=<company_id>` shows payments for that business only (others: `403`). `for=personal` is ignored (use `tag=personal`).
- `GET statements/business?company=<company_id>` is that business only (`403` if not theirs); without `company` it is every Business payment, as before. Each row has `for` (the business name).
- The Business budget counts payments for any business.

### Fingerprint on Savings and Scheduled
Same approval as a payment (`confirm`): send `biometric: true` and no `pin`. The server accepts it when this device has the phone lock on (daily cap `mobile.phone_lock_daily_max`) or, on older settings, a quick-pay limit (a single amount within the limit, three times the limit a day). Otherwise `422 errors.pin` ("Use your Sharet PIN for this payment") and the app asks for the PIN, which is unchanged.
- `POST budgets/savings/add` and `POST budgets/savings/withdraw`: `pin` is now optional; send `biometric: true` instead within the limit. Counted by the amount moved.
- `POST scheduled` (auto-pay) and `PATCH scheduled/{id}` when it changes an auto-pay's payee, amount or switches to auto-pay: same. Counted by the per-payment amount. Remind-me needs neither.
- Responses add `approved_with: "pin" | "phone_lock" | "quick_pay"` (schedules: `null` when nothing needed approval). `GET me` already tells the app `phone_lock` and `quick_pay_limit` for this device. The server never receives or stores a fingerprint; the method used is logged.

