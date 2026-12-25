# Sharet releases

Every deploy is a version: `VERSION` holds the number, this file says what it changes, and `scripts/deploy.sh`
tags it `v<version>` in git once it is live. To put an older version back:

    scripts/deploy.sh --rollback-to v2.26.0

That is a full deploy of that version's code: a database and files backup first, then the same checks. Code goes
back; the database stays as it is (migrations only add, so older code runs on it). Where a version's notes say
**DB restore needed to roll back past it**, also restore the database from the backup named in
`/home/sharet.africa/releases/VERSIONS.log` on the server.

## v2.34.0 (25 Dec 2026)
- Christmas greeting to every user: `emails:christmas` counts verified people, `--test=<email>` sends one sample, `--send` sends (200 a
  run, 20 a minute; run again for the rest). Skips business wallet accounts, rejected, suspended, frozen and switched-off
  accounts, and anyone who unsubscribed. Nobody gets it twice. Shown on Administration › Email designs.
- Unsubscribe link and mail-app button in greetings (`/unsubscribe/user/{id}`, signed). Account emails still go.
- Greetings calendar: 28 public holidays, special days and company days with their wording, at Administration › Greetings.
  `emails:greeting` lists them; `emails:greeting <key>` counts, `--test=<email>`, `--send` (only on the day, unless `--any-day`).
- Who was sent each greeting and who viewed it, from a 1x1 picture in the email (approximate).
- Migrations (additive, rollback safe): `email_opt_outs`, `greeting_sends`, `greeting_occasions`.

## v2.33.0 (21 Dec 2026)
- Home budget rings say what they mean: `budgets/summary` adds `month_label`, `days_left`, and per ring `set` and a
  short `line` ("KES 6,500 left", "KES 200 over", "KES 1,000 saved", or "Set" when no limit). App 1.8.1 shows them.
- Tag payments to a business so funds are never mixed: every outgoing payment is FOR Personal or one of the payer's
  businesses (`for_company_id`). Chosen at quote (web money panel "For" selector above Pay/Continue; app `for`), else the
  payee's "Usually for", else the last choice for that destination, else Personal. Re-tag from Activity (with "always"),
  Activity filter chips per business, Business statement per business (`company=`), payee edit "Usually for". A business
  the person does not belong to is refused (403). The Business budget still counts payments for any business.
- Fingerprint for Savings and Scheduled: add/withdraw Savings and creating or changing an auto-pay now accept the same
  approval as a payment (the phone's fingerprint/lock, or quick pay, within the device's limit; send `biometric: true`
  and no `pin`), otherwise the PIN as before. Nothing biometric is stored; the method (pin, phone_lock, quick_pay) is
  logged and returned as `approved_with`.
- For the Android app: docs/v2/MOBILE-API.md, "v2.33".
- Migration (additive, rollback safe): nullable `for_company_id` on `ramp_orders`, `payees`, `scheduled_payments`.

## v2.32.0 (20 Dec 2026)
- Scheduled payments: Auto-pay (PIN once, pays at 08:00 Nairobi through the normal wallet pipeline; short balance tries
  18:00 and next 08:00 then marks the run missed and tells the person) or Remind me (SMS and email with a link that
  opens the money panel). Day-before notice by SMS and email (08:00-21:00 only), skip once, pause, last-day-of-month and
  day 31, frozen or restricted accounts pause every schedule. New page `/pay/scheduled`; job `schedules:run` every 15
  minutes (idempotent; one run per schedule and date, enforced by a unique key).
- Budgets: Fun, Monthly, Business (amber at 80%, red over, one message each, never blocks a payment) and a real Savings
  pot: ring-fenced ledger money (new customer account 2120, counted as owed to customers in the safeguarding check).
  The wallet balance everywhere excludes the pot, so payments cannot spend it. Add and withdraw need the PIN; round-ups
  (off by default), reminder rhythm, streak and month-end recap. New page `/budgets`; `GET /budgets/summary` for Home.
- Every outgoing payment carries Personal/Business and what for (from the payee, or the last choice, or chosen);
  re-tag from Activity (with "always tag this payee"); Activity filters (Personal/Business, category, dates); Business
  statement export (CSV and PDF, fee on its own column, Sharet and network references); payee detail page; deleting a
  payee asks about its schedules.
- For the Android app (next release): see docs/v2/MOBILE-API.md, "Scheduled and budgets (v2.32)". Home's web files are
  untouched: Home can read `GET /budgets/summary`.
- Migrations (all additive): `ramp_orders.tag` and `ramp_orders.category` (nullable); tables `scheduled_payments`,
  `scheduled_payment_runs`, `budgets`, `savings_moves`. No existing data is changed.
- Rolling back to v2.31.0: the new tables and columns are ignored by older code, so no restore is needed for the code
  itself. BUT any money people have put in Savings sits in ledger account 2120, which v2.31.0 does not show in a
  wallet balance (it would look as if that money had left the wallet) and the older safeguarding check does not count.
  Before rolling back, ask everyone with savings to withdraw (or journal each pot back to its wallet: Dr 2120 / Cr 2100),
  otherwise restore the database from the pre-deploy backup in VERSIONS.log (losing what happened since).
## v2.31.1 (19 Dec 2026)
- Audit fixes: the Transactions page stat cards no longer cut the amounts off on a phone (KES 19,873.00 was shown as
  "19,87..."); the Send panel no longer lists a saved payee twice (under "Your payees" and again under "Recent"); the
  panel opens without a focus ring on its Back/Close button; the "Your businesses" card on Home keeps its title on one
  line on a phone; Profile shows "Personal" instead of "Not chosen" for a personal account; Support staff no longer see
  a Reconciliation menu item that answers 403.
- Faster: the transactions list read each payment's M-PESA reference with its own query (one per row) and now reads
  them in one; the system settings are read once per request instead of several times (the cache is the database).
- Local only, inert in production: `php artisan dev:seed-roles` (one user per role, refuses outside APP_ENV=local) and a
  passwordless "log in as" / Switch role page at /dev/roles, registered only in local and answering 404 unless
  APP_ENV=local and DEV_LOGIN=true. Tests prove it is a 404 and the "Switch role" link is absent otherwise.

## v2.31.0 (19 Dec 2026)
- The web Home is rebuilt to the approved design: "Habari, <name>", an ink balance card (eye to hide, @name and
  Paybill / Account chips that copy, Add money / Send or pay / Request / Withdraw), a "This month" card with a
  Statement button, a "Pay again" row of saved payees, and a Recent payments table with the Sharet and M-PESA/bank
  references (cards on phones). Inside a business the card shows that business's own wallet, name and Business badge,
  and no personal figures. No database changes, so rolling back is safe.

## v2.30.1 (19 Dec 2026)
- The app's update notice carries each APK's sha256 (and the 32-bit file), so the app checks what it downloaded and
  fetches a damaged or leftover file again instead of Android's "problem parsing the package". No database changes.

## v2.30.0 (19 Dec 2026)
- FX from Cloud9 (FX_BASE=cloud9 on live): a dollar costs Cloud9's price + KES 1.30 and sells for Cloud9's price − KES 2.00
  (config fx.cloud9_fixed_kes). Dollar payments no longer pause when today's reference rate is missing: it falls back
  to Cloud9's mid-rate.
- The CBK website blocks automated requests (307 to nowhere): fx:cbk now records Cloud9's mid-rate for the day instead
  of failing three times a day.
- Outside Kenya the Home rate line says "Kenya rate: USD 1 = KES … · TZS rates coming soon" (it read like their own
  shilling's rate).
- No database changes: rolling back to v2.29.0 needs no restore (then set FX_BASE back to cbk in .env).

## v2.29.0 (19 Dec 2026)
- My businesses: everyone signs up and verifies as a personal account (the lane question is gone from sign-up). "Add a
  business" (Home, Profile, account menu) takes a name and a type and creates the business with its own wallet and
  makes the person its owner, then leads into business verification; a person can add several.
- Switcher at the top of every page: Personal or any business you belong to, with "Business" and the name always
  shown. Fund a business by M-PESA from the owner's phone (the business pays money-in charges) or move money
  from the personal wallet (free, PIN); owners can move it back, inside their approval limit.
- For the Android app (next release): /api/mobile/v1/businesses (see docs/v2/MOBILE-API.md).
- Developer access is now a link in the account menu, not a sign-up choice; applying no longer replaces your roles.
- No migrations. Rolling back to v2.28.0 is safe without a database restore (the businesses and members created stay
  as ordinary rows older code already reads).

## v2.28.0 (19 Dec 2026)
- Saved payees on the web: "Your payees" in Send (search, pinned first, name first and number second, bank and biller
  logos where we have them, brand-coloured initials otherwise), "Save as…" after a payment (what for, Personal or
  Business), pin and remove; Recent shows saved names. Adds the `payees` table.
- For the Android app (next release): /api/mobile/v1/payees and /api/mobile/v1/kyc (verify from the app with the same
  photos and checks as the web).
- Verification photos are stored upright from the phone's orientation tag (sideways IDs could not be read); the
  untouched original is kept beside it.
- Every email's footer offers the Android test app.
- Rolling back to v2.27.0 is safe without a database restore (the new table is only read by this version).

## v2.27.0 (19 Dec 2026)
- Versioned deploys: `VERSION`, this file, git tags, `--rollback-to <tag>`, and `releases/VERSIONS.log` on the
  server. The code shipped is a frozen copy of the commit, never the working folder.
- Card money pays Sharet's 0.5% when it leaves (personal card top-ups land in full). Adds `users.card_funded`
  (rolling back past this is safe: older code ignores the column).
- Add money: renamed from "Receive money"; "M-PESA menu or your bank app" with steps for both; card top-ups hidden
  and refused until Integrations › Cloud9 › Card top-ups is On (Cloud9 has not enabled cards on the live account).
- Admin person page reads the ledger (balance and every payment, @name transfers included).
- Customer app: the balance shows at once (no count-up through passing amounts), "This month" fits a phone, failed
  payments show grey with no + or − and their state.
- Rolling back to v2.26.0 is safe without a database restore.

## v2.26.0 (19 Dec 2026, baseline)
Everything live on 19 Dec 2026 12:26: free personal top-ups on every rail (businesses still pay), the Cloud9
account-number deposit fix and `cloud9:credit-deposit`, the funding safeguard on Payment rails, account-number
credits texted to the holder, admin P0 fixes (lists explain why they did not load, sign-ups chart, funnel, waiting
times, SLA wording, stat-card skeletons, AML form), the per-business API server allow-list, Airtel payouts, staff
two-step sign-in, SMS email fallback.
