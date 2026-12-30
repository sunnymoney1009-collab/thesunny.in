# Marketing SaaS M3: rulings and carry-over items

Branch: marketing-saas. M3 commits run from 37ab42f (the plan) to b10ce2f. At b10ce2f the suites gave PHP 852 passed and node 147 passed.
Plan: docs/superpowers/plans/2026-12-28-marketing-saas-m3-credits.md.

## Rulings made during execution
Each ruling is followed by its cost if wrong.

- **Trial plan row.**
  - The Free/trial plan (is_trial_plan=1, active=0) is seeded after the empty-plans check, so a fresh database still gets Monthly and Yearly.
  - Plan-count assertions in db_test and admin_test went up by 1.
  - Cost if wrong: Monthly and Yearly would be missing on fresh installs.
- **Tests with 2 sites.** These tests give the member a paid plan through `mkt_test_plan()`, because the trial plan allows 1 website. This only affects test setup.
- **Grants.**
  - `mkt_grant_now` grants credits only when the plan includes marketing-agent.
  - The 30-day grant period is anchored at the first grant.
  - `mkt_video_month` = 0 means no videos at all. Cost if wrong: the admin has to set a number for each marketing plan.
  - The video reset date is `mkt_grant_at` + 30 days, shown in IST.
- **Platform cap.**
  - A member's budget check stops only when the platform has spent at least the cap (₹10000 a month). The estimate of the next call is ignored. Cost if wrong: one call can go slightly over the cap.
  - A BudgetException in a member job sends no budget mail. Mail for members waits for M4.
  - `mkt_platform_setting` returns the default when the ws0 path is `:memory:`. This only happens in tests.
- **Credit packs.** GET packs uses the validated `mkt_credit_packs()` list, the same list that credits-order indexes.
- **Cache-busters.**
  - admin.js is at v=21.1. master already uses 22 for other assets, so the version needs a one-line check at merge.
  - mkt.js is at 21.6, and the site.test.js pins moved with it.
  - The pages are generated: change V in build.js and run `node build.js`.
- **Wording.** The limits label is "Social profiles", because site.test.js bans "Social accounts" in mkt.js.
- **Holds (final fix wave).**
  - Settle runs before any job status change.
  - Holds still open are swept at worker start.
  - A reversal row with the note prefix 'hold settled' (the `MKT_HOLD_SETTLED` constant), on the exact `:rev` ref with kind='refund', marks a run as charged. Admin notes cannot fake it, because they use kind='admin' and a random ref.
  - A done job with an unsettled hold has its hold returned at start, and an `ADMIN:` line is logged.
- **Admin notes.** Members see "Adjusted by thesunny.in" in place of the admin's note.

## Open (parked, not fixed in M3)
- **F5: which table is the plan's source of truth.** Limits come from users.plan_id, while entitlement comes from subscriptions. After an admin sub_extend or sub_revoke, the two can disagree, and an admin-extended member can get trial limits. Fix in M4 or M6.
- **r1.** If `mkt_job_settled_ok` throws at worker start, a running job that was already charged is requeued and can be charged twice. This needs a database read error at start, and it is logged. Fix: leave the job 'running' when that read fails.
- **r2.** When `settle(true)` fails and the immediate unhold succeeds, the member gets that run free. The admin is told only through the worker log, with no alert in the app.
- **Sweep timing.** Open holds are swept only at worker start.
- **Skipped sweep.** In recover, an unwrapped `job_done` that throws skips the sweep for that workspace until the next restart.

## Deferred minors
- **T1.**
  - Re-encoding runs inside BEGIN IMMEDIATE in mydata_store.
  - The storage cap checks the upload size, not the re-encoded size.
  - The storage-full check is written twice.
  - Plan limit defaults are repeated in two places.
  - plan_toggle builds its SQL by string concatenation.
  - Schema assertions are weak.
- **T2.**
  - user_set_plan is not atomic (plan update plus grant).
  - The cache UPDATE for a missing user is not checked.
  - The "tick due" check is written twice.
  - Guard tick failure and the real-file branch of platform_setting have no tests.
- **T3.**
  - A refund of a month hold can land in a newer grant period, in the member's favour.
  - The cap predicate is written twice.
  - `mkt_job_is_video` is looked up twice per reserve.
  - Settle reads ai_calls from the current workspace. That invariant is not documented.
  - The parked ws0 PDO comes back after a manual unset.
  - The real ₹ of a cut-off run is not recorded on the restart reversal.
- **T4.**
  - The Razorpay signature check is written twice.
  - `mkt_credit_order_grant` ignores the ledger_add result.
  - Tests are missing for an empty secret, verify-then-webhook order, and bad-pack rate limit.
  - The success message reads credits outside the transaction.
- **T5.**
  - `mkt_month_starts` duplicates existing logic.
  - is_numeric accepts 1e-1.
  - The usage month label uses the server timezone.
  - The Credit pack orders table is extra scope.
  - The members list leaves out users who only have admin grants this month.
- **T6.**
  - The next-grant date assertion is weak.
  - A ₹199.5 price is shown as is.
  - Storage is shown as text, not a bar.
  - A reload after verify can overwrite another open tab.
  - The site.test 21.6 regex has an unescaped dot.
  - The README M2 note still says 21.5.

## Before deploy and before M4
- Check `mkt_platform_setting` live against the real app.sqlite, read-only from a member workspace.
- Add failure-path tests, and tests for the order flow, before turning on online payment for credit packs.
- Fix F5 before any member gets a paid plan through the admin.
- No metered member job kind runs until M4. MKT_MEMBER_JOB_KINDS is still kb_refresh and mydata_pdf.
