# Marketing SaaS M3: credits, plan limits and credit packs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Members get marketing plan limits, a prepaid credit ledger with 30-day grants, worker reserve/settle for paid jobs, usage pages, admin grants and Razorpay credit packs. The owner workspace 0 is unchanged.

**Architecture:**
- **Money data in `app.sqlite`.** The central data lives in `app.sqlite`: plan columns, `credit_ledger`, `credit_orders` and users cache columns.
- **One library.** A new `api/lib/mkt_credits.php` owns the balance, buckets, grants, conversion, limits and reserve/settle.
- **Worker metering.** For metered job kinds in w > 0, the worker wraps `mkt_run_job`: reserve before, then settle from that job's `ai_calls` rows plus fixed prices, or refund on failure.
- **Append-only ledger.** Every change is a new row. The cached balance on `users` is updated in the same transaction.

**Tech Stack:** PHP 8.3 + SQLite (PDO), plain JS. Tests: `sh tests/run.sh [filter]` (PHP) and `node --test tests/*.test.js`.

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-multiuser-design.md`, sections 6.2 (read-only rule), 6.8 (credits, plans, billing), 6.11 (out-of-credits test) and 6.13 (M3). Also read:
- `docs/superpowers/notes/2026-12-27-marketing-saas-m1-carryover.md`
- `docs/superpowers/notes/2026-12-28-marketing-saas-m2-carryover.md` (its "M3" items are Tasks 1 and 3 here)

## Global Constraints

- **Owner workspace 0:**
  - never metered and never limited by plans;
  - every existing Phase 1/2 and M1/M2 test stays green unchanged;
  - `budget_inr_month` keeps limiting workspace 0 only.
- **Additive schema only:** `CREATE TABLE IF NOT EXISTS` or guarded `ADD COLUMN` (`add_column_once`). Nothing is dropped or renamed. Old code must still run on the new DB.
- **No automatic charging.** Credits only come from:
  - an explicit Pay press verified by Razorpay signature or webhook;
  - the 30-day plan/trial grant;
  - an admin grant with a note.
- **Online pay stays OFF** until the owner turns `online_pay` on. With it off, a credit-pack order returns `Online payment is not open yet. Use the contact form and I will add credits for you.`
- **Owner decisions:**
  - **1b:** trial users get the Free/trial grant every 30 days for the whole trial.
  - **2b:** purchased credits never expire and stay usable after the plan ends, under Free/trial plan limits.
- **Order of spending:** monthly credits first, then purchased. Unused monthly credits expire at the next grant.
- **Conversion:** credits = `ceil(cost_inr × margin / credit_inr)`.
  - Admin settings in `app.sqlite`: `mkt_credit_inr` default `0.10`, `mkt_credit_margin` default `2.0`.
  - `usd_inr` is read from workspace 0 via `mkt_platform_setting('usd_inr', '85')`.
- **Fixed prices** (admin settings, credits): `mkt_price_video` 20, `mkt_price_image` 2, `mkt_price_publish` 1.
- **Platform cap:** `mkt_platform_cap_inr_month` default `10000`. When the real ₹ cost of all member work this IST month reaches it, no member job starts. Workspace 0 is never blocked by it.
- **Every price and limit is editable in /admin.** Nothing numeric is hard-coded in the UI.
- **Member route rules:**
  - member routes go through `mkt_member_route` / `mkt_member_guard`;
  - CSRF on every POST;
  - 422 for validation, 409 for limits, 429 for rate limits;
  - the front-end shows `msg`.
- **Repo is public:** no secrets, no real customer data, no "Endolite".
- **Look:** skeuomorphic walnut/brass desk look. The cache-buster for `mkt.js` becomes `v=21.6`, and for `admin.js` the next value after the current one.
- **Commits** end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Rulings made while planning (record in the ledger; each has its cost if wrong)

- **Monthly vs purchased credits are two buckets.**
  - `credit_ledger.bucket` is `month` or `paid`. `users.mkt_credits` holds the total and `users.mkt_credits_month` the monthly part; paid = total − month.
  - Cost if wrong: one extra column.
- **The grant anchor is the time of the first grant,** stored in `users.mkt_grant_at`. Later grants happen 30 days after the previous one.
  - A paid plan granted by `pay_grant` or `user_set_plan` grants at once and resets the anchor, so "from plan start" holds.
  - Cost if wrong: a trial user's first period starts when they first open the agent, not at signup.
- **Reserve/settle is append-only.**
  - Reserve inserts `spend` rows with `usage` NULL. Settle inserts `refund` rows that reverse the hold, then `spend` rows per usage for the actual amount. A failure inserts only the reversal.
  - Usage reports sum `-delta` of `spend` rows whose `usage` is not NULL.
  - Cost if wrong: more ledger rows per job.
- **Every job failure is refunded in full.** The real ₹ is still recorded on the reversal row, so the admin sees what the platform paid.
  - A retry reserves again under a new ref (`t<try>`).
  - Cost if wrong: the platform absorbs failed-job costs. The platform cap bounds this.
- **Settle may push the balance below zero** when the actual cost exceeds the hold. The next job is then blocked. The UI shows the negative number.
- **Credit estimates are constants** in `MKT_CREDIT_EST` (spec 6.14 leaves them to the builder). They only gate a start; settle charges the actual cost.
- **Only the Free/trial plan row is seeded.**
  - Starter/Pro/Business are not seeded, because they need prices the spec does not give. The admin plan form shows the suggested numbers as placeholders.
  - The trial row has `active = 0` and `is_trial_plan = 1`. It is never on the public plans page, never orderable and never assignable as a paid plan.
- **Credit packs are an app setting,** `mkt_credit_packs`, holding a JSON list (max 6) of `{"credits":int,"price_paise":int}`. The default is `[]`, which means no Buy buttons.
- **The webhook routes credit orders by lookup:** a `credit_orders.ref` match. The order notes carry `kind: credits` for information only.
- **Storage is not charged in credits.** The usage page shows MB used against the cap.
- **Limits not enforced until later milestones** are stored and edited now, but enforced only in those milestones:
  - `mkt_max_social`, `mkt_yt_per_day` and `mkt_analytics` (M5);
  - `mkt_video_month`, which M3 enforces at reserve.
- **Workspace 0 keeps its constants:** max websites 2 and storage 500 MB, through the same functions with a `w === 0` branch.

## Review Focus

1. **Two workers or a web request racing the same user's balance.** A reserve, an admin grant or a pack payment at the same time must never lose or double a ledger row. Pinned by `test_reserve_and_grant_in_one_transaction` and the unique `ref` index (Task 2).
2. **A Razorpay webhook and the checkout verify both arriving for one credit order.** Credits are added exactly once. Pinned by `test_credit_order_paid_twice_grants_once` (Task 4).
3. **A member whose plan lapsed but who still has purchased credits.** They can still create, and are read-only only at 0 purchased credits. Pinned by `test_expired_with_paid_credits_not_read_only` (Task 2).
4. **A grant running late, say a 75-day gap.** Exactly one grant is due, monthly credits from before expire, and there is no catch-up burst of grants. Pinned by `test_late_tick_grants_once` (Task 2).
5. **A job that fails after the provider has billed.** The member gets the hold back, the real ₹ is recorded, and a retry reserves again. Pinned by `test_failed_job_refunds_hold_and_records_cost` and `test_retry_reserves_new_ref` (Task 3).

---

### Task 1: Plan limits, trial plan and money tables

**Files:**
- Modify: `api/lib/db.php`. Add `migrate_credits(PDO $db)`, called at the end of `migrate()`, and seed the trial plan in `seed()`.
- Create: `api/lib/mkt_credits.php` (the limits part only in this task)
- Modify: `api/lib/mkt_member.php` (`mkt_ws_max_brands`)
- Modify: `api/lib/mkt_sites.php` (`mkt_ws_max_websites`, `mkt_ws_storage_mb`, site-add race)
- Modify: `api/lib/mkt_mydata.php` (storage-cap race)
- Modify: `api/lib/member.php` (`plans_public`)
- Modify: `api/lib/pay.php` (`pay_order`)
- Modify: `api/lib/admin.php` (`plans_list`, `plan_save`, `plan_toggle`, `user_set_plan`)
- Test: `tests/mkt_credits_test.php` (new)

**Interfaces:**
- **Produces:**
  - `migrate_credits(PDO $db): void`
  - `const MKT_PLAN_LIMITS = ['mkt_credits_month', 'mkt_max_brands', 'mkt_max_websites', 'mkt_max_social', 'mkt_video_month', 'mkt_storage_mb', 'mkt_yt_per_day', 'mkt_analytics'];`
  - `mkt_trial_plan(): array`, the `is_trial_plan = 1` row
  - `mkt_user_plan(int $uid): array` returns `['plan' => array, 'paid' => bool]`. It is the user's paid plan when `plan_ends > now()` and its `projects_json` contains `marketing-agent`; otherwise the trial plan with `paid => false`.
  - `mkt_user_limits(int $uid): array<string,int>`, keyed by `MKT_PLAN_LIMITS`
  - `mkt_ws_user(int $w): ?int`, the owner user of a workspace from `mkt_workspaces`; null for 0 or unknown
  - `mkt_ws_limits(): array<string,int>` for the current workspace (`mkt_ws_current() > 0`)
- **Schema:**
  - `plans` gains:
    - integer columns `mkt_credits_month` 0, `mkt_max_brands` 1, `mkt_max_websites` 1, `mkt_max_social` 1, `mkt_video_month` 0, `mkt_storage_mb` 500, `mkt_yt_per_day` 0, `mkt_analytics` 0;
    - `is_trial_plan` 0.
    - Each is `INTEGER NOT NULL DEFAULT <n>`.
  - `users` gains `mkt_credits INTEGER NOT NULL DEFAULT 0`, `mkt_credits_month INTEGER NOT NULL DEFAULT 0` and `mkt_grant_at INTEGER`.
  - `credit_ledger`:
    - columns: `id INTEGER PRIMARY KEY`, `user_id INTEGER NOT NULL`, `delta INTEGER NOT NULL`, `kind TEXT NOT NULL CHECK (kind IN ('grant','purchase','spend','refund','admin','expire'))`, `bucket TEXT NOT NULL CHECK (bucket IN ('month','paid'))`, `usage TEXT`, `ref TEXT`, `note TEXT NOT NULL DEFAULT ''`, `real_inr REAL NOT NULL DEFAULT 0`, `ws INTEGER`, `at INTEGER NOT NULL`;
    - unique index `credit_ledger_ref` on `(ref, bucket)` WHERE `ref IS NOT NULL`;
    - index on `(user_id, at)`.
  - `credit_orders`: `id INTEGER PRIMARY KEY`, `user_id INTEGER NOT NULL`, `credits INTEGER NOT NULL`, `amount_paise INTEGER NOT NULL`, `ref TEXT NOT NULL UNIQUE`, `pay_id TEXT`, `status TEXT NOT NULL DEFAULT 'created' CHECK (status IN ('created','paid'))`, `created_at INTEGER NOT NULL`, `paid_at INTEGER`.
- **Seed:** `INSERT` the trial plan only when no `is_trial_plan = 1` row exists, with name `Free/trial`, `price_paise` 0, `days` 30, `projects_json` `["marketing-agent"]`, `active` 0, `sort` 99, and limits 1 / 1 / 1 / 100 credits / 2 videos / 500 MB / 0 / 0.

- [ ] **Step 1: Write failing tests in `tests/mkt_credits_test.php`.** The new file follows the pattern of `tests/mkt_member_test.php`: `reset_test_state()`, then `migrate(db()); seed(db());`.
  - `test_migrate_credits_is_additive_and_idempotent`
    - Run `migrate()` twice.
    - Assert every plans column above exists, with the defaults on the existing `Monthly` row (`mkt_max_websites` 1, `mkt_storage_mb` 500).
    - Assert `credit_ledger` and `credit_orders` exist.
  - `test_trial_plan_seeded_once_and_hidden`
    - Run `seed()` twice.
    - Exactly one `is_trial_plan = 1` row exists, with `mkt_credits_month` 100 and `mkt_video_month` 2.
    - `plans_public()` does not list it.
    - `pay_order(['plan_id' => <trial id>])`, with online pay on and a logged-in member, returns `ok false`, msg `This plan is not available.`
  - `test_trial_plan_cannot_be_set_toggled_or_lose_flag`
    - `user_set_plan($uid, <trial id>)` returns `['ok' => false, 'msg' => 'The Free/trial plan is applied automatically.']`.
    - `plan_toggle(<trial id>)` leaves `active` 0.
    - `plan_save` with the trial id keeps `is_trial_plan` 1 and `active` 0.
  - `test_user_limits_trial_vs_paid`
    - A user in trial gets `mkt_user_limits()['mkt_max_websites'] === 1`.
    - A paid plan with `projects_json` including `marketing-agent` and `mkt_max_websites` 2, set via `user_set_plan`, gives 2.
    - A paid plan without `marketing-agent` gives the trial limits.
    - The paid plan after `plan_ends` gives the trial limits.
  - `test_ws_limits_drive_member_caps`
    - A member with a workspace (helpers from `tests/mkt_member_test.php`) on the trial plan: a second `mkt_site_add` fails with `You can add 1 websites on your plan.`
    - With a plan of `mkt_storage_mb` 1, `mkt_ws_storage_mb()` returns 1.
    - Under `mkt_ws_use(0)`, `mkt_ws_max_websites()` is 2 and `mkt_ws_storage_mb()` is 500.
  - `test_plan_save_stores_marketing_limits`
    - `plan_save` with `projects: ['marketing-agent']`, `mkt_credits_month: 3000` and `mkt_analytics: 1` stores them.
    - A negative value or one over 1000000 returns `ok false`, msg `Marketing limits must be whole numbers from 0 to 1000000.`
    - `plans_list()` returns the columns.
- [ ] **Step 2: Run the tests and see them fail.** Run `sh tests/run.sh mkt_credits`. Expected: FAIL, undefined function or missing column.
- [ ] **Step 3: Implement the schema and seed, the limits functions, and the edits to the existing functions.**
  - **`plan_save` and `plan_toggle`:**
    - `plan_save` accepts the 8 limits (0–1000000 integers; a missing key keeps the stored or default value).
    - `plan_save` must accept `marketing-agent` as a project; `demo_slugs()` already includes `saas` rows.
    - `plan_toggle` refuses the trial row and returns `ok false`.
  - **`mkt_ws_max_brands($uid)`** returns `mkt_user_limits($uid)['mkt_max_brands']`.
  - **Websites and storage:** `mkt_ws_max_websites()` and `mkt_ws_storage_mb()` return the constants 2 and 500 when `mkt_ws_current() === 0`, otherwise `mkt_ws_limits()`.
  - **Races (M2 carry-over):** in `mkt_site_add` and the member upload path of `mkt_mydata.php`, wrap the count/usage check and the insert in `mkt_db()->exec('BEGIN IMMEDIATE')` … `COMMIT`, with ROLLBACK on throw. Run the file move before COMMIT, and delete the file if the insert fails.
- [ ] **Step 4: Run the tests and see them pass.** Run `sh tests/run.sh mkt_credits`, then `sh tests/run.sh`. Expected: all pass, with existing counts unchanged except the new tests.
- [ ] **Step 5: Commit** with message `mkt credits: plan limits, trial plan, money tables`.

---

### Task 2: Ledger, 30-day grants, conversion and member credits API

**Files:**
- Modify: `api/lib/mkt_credits.php`
- Modify: `api/lib/mkt_member.php`. Change the read-only rule, fill the overview `credits`, and add `GET /api/mkt/my/credits`.
- Modify: `api/lib/pay.php` (`pay_grant`)
- Modify: `api/lib/admin.php` (`user_set_plan`). Both call the immediate plan grant.
- Test: `tests/mkt_credits_test.php`

**Interfaces:**
- **Consumes:** Task 1 functions and schema.
- **Produces:**
  - `mkt_credit_setting(string $k): string`. It reads app `setting()` with these defaults: `mkt_credit_inr` `0.10`, `mkt_credit_margin` `2.0`, `mkt_price_video` `20`, `mkt_price_image` `2`, `mkt_price_publish` `1`, `mkt_platform_cap_inr_month` `10000`, `mkt_credit_packs` `[]`.
  - `mkt_platform_setting(string $k, ?string $default = null): ?string`. It reads workspace 0's `settings` through a separate cached read-only PDO on the ws0 file, not via `mkt_ws_use`, so the current workspace and its PDO stay selected. Under `:memory:` in tests, when the current workspace is 0, it falls back to `mkt_setting()`.
  - `mkt_credits_from_inr(float $inr): int`, which is `(int)ceil(round($inr * margin / credit_inr, 6))`; 0 for `$inr <= 0`.
  - `mkt_credits_from_usd(float $usd): int`, which uses `usd_inr` from `mkt_platform_setting`.
  - `mkt_balance(int $uid): array` returns `['total' => int, 'month' => int, 'paid' => int]` from the users cache.
  - `mkt_ledger_add(int $uid, int $delta, string $kind, string $bucket, ?string $ref, string $note = '', ?string $usage = null, float $real_inr = 0, ?int $ws = null): bool`. It inserts the row and updates the users cache in the caller's transaction. It returns false, with nothing changed, when `(ref, bucket)` already exists.
  - `mkt_credit_tx(callable $fn): mixed` runs `$fn` inside `db()->exec('BEGIN IMMEDIATE')` / `COMMIT`. It joins an outer transaction when `db()->inTransaction()`.
  - `mkt_credit_tick(int $uid): bool`. It grants when due and returns true when it granted. It also expires the month bucket when 30 days have passed with no entitlement.
  - `mkt_grant_now(int $uid): void`. This is the plan-change grant: expire the month bucket, grant the new plan's `mkt_credits_month`, and set `mkt_grant_at = now()`.
  - `mkt_take(int $uid, int $credits, string $kind, string $refBase, string $note, ?string $usage, float $real_inr, ?int $ws): array<string,int>`. It takes from month first, then paid, writes one row per bucket touched with `ref` = `$refBase` (unique per bucket), and returns `['month' => n, 'paid' => n]` taken. The paid bucket may go negative only when `$kind === 'spend'` and month is exhausted.
  - `mkt_credit_admin(int $uid, int $delta, string $note): array`. Admin grant or deduct, kind `admin`, bucket `paid`, ref `admin:<uid>:<now>:<random 6 hex>`.
    - A note under 3 characters returns `Please write a note (why).`
    - A delta of 0 or `abs($delta) > 1000000` returns `Credits must be a whole number from -1000000 to 1000000, not 0.`
  - `GET /api/mkt/my/credits` (member, `need_ws` true, not a write) returns:
    - `balance`;
    - `next_grant_at` (int or null);
    - `plan` (`name` and `paid` bool);
    - `limits`;
    - `usage` (the last 6 IST months, each `{month: 'YYYY-MM', text, image, video, voice, publishing}`);
    - `ledger` (the last 50 rows: `at`, `delta`, `kind`, `bucket`, `usage`, `note`);
    - `storage` (`used` and `cap` bytes);
    - `packs` (from settings, when `pay_online()`, else `[]`);
    - `online` (bool).

**Grant rule (`mkt_credit_tick`):** the user is entitled when `project_access($u, 'marketing-agent')['state']` is `trial` or `active`.

```
due = mkt_grant_at IS NULL or now() >= mkt_grant_at + 30*86400
if entitled and due:      expire(month left) ; grant(plan.mkt_credits_month, ref "grant:<uid>:<period>") ; mkt_grant_at = now()
if !entitled and mkt_grant_at not null and now() >= mkt_grant_at + 30*86400 and month > 0: expire(month left), ref "expire:<uid>:<mkt_grant_at>"
```

- `<period>` is `mkt_grant_at` before the update, or `0` for the first grant. One tick never grants more than once (Review Focus 4).
- Refs:
  - the expire that comes before a grant uses `expire:<uid>:<period>`;
  - `mkt_grant_now` uses `grant:<uid>:plan:<now>` and `expire:<uid>:plan:<now>`.
- Expire rows: kind `expire`, bucket `month`, delta `-month`, skipped when month is 0.

**Read-only rule (spec 6.2, decision 2b):**
- `mkt_member_guard` sets `read_only` when the workspace is suspended.
- It also sets it when `access.state === 'expired'` and `mkt_balance(uid)['paid'] <= 0`.
- The guard calls `mkt_credit_tick(uid)` once per request before computing the balance. A tick failure is caught and logged, never fatal.

- [ ] **Step 1: Write failing tests:**
  - `test_conversion_defaults`
    - With `mkt_credits_from_inr(0.85)` at margin 2.0 and ₹0.10, the result is 17.
    - `mkt_credits_from_inr(0)` is 0.
    - `mkt_credits_from_usd(0.01)` with usd_inr 85 gives `ceil(0.85 * 2 / 0.1)` = 17.
    - Admin `setting_set('mkt_credit_margin','3')` changes the result to 26.
  - `test_first_tick_grants_trial_credits`
    - A trial member: `mkt_credit_tick` returns true.
    - The balance is `['total' => 100, 'month' => 100, 'paid' => 0]`.
    - A second tick the same day returns false.
  - `test_tick_after_30_days_expires_month_then_grants`
    - Spend 30 (`mkt_take` kind `spend`), advance `TS_NOW` by 30 days and tick.
    - The ledger has an `expire` row of −70 and a `grant` row of +100. The month balance is 100.
  - `test_late_tick_grants_once`
    - Advance 75 days: one tick gives exactly one new `grant` row, and `mkt_grant_at` equals the tick time.
  - `test_take_uses_month_then_paid`
    - Month 20 and paid 50 (`mkt_credit_admin` +50): take 30. This gives rows `month −20` and `paid −10`, and a balance of total 40, month 0.
  - `test_purchased_credits_survive_plan_end`
    - Paid 50, then trial ends (`trial_ends` in the past) and 30 days pass: tick expires the month bucket only. Paid stays 50.
  - `test_expired_with_paid_credits_not_read_only`
    - An expired member with paid 50: `GET /api/mkt/my/overview` gives `read_only` false.
    - With paid 0, `read_only` is true and a POST `brand` returns 403.
  - `test_reserve_and_grant_in_one_transaction`
    - Inside `mkt_credit_tx`, `mkt_ledger_add` with a duplicate `(ref, bucket)` returns false and the users cache is unchanged.
    - Throwing inside `mkt_credit_tx` rolls back both the row and the cache.
  - `test_admin_credit_needs_note`
    - Note `''` gives the msg above.
    - +500 with note `goodwill` gives `paid` 500 and an `admin` row.
    - −600 gives `paid` −100, because admin deduct may go negative.
  - `test_plan_payment_grants_now`
    - `pay_grant` for a plan with `marketing-agent` and `mkt_credits_month` 1000 gives `month` 1000 and a reset `mkt_grant_at`. The same for `user_set_plan`.
  - `test_member_credits_route`
    - `GET /api/mkt/my/credits` for member A returns A's balance only.
    - Member B's call returns B's.
    - `usage` has 6 months, `packs` is `[]` while online pay is off, and the status is 200.
  - `test_overview_shows_credits`
    - The overview `credits` equals `mkt_balance(uid)['total']`, an int, no longer null.
- [ ] **Step 2: Run** `sh tests/run.sh mkt_credits`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement** the functions and edits above.
- [ ] **Step 4: Run** `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit** with message `mkt credits: ledger, 30-day grants, member credits API`.

---

### Task 3: Worker reserve/settle, platform cap and video limit

**Files:**
- Modify: `api/lib/mkt_db.php` (add `ai_calls.job_id INTEGER` via `mkt_add_column`)
- Modify: `api/lib/mkt_ai.php`
  - `ai_cost_log` writes `$GLOBALS['MKT_JOB_ID'] ?? null` to `job_id`.
  - `budget_check` for `mkt_ws_current() > 0` checks the platform cap instead of `budget_inr_month`.
- Modify: `api/lib/mkt_credits.php`
- Modify: `api/lib/mkt_ws.php`. Cache the workspace 0 PDO across switches; this is an M2 carry-over.
- Modify: `worker/lib/dispatch.php`. Metering goes in `mkt_run_job`, and `migrate_credits(db())` runs once in `mkt_worker_recover_all`.
- Test: `tests/mkt_credits_worker_test.php` (new)

**Interfaces:**
- **Consumes:** Task 2 `mkt_take`, `mkt_ledger_add`, `mkt_credit_tx`, `mkt_credits_from_usd`, `mkt_credit_setting`, `mkt_ws_user`, `mkt_user_limits` and `mkt_credit_tick`.
- **Produces:**
  - `const MKT_METERED_KINDS = ['make_brief', 'revise', 'reply', 'render_piece', 'publish'];`
  - `const MKT_CREDIT_EST = ['make_brief' => 60, 'revise' => 40, 'reply' => 20, 'render_piece' => 10, 'publish' => 0];`. These are AI credits. For `render_piece`, add `mkt_price_video` when the piece format is in `MKT_VIDEO_FORMATS`, else `mkt_price_image`. For `publish`, add `mkt_price_publish`.
  - `mkt_job_estimate(array $job): int`
  - `class OutOfCreditsException extends RuntimeException`
  - `class PlatformCapException extends RuntimeException`
  - `mkt_job_ref(int $w, array $job): string`, which is `"job:w$w:" . $job['id'] . ':t' . ((int)$job['tries'] + 1)`
  - `mkt_job_reserve(int $w, array $job): ?array`. It returns the hold (`['uid' => int, 'ref' => string, 'taken' => ['month' => n, 'paid' => n], 'est' => int]`), or null when the kind is not metered or `$w === 0`. It throws `OutOfCreditsException` or `PlatformCapException`.
  - `mkt_job_settle(array $hold, array $job, bool $ok): void`
  - `mkt_platform_spent_inr(): float`, the SUM of `real_inr` in `credit_ledger` with `ws > 0` and `at >= mkt_month_start()`
  - `mkt_video_used(int $uid): int`, the count of `spend` rows with `usage = 'video'` and `at >= mkt_grant_at`

**Reserve:**
1. Run `mkt_credit_tick(uid)`.
2. If `mkt_platform_spent_inr() >= cap`, throw `PlatformCapException('The AI service is busy this month. Please try again later.')`.
3. If it is a video `render_piece` and `mkt_video_used(uid) >= limits.mkt_video_month`, throw `OutOfCreditsException('Video limit for this month reached (<n>). It resets on <date IST d M Y>.')`.
4. If `balance.total < est`, throw `OutOfCreditsException('Out of credits: this needs about <est> credits and you have <total>. Buy credits on the dashboard.')`.
5. `mkt_take(uid, est, 'spend', ref . ':hold', 'hold', null, 0, w)`.

Steps 2–5 run inside one `mkt_credit_tx`.

**Settle:** one `mkt_credit_tx`.
1. Insert `refund` rows that reverse the hold per bucket, ref `ref:rev`. The reversal row of the `month` bucket (or of `paid` if only paid was taken) carries `real_inr` = the job's total real ₹.
2. If `$ok`, take the actual amount per usage, each with `mkt_take(uid, credits, 'spend', ref . ':' . usage, …, usage, 0, w)`:
   - `text`: from `ai_calls` rows of this `job_id` whose task is not `image` or `voice`;
   - `image`: from `ai_calls` image rows, plus `mkt_price_image` for a non-video `render_piece`;
   - `voice`: from `ai_calls` voice rows;
   - `video`: `mkt_price_video` for a video `render_piece`;
   - `publishing`: `mkt_price_publish` for `publish`.
   - A usage of 0 credits writes no row.
3. The real ₹ is the SUM of `ai_calls.cost` × `usd_inr`.

**`mkt_run_job` order** (w = `mkt_ws_current()`):
1. The allowed check, unchanged.
2. `$hold = mkt_job_reserve(w, job)`:
   - on `OutOfCreditsException` or `PlatformCapException`: `job_stop($id, msg)`, `mkt_event('credits', msg)`, log the line and return false. There is no mail.
3. `$GLOBALS['MKT_JOB_ID'] = $id`.
4. Dispatch.
5. In `finally`: unset `MKT_JOB_ID`, then `if ($hold) mkt_job_settle($hold, $job, $done)`. A settle failure is logged, never rethrown.

Workspace 0 never reaches steps 2 or 5.

**Test hook:** `mkt_member_job_allowed` also accepts kinds in `$GLOBALS['MKT_MEMBER_KINDS_TEST']` when `!empty($GLOBALS['TS_TEST'])`. Add the key to the reset list in `tests/helpers.php`. M4 replaces this with the real list.

- [ ] **Step 1: Write failing tests** in `tests/mkt_credits_worker_test.php`. Each uses a member workspace, the test-kind hook, `MKT_DISPATCH_FAKE` that calls `ai_cost_log` with chosen USD, and `TS_NOW`.
  - `test_ws0_job_writes_no_ledger_rows`
    - A ws0 `make_brief` through `mkt_run_job` with the fake: `credit_ledger` stays empty and the existing behaviour is unchanged.
  - `test_metered_job_holds_then_settles_actual`
    - Balance 100. `make_brief`'s fake logs `0.01` USD: 17 credits at defaults.
    - After the run the balance is 83, the ledger has a `spend` row with `usage` `text` and delta −17, and the hold is reversed.
  - `test_out_of_credits_blocks_start`
    - Balance 10 and est 60. The job ends `failed` with error `Out of credits: this needs about 60 credits and you have 10. Buy credits on the dashboard.`
    - The fake dispatch is never called, and there are no ledger rows besides the grant.
  - `test_failed_job_refunds_hold_and_records_cost`
    - The fake logs 0.02 USD, then throws.
    - The balance is back to its value before the job, and a reversal row has `real_inr` ≈ 1.7.
  - `test_retry_reserves_new_ref`
    - After the failed try, the second run uses ref `job:w<w>:<id>:t2:hold`, and the hold succeeds.
  - `test_video_render_adds_fixed_price_and_limit`
    - `render_piece` for a video piece with AI 0 adds a `video` spend of 20.
    - The third video on the trial plan (limit 2) stops with `Video limit for this month reached (2).` (assert the prefix).
  - `test_platform_cap_stops_member_not_owner`
    - With `setting_set('mkt_platform_cap_inr_month','1')` and a ledger row with `real_inr` 2 and ws 5:
      - a member job stops with `The AI service is busy this month. Please try again later.`;
      - a ws0 job runs.
  - `test_member_budget_check_uses_platform_cap`
    - Under a member ws, `budget_check(0.01)` throws `BudgetException` only when the platform cap is reached. The member DB's `budget_inr_month` is ignored.
  - `test_ws0_pdo_reused_across_rounds`
    - `mkt_ws_use(0)`, take `mkt_db()` as A, then `mkt_ws_use(1); mkt_ws_use(0)`, and take `mkt_db()` as B: `A === B`.
    - A member PDO is still reopened after a switch.
- [ ] **Step 2: Run** `sh tests/run.sh mkt_credits_worker`. Expected: FAIL.
- [ ] **Step 3: Implement** the changes above.
- [ ] **Step 4: Run** the full PHP suite, `sh tests/run.sh`. Expected: all pass, including `mkt_dispatch_test`, `mkt_worker_ws_test` and `mkt_ai_test` unchanged.
- [ ] **Step 5: Commit** with message `mkt credits: worker reserve/settle, platform cap, video limit`.

---

### Task 4: Razorpay credit packs

**Files:**
- Modify: `api/lib/mkt_credits.php`
- Modify: `api/lib/pay.php` (`pay_webhook` routing)
- Modify: `api/lib/mkt_member.php` (routes)
- Modify: `api/lib/admin.php` (`payments_list` also returns `credit_orders`)
- Test: `tests/mkt_credits_pay_test.php` (new; reuses `rzp_keys()` / `rzp_fake_order()` patterns from `tests/pay_test.php`)

**Interfaces:**
- **Consumes:** `pay_online()`, `rzp_api()`, `mkt_credit_tx`, `mkt_ledger_add` and `mkt_credit_setting('mkt_credit_packs')`.
- **Produces:**
  - `mkt_credit_packs(): array`, a validated list of `{credits:int 1–1000000, price_paise:int 100–10000000}`, max 6; invalid entries are dropped.
  - `POST /api/mkt/my/credits-order {pack: int index}`. It uses `mkt_member_route(..., true, true, false)` (CSRF, not blocked by read-only).
    - Online pay off: `{ok:false, msg:'Online payment is not open yet. Use the contact form and I will add credits for you.'}`.
    - Bad index: 422 `This credit pack is not available.`
    - Rate limit: 10/h per user, key `mkt-credit-order:<uid>`, 429 `Too many tries. Please wait an hour.`
    - On success it creates a Razorpay order with amount = pack price, receipt `u<uid>-c<credits>-<now>`, and notes `{user_id, kind:'credits', credits}`. It inserts a `credit_orders` row with status `created` and returns `{ok, key_id, order_id, amount, currency:'INR', credits, name, email}`.
  - `POST /api/mkt/my/credits-verify {razorpay_order_id, razorpay_payment_id, razorpay_signature}`, with the same signature check as `pay_verify`. It then calls `mkt_credit_order_grant($o, $p, $uid)`.
    - Success: `Payment received. <n> credits added.`
    - Failures: the same wording as `pay_verify`.
  - `mkt_credit_order_grant(string $orderId, string $payId, ?int $userId = null, ?int $amount = null): bool`. It is idempotent: only a `created` row changes. It sets the row to `paid`, writes ledger kind `purchase`, bucket `paid`, ref `order:<orderId>`, note `Credit pack`. A mismatched user or amount returns false.
  - `pay_webhook` checks first whether a `credit_orders` row with ref = order_id exists. If it does, it calls `mkt_credit_order_grant(order_id, id, null, amount)`; otherwise it calls `pay_grant` as before.

- [ ] **Step 1: Write failing tests:**
  - `test_credit_order_refused_when_online_off`
  - `test_credit_order_bad_pack_422`
  - `test_credit_order_creates_row_and_rzp_order`: assert the fake got amount = pack price and `notes.kind === 'credits'`.
  - `test_credit_verify_grants_once`: signature ok gives paid +1000, and a second verify does not change the balance.
  - `test_credit_order_paid_twice_grants_once`: webhook then verify gives exactly one `purchase` row.
  - `test_webhook_amount_mismatch_refused`
  - `test_plan_webhook_unchanged`: an existing plan order still goes through `pay_grant`.
  - `test_member_cannot_verify_others_order`: B's verify with A's order id returns `Payment does not match your account. Please write to me.` and no row.
  - `test_read_only_member_can_still_order`: an expired member with paid 0 can create an order (200 ok).
- [ ] **Step 2: Run** `sh tests/run.sh mkt_credits_pay`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh`. Expected: all pass, including `pay_test` unchanged.
- [ ] **Step 5: Commit** with message `mkt credits: Razorpay credit packs`.

---

### Task 5: Admin: plan limits, credit settings, member credits, usage report

**Files:**
- Modify: `api/lib/admin.php`
  - `settings_get` / `settings_save` gain the credit settings and packs.
  - `admin_user_detail` gains `mkt` (balance, next grant, last 50 ledger rows).
- Modify: `api/lib/mkt_credits.php`, adding `mkt_admin_usage(): array`
- Modify: `api/lib/router.php`
  - `GET /api/admin/mkt-usage`;
  - `POST /api/admin/mkt-credit` in `admin_post_routes()` with audit action `mkt-credit`, so it is audited by `adm()`.
- Modify: `site/js/admin.js`
  - The plan form gains 8 number inputs, with the suggested Starter/Pro/Business numbers as placeholders.
  - Settings gains the credit fields and a packs editor (rows of credits and ₹ price).
  - User detail gains a "Marketing credits" box with grant/deduct, note and ledger.
  - A "Credits" view goes in the Reports tab.
- Modify: `site/admin.html` (cache-buster)
- Test: `tests/mkt_credits_admin_test.php` (new); `tests/site.test.js` only if it pins the admin cache-buster

**Interfaces:**
- **`settings_save` validation:**
  - `mkt_credit_inr` 0.01–100;
  - `mkt_credit_margin` 1–20;
  - prices 0–100000 integers;
  - cap 0–10000000.
  - Packs come as `mkt_credit_packs: [{credits, price_rupees}]`, max 6, stored as `price_paise`.
  - Any bad value returns `ok false`, msg `Credit settings: <field> is out of range.`
  - Missing keys keep the stored values, so existing settings saves stay valid.
- **`mkt_admin_usage()`** returns `['months' => [...], 'members' => [...]]`:
  - for the current IST month and the 5 before: `real_inr` (SUM of `real_inr` with ws > 0), `credits_spent`, `credits_sold` (SUM of `purchase` deltas) and `inr_sold` (SUM of paid `credit_orders.amount_paise` / 100);
  - per member this month: `user_id`, `email`, `credits_spent` by usage, `real_inr` and `balance`.
- **`POST /api/admin/mkt-credit {user_id, delta, note}`** maps to `mkt_credit_admin`. Unknown user: `Unknown user.`

- [ ] **Step 1: Write failing tests:**
  - `test_settings_roundtrip_credit_fields`
  - `test_settings_rejects_bad_margin`
  - `test_settings_packs_stored_in_paise`
  - `test_admin_credit_route_audited`: an `audit_log` row with action `mkt-credit`, and the ledger row has the note.
  - `test_admin_credit_requires_admin`: a member session gets 401/403 and no row.
  - `test_user_detail_has_mkt_box`
  - `test_admin_usage_sums_real_and_sold`: a seeded ledger and orders give exact numbers.
  - The existing settings test passes unchanged.
- [ ] **Step 2: Run** `sh tests/run.sh mkt_credits_admin`. Expected: FAIL.
- [ ] **Step 3: Implement the PHP, then the admin.js UI in the existing admin style.**
  - Admin pages already use the desk skin.
  - The grant/deduct form needs a `confirm('Add <n> credits to <email>?')` or `confirm('Remove …')`.
- [ ] **Step 4: Run** `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: all pass.
- [ ] **Step 5: Commit** with message `mkt credits: admin settings, member grants, usage report`.

---

### Task 6: Member "Credits" tab, overview tile, buy flow, README

**Files:**
- Modify: `site/js/mkt.js`
  - A member tab `credits: ['Credits', …]`.
  - The overview tile shows the number. With a negative total it shows the number and the note `Buy credits to continue.`
- Modify: `site/marketing-agent/dashboard/index.html` (cache-buster `mkt.js?v=21.6`)
- Modify: `tests/mkt_member_ui.test.js` (extend the vm smoke test)
- Modify: `deploy/mkt/README.md` (M3 section)

**Interfaces:**
- **Consumes:** `GET credits`, `POST credits-order` and `POST credits-verify` (Tasks 2 and 4).
- **The Credits tab shows:**
  - the balance, split as "Monthly credits" and "Purchased credits";
  - the next grant date (IST `d M Y`), or `No monthly credits on your current plan.`;
  - the plan name and limits (brands, websites, social accounts, videos/month, storage);
  - the storage bar `used / cap` (`mb()` helper);
  - the usage table (month × text / image / video / voice / publishing);
  - the last 50 ledger rows.
- **Buying:**
  - When `online` and `packs.length`, the tab shows one Buy button per pack: `<credits> credits for ₹<price>`.
    - The button loads `https://checkout.razorpay.com/v1/checkout.js` the same way `account.js` `loadCheckout` does.
    - It then opens Razorpay with the order, and its handler posts `credits-verify` and reloads the tab.
  - When there are no packs or online pay is off, the tab shows `To buy credits, write to me from the Contact page.` with a link to `/contact.html?topic=credits`.
- **Read-only members** still see and can use the Buy buttons; they use `button`, not `wbtn`.
- **Everything goes through `put()`.** No `null` or array is passed to native append.

- [ ] **Step 1: Extend the `tests/mkt_member_ui.test.js` smoke test.** With a fake `api` returning the credits payload:
  - (a) the panel text contains `Purchased credits`, the next grant date and the usage month;
  - (b) packs `[]` with `online:false` renders the contact line and no Buy button;
  - (c) `online:true` with one pack renders a button `1000 credits for ₹199`;
  - (d) a payload with `next_grant_at:null` and `ledger:[]` renders without the text `null`.
- [ ] **Step 2: Run** `node --test tests/mkt_member_ui.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement the tab, the tile and the cache-buster.** Then add the README M3 section, which covers:
  - **Deploy:** the order stays the M2 order, and there are no new nginx locations. `app.sqlite` is migrated by the web app and by the worker at start (`migrate_credits`).
  - **Backups** before deploy, as in M2.
  - **After deploy:**
    1. In /admin, check the Free/trial plan and set the credit settings.
    2. Grant test credits to a beta member and check the Credits tab.
    3. Keep online pay OFF until the owner decides.
  - **Rollback** is restoring the code. The new tables and columns are ignored.
- [ ] **Step 4: Run** `node --test tests/*.test.js` and `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit** with message `mkt credits: member Credits tab, buy flow, README`.
