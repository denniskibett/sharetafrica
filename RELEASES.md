# Sharet releases

Every deploy is a version: `VERSION` holds the number, this file says what it changes, and `scripts/deploy.sh`
tags it `v<version>` in git once it is live. To put an older version back:

    scripts/deploy.sh --rollback-to v2.26.0

That is a full deploy of that version's code: a database and files backup first, then the same checks. Code goes
back; the database stays as it is (migrations only add, so older code runs on it). Where a version's notes say
**DB restore needed to roll back past it**, also restore the database from the backup named in
`/home/sharet.africa/releases/VERSIONS.log` on the server.

## v2.27.0 (in progress)
- Versioned deploys: `VERSION`, this file, git tags, `--rollback-to <tag>`, and `releases/VERSIONS.log` on the
  server. The code shipped is a frozen copy of the commit, never the working folder.
- Card money pays Sharet's 0.5% when it leaves (personal card top-ups land in full). Adds `users.card_funded`
  (rolling back past this is safe: older code ignores the column).

## v2.26.0 (19 Dec 2026, baseline)
Everything live on 19 Dec 2026 12:26: free personal top-ups on every rail (businesses still pay), the Cloud9
account-number deposit fix and `cloud9:credit-deposit`, the funding safeguard on Payment rails, account-number
credits texted to the holder, admin P0 fixes (lists explain why they did not load, sign-ups chart, funnel, waiting
times, SLA wording, stat-card skeletons, AML form), the per-business API server allow-list, Airtel payouts, staff
two-step sign-in, SMS email fallback.
