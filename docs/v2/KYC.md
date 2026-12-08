# Verification (KYC) and ID reading

Levels live in `App\Support\Kyc` (details encrypted in `users.kyc`, photos on the private disk under `kyc/{user}`).

| Level | Needs | Unlocks |
|---|---|---|
| none | — | looking around; no money moves |
| **basic ("Verified")** | name, M-PESA number, ID front and back (a passport has no back), selfies centre / left / right | send, receive, withdraw at basic limits (`config/pricing.php`) |
| standard ("Bank grade") | basic + ID details, KRA PIN, address, work and income, next of kin, PEP answer, signature | higher limits, loans, cards, trade, registering a business |

The level is worked out from what is on file (`Kyc::refreshLevel`), never set by hand. Uploading the last photo
returns `verified: true` and the dashboard banner disappears.

## Reading the ID instead of typing it

When an ID photo is uploaded, `Kyc::storeDocument` asks the `IdReader` (integrations side) what the photo says and
fills any empty details: full name, ID number, date of birth, sex. What was read is kept under `id_read` so staff can
compare it with what the customer later edits.

- `App\Integrations\Contracts\IdReader`: the contract, so a KYC provider (Smile ID, an IPRS lookup) can replace it.
- `IdReader\TesseractIdReader`: OCR with the `tesseract` binary, then `IdReader\KenyanIdText` pulls out the fields:
  the labelled front ("ID NUMBER", "FULL NAMES", "DATE OF BIRTH", "SEX"; Maisha cards' "SURNAME" / "GIVEN NAMES") and
  the machine-readable lines on the back (`IDKYA…`). Only confident matches are returned.
- `IdReader\NullIdReader`: used when `ID_READER=none` or tesseract is missing; nothing is read, the customer types.
- Settings: `ID_READER` (`tesseract` | `none`), `TESSERACT_PATH`. Tests force `none` (phpunit.xml).

Tesseract is installed on the development machine but **not on the server**, so live runs with `ID_READER=none` for now.

Tests: `tests/Unit/KenyanIdTextTest.php` (front, back, unsure text) and the verification test in
`tests/Feature/VerificationAndIntegrationsTest.php` (photos verify, details filled from a fake reader).

## Second reading by Claude (staff only, advice only)

On a person's page (Administration › Verifications › the person), staff can press **Read with Claude**. Claude
(Anthropic, `App\Integrations\Claude\DocumentReader`) reads the ID front and back and shows, next to the automatic
checks: name on the account vs the card, ID number and date of birth on file vs the card, and anything that looks
edited, cut off or inconsistent. The result is kept under `kyc.assist` with who asked and when.

- **It never decides.** Claude does not approve, reject, change the details on file or the level; it is not one of the
  automatic checks. Staff still press Approve or Reject (`Kyc::decide`).
- **Photos go to Anthropic only when staff press the button.** Nothing is sent on upload.
- **Settings:** Integrations › Claude (Anthropic), platform only (encrypted key, never in .env), model
  from the card, else `ANTHROPIC_MODEL` (default `claude-sonnet-5-5`). Off until a key is saved.
- Tests: `tests/Feature/Integrations/ClaudeTest.php` (Anthropic faked with `Http::fake`).

## KYC for every account (8 Dec)

`App\Support\KycRules`, settings in `config/kyc.php`.

- **Staff are verified like customers** (support, operations, techie; super admins and sys admins are exempt, you decided 8 Dec). Until `KYC_STAFF_FROM` (15 Dec 2026) an unverified staff member sees a
  reminder; from then staff pages (routes behind a permission or role check) send them to their own verification
  (`StaffVerified` middleware). Verifications and a person's page stay open so the review queue never stops.
- **Overdue reviews alert staff.** A personal verification, a complete business verification or a sandbox request
  waiting more than `KYC_OVERDUE_HOURS` (24) is listed in red on Verifications, and `kyc:overdue` (hourly) emails staff
  with `admin.users` once a day per case.
- **Reminders to verify** (`kyc:remind`, daily 10:00): invited, in-progress or active people with no verification get
  up to three (at once, then 2 and 4 days later) by SMS, and by email when the email is verified. **Off until an admin
  reads the wording on Verifications and switches them on** (System `kyc.reminders`).
- **Every account has a role:** `php artisan users:fix-roles` lists accounts with none, `--apply` gives waiting_list
  (waiting, invited, part-way) or the chosen kind for active accounts (individual by default).

## Business sandbox

`App\Sandbox\Sandbox`. A duplicate of every table in its own database (connection `sandbox`, SQLite file
`storage/app/sandbox/sandbox.sqlite`, `php artisan sandbox:migrate`, run by deploy). Inside it the real engine runs
(orders, ledger, fees, AML) on the simulator with play money; SMS, email and outside calls are blocked, and nothing
live is read as money or written. A business gets it after **full KYB and the owner's verification**, when it asks
in Business › Sandbox and **staff open it** in Administration › Businesses (logged; closing needs a reason).
Test numbers: ending 0000 fails, 9999 answers late. Test @names: test.landlord, test.agent, test.supplier.
