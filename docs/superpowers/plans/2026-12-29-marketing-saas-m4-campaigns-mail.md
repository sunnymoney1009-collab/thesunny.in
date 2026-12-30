# Marketing SaaS M4: member campaigns and mail Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A member can start a campaign from the dashboard or by mail, get the approval mail at their own address with workspace-bound links, approve, and get their pieces to post by hand. All AI work is paid from their credits. The owner workspace 0 is unchanged.

**Architecture:**
- **Mail out** goes through one helper per question:
  - who receives it: `mkt_notice_to`;
  - the From name: `mkt_mail_from_name`;
  - the subject tag: `mkt_tag`;
  - the approval link: `mkt_act_url`.

  Each helper returns today's value for workspace 0 and the member's value for w > 0.
- **Mail in** is read once in workspace 0. `mkt_route_mail` picks the workspace from the verified sender, then runs the existing `mkt_ingest` inside that workspace. `mkt_sender_ok` and the caps become workspace-aware.
- **The pipeline is opened to members.** The Phase 1 job kinds join `MKT_MEMBER_JOB_KINDS`, so M3's metering pays for them.
- **Approve without publishing.** For members, APPROVE ends in "post by hand", because member publishing is M5.
- **The dashboard** gets a Campaigns tab and a "New campaign" form. The form writes the same `mails` row and `make_brief` job that a mailed command does.

**Tech Stack:** PHP 8.3 + SQLite (PDO), plain JS. Tests: `sh tests/run.sh [filter]` (PHP; the filter matches test function names; PHP at C:/php) and `node --test tests/*.test.js`.

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-multiuser-design.md`, sections:
- 6.3 (mail From / brand);
- 6.6 (email commands and approvals);
- 6.7 (by_hand before review);
- 6.8 (out-of-credits);
- 6.11 (spoofed From, rate limit of new campaigns at 20/day, A/B isolation);
- 6.13 (M4).

Also read the carry-over notes:
- `docs/superpowers/notes/2026-12-27-marketing-saas-m1-carryover.md`. Its M4 item, the media URL `w<N>/` prefix, is Task 2.
- `docs/superpowers/notes/2026-12-28-marketing-saas-m2-carryover.md`. Its M4 items are Tasks 2, 4 and 5.
- `docs/superpowers/notes/2026-12-28-marketing-saas-m3-carryover.md`. F5 and r1 are Task 1.

## Global Constraints

- **Owner workspace 0 is unchanged.**
  - Its mail intake, caps (`MKT_CMD_PER_DAY` 10, `MKT_REPLY_PER_DAY` 20), local-submit trust, approval mail, subject tag `[MA-<cid>v<n>]`, act links `https://thesunny.in/marketing-agent/act.html?t=<tok>` and media URLs stay byte-for-byte.
  - Every existing Phase 1/2 and M1–M3 test stays green unchanged, except where a task names the one test it edits.
- **Who gets member mail.** A member mail goes only to the member's registered, verified email: `users.email` of the workspace's user, with `users.verified_at` not NULL. It never goes to `owner_emails`, to the From of an inbound mail, or to `contact_email`.
- **No failure mails to members.** Members get only these mails:
  - the approval mail;
  - the clarification and "reply not used" notices that Phase 1 already sends;
  - the decision confirmation;
  - the publish summary (post by hand);
  - one out-of-credits notice per mailed command.

  Job-failure mails (`notify_fail`) and budget mails are never sent for w > 0.
- **Member subject tag** is `[MA<w>-<cid>v<n>]`, for example `[MA5-3v1]`. The owner tag regex `/\[MA-(\d+)v(\d+)\]/` must not match it.
- **Member act link** is `https://thesunny.in/marketing-agent/act.html?w=<w>&t=<tok>`. The token is looked up only in workspace `w`. A missing, wrong or non-active `w` gives the same answer as a bad token: state `invalid`, "This link is not valid."
- **From name** for w > 0 is `<brand name> via Sunny AI`. The From address stays `marketing-agent@thesunny.in`. There is no Reply-To (see the rulings).
- **Inbound authentication** for members uses the same DKIM/DMARC/rspamd reading as the owner (`auth_serv_id`, aligned `header.d` / `header.from`). Local-submit trust never applies to members. Mail that fails is dropped with no reply.
- **Member caps:** `MKT_MEMBER_CMD_PER_DAY = 20` commands per workspace per 24 h, shared by mail commands and dashboard "New campaign". Replies: 20 per 24 h.
- **Member job kinds after M4:** `kb_refresh`, `mydata_pdf`, `make_brief`, `render_piece`, `send_approval`, `reply`, `revise`. These stay refused for members until M5: `publish`, `social_import` and `notify_fail`.
- **Member route rules (as M1–M3):**
  - routes go through `mkt_member_route` / `mkt_member_guard`;
  - CSRF on every POST; read-only workspaces get 403 on writes;
  - 422 for validation, 409 for limits, 429 for rate limits, 404 for "not in this workspace";
  - the front-end shows `msg`.
- **Repo is public:** no secrets, no real customer data, no private company names.
- **Look:** skeuomorphic walnut/brass desk look.
  - The `mkt.js` cache-buster becomes `v=21.7`, and `mkt-act.js` becomes `v=21.1`.
  - Both values are set in `build.js` (V + suffix), then run `node build.js`. Never hand-edit generated HTML.
- **Commits** end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Rulings made while planning (record in the ledger; each has its cost if wrong)

- **No Reply-To on member mail.** This deviates from spec 6.3, which says "Reply-To is the workspace's contact email".
  - All agent mail goes to the member themselves, and replying to the approval mail is how a member asks for changes (Phase 1). A Reply-To of `contact_email` would send those replies away from the agent.
  - `contact_email` is still used in the brand's contact line.
  - Cost if wrong: one option added to the `mail_send_html` calls.
- **Plan source of truth (M3 F5).** The marketing plan comes from the `subscriptions` row with `project_slug = 'marketing-agent'`. `users.plan_id` is only a fallback. Details are in Task 1.
  - Cost if wrong: admin-extended members could get the wrong limits.
- **Routing by sender.**
  - An address in workspace 0's `owner_emails` always goes to workspace 0, even when a member has the same address.
  - Any other address that matches a verified member with at least one active workspace goes to that member.
  - Everything else goes to workspace 0's `mkt_ingest`, which ignores it as `not_owner`, as today.
  - Cost if wrong: an owner who is also a member cannot mail into their member workspace.
- **Workspace choice for a member mail:**
  1. a `[MA<w>-…]` tag naming one of the sender's own workspaces;
  2. otherwise a `[Brand name]` subject part equal to one of their workspace names (case-insensitive, trimmed);
  3. otherwise their lowest workspace id.

  For w > 0 the approval mail header says `<brand> · Content Ready for Approval`, so the mail names the workspace used.
- **Member APPROVE in M4.**
  - Every piece becomes `by_hand`, with note `MKT_PUB_MEMBER_HAND` = `Post by hand: posting to your own accounts opens soon`. No publish job is queued.
  - The publish summary mail, with the media links, is sent right after the decision.
  - M5 replaces this with the review flags of spec 6.7.
  - Cost if wrong: none, because M5 rewrites the branch.
- **Owner budget estimate.** `plan_campaign` skips the owner budget estimate (`budget_left_usd`) for w > 0, because members are bounded by credits and the platform cap (M3).
- **Read-only workspaces.** A mail from a member whose workspace is read-only (M3 guard rule) is ignored with reason `read_only`, with no reply.
- **Members see refused mails.** Mails refused in a member workspace (`no_auth`, `rate`, `read_only`, `unknown_version`, `reply_cap`) appear in that member's dashboard request list as "Not accepted" with a plain reason, so a member whose Gmail forward fails DMARC learns why. The subject is shown with textContent only.
- **Parked for M6:** the crawler resume cursor, the `mkt_url_in_origins` hoist, caching of `mkt_brand()`, video Range support and animated WebP (M2 carry-over).

## Review Focus

1. **A display name holding another address**, such as `"owner@thesunny.in" <a@acme.example>`. Routing uses only the angle address (`mkt_addr`). It must never route on the display name. Test in Task 3.
2. **A brand name with quotes, CR/LF or a long emoji string in the From display name.** No header injection, and the name is clipped. Test in Task 2.
3. **A mailed command while the member has 0 credits.** Exactly one out-of-credits notice per command, never a loop, and none for dashboard commands. Test in Task 4.
4. **Double-clicking "Start campaign".** Only one request is sent, because the button is disabled while posting. Test in Task 6.
5. **Two members whose campaign ids collide (both have campaign #1).** Neither can open, decide or download the other's campaign through any route or link. Tests in Tasks 2 and 5.

---

### Task 1: Plan source of truth (F5) and a safe recover read (r1)

**Files:**
- Modify: `api/lib/mkt_credits.php`
- Modify: `worker/lib/dispatch.php`
- Test: `tests/mkt_credits_test.php`, `tests/mkt_credits_worker_test.php`

**Interfaces:**
- Produces: `mkt_user_plan(int $uid): array`, with the same return shape `['plan' => array, 'paid' => bool]`. Only the source changes.

- [ ] **Step 1: Write the failing tests** (`tests/mkt_credits_test.php`)
  - `test_user_plan_from_subscription_after_admin_extend`
    - Setup: a member with `users.plan_id` NULL, and a `subscriptions` row (`marketing-agent`, status `active`, ends = now + 30 days, `plan_id` = a non-trial plan whose projects include `marketing-agent` and with `mkt_max_websites` 3).
    - Assert: `mkt_user_plan($uid)['paid'] === true` and `mkt_user_limits($uid)['mkt_max_websites'] === 3`.
  - `test_user_plan_revoked_subscription_gives_trial_limits`
    - Setup: `users.plan_id` = that paid plan with `plan_ends` in the future, but the subscription status is `revoked`.
    - Assert: `paid === false` and `mkt_max_websites === 1`.
  - `test_user_plan_active_subscription_without_plan_id_uses_user_plan`
    - Setup: subscription `active` with `plan_id` NULL, and `users.plan_id` = a paid marketing plan.
    - Assert: `paid === true`.
  - `test_user_plan_expired_subscription_is_trial`
    - Setup: status `active`, but `ends` = now − 1.
    - Assert: `paid === false`.
- [ ] **Step 2: Run the tests.** Run `sh tests/run.sh user_plan`. Expected: FAIL.
- [ ] **Step 3: Implement `mkt_user_plan`.**
  1. `sub` is the user's `subscriptions` row for `marketing-agent`.
  2. If `sub.status = 'active'` and `sub.ends > now()`, the plan is the first match of:
     1. `plans[sub.plan_id]`;
     2. `plans[users.plan_id]`;

     where the plan must be non-trial and its projects must include `marketing-agent`. When one matches, return `paid => true`.
  3. In every other case, return `['plan' => mkt_trial_plan(), 'paid' => false]`.
  4. Update `mkt_test_plan()` in `tests/helpers.php` so it also upserts that subscription row (status `active`, the same ends and plan). This is the only helper change.
- [ ] **Step 4: Write the failing r1 test** (`tests/mkt_credits_worker_test.php`)
  - `test_recover_settled_read_error_leaves_job_running`
    - Setup: a member job is `running`. `$GLOBALS['MKT_DISPATCH_FAKE']` throws a RuntimeException for `mkt_job_settled_ok` and calls every other function for real.
    - Assert, after `mkt_jobs_recover()`:
      - the job status is still `running`, with tries unchanged;
      - no ledger row was added for it;
      - `$GLOBALS['MKT_LOG']` has a line starting `ADMIN:` that contains `job <id>`.
- [ ] **Step 5: Implement.**
  - In `mkt_jobs_recover`, call `mkt_job_settled_ok` through `mkt_call`.
  - When it throws, log `ADMIN: job <id> left running: could not read its credit hold (<err>)`, then `continue`. Do not run `job_fail` or the unhold.
- [ ] **Step 6: Run the tests.** Run `sh tests/run.sh`. Expected: all pass. Note the count in the report.
- [ ] **Step 7: Commit:** `mkt credits: marketing plan from the subscription row, recover leaves job running when its hold cannot be read`

### Task 2: Workspace-aware mail out and approval links

**Files:**
- Modify: `api/lib/mkt_email.php`, `api/lib/mkt_act.php`, `api/lib/mkt_jobs.php`, `api/lib/router.php`, `site/js/mkt-act.js`
- Test: `tests/mkt_email_test.php`, `tests/mkt_act_test.php`, `tests/mkt_jobs_test.php`, `tests/site.test.js` (or the existing act-page node test)

**Interfaces:**
- Produces (all in `mkt_email.php`):
  - `mkt_notice_to(): array` returns `mkt_owner_emails()` for w = 0. For w > 0 it returns `[users.email]` of `mkt_ws_user(w)` when `verified_at` is not NULL, and `[]` otherwise.
  - `mkt_mail_from_name(): string` returns `MKT_MAIL_NAME` for w = 0. For w > 0 it returns `<name> via Sunny AI`, where name is `mkt_brand()['name']` with CR, LF, `"`, `<` and `>` removed, whitespace collapsed and the result clipped to 60 characters. An empty name becomes `Sunny AI Marketing Agent`.
  - `mkt_tag(int $cid, int $n): string` returns `[MA-<cid>v<n>]` for w = 0 and `[MA<w>-<cid>v<n>]` for w > 0.
  - `mkt_act_url(string $tok): string` returns `MKT_ACT_URL . $tok` for w = 0 and `https://thesunny.in/marketing-agent/act.html?w=<w>&t=<tok>` for w > 0.
- Consumes: `mkt_ws_current()`, `mkt_ws_user()`, `mkt_ws_media_url_base()`, `mkt_brand()`.

- [ ] **Step 1: Write the failing tests.**
  - `test_member_approval_mail_goes_to_member_only`
    - Setup: member A owns ws1 with `brand_name` "Acme Tools". Workspace 0 has `owner_emails` `owner@example.in`. A version is rendering in ws1.
    - After `send_approval()`, assert:
      - `TS_MAIL_FAKE` holds exactly 1 mail, to A's email;
      - the subject contains `[MA1-` and the html contains `act.html?w=1&amp;t=`;
      - media URLs contain `https://thesunny.in/mkt-media/w1/`;
      - the html header contains `Acme Tools · Content Ready for Approval`;
      - `mkt_mail_from_name() === 'Acme Tools via Sunny AI'`.
  - `test_owner_approval_mail_unchanged`
    - Setup: workspace 0.
    - Assert: the subject ends with `[MA-<cid>v1]`, the links are `act.html?t=` with no `w=`, the media base is `https://thesunny.in/mkt-media/<key>/`, and the header is `AI Marketing Agent &middot; Content Ready for Approval`.
  - `test_member_notice_never_to_owner`
    - Setup: in ws1, call `send_notice('x', 'y')`.
    - Assert: one mail, to A. When A's `verified_at` is NULL: no mail and the result is `false`.
  - `test_from_name_header_safe`
    - Setup: `brand_name` `Acme "Tools"\r\nBcc: x@evil.example` followed by 80 more characters.
    - Assert: the result has no CR, LF or `"`, is at most 60 + 14 characters, and ends with ` via Sunny AI`.
  - `test_cross_brand_mail_no_leak`
    - Setup:
      - A owns ws1: "Acme Tools", contact `hi@acme.example`.
      - B owns ws2: "Bolt Bikes", contact `hi@bolt.example`.
      - Each has campaign #1, and `send_approval` plus a `send_notice` run in each.
    - Assert:
      - no mail of A contains `Bolt`, `bolt.example` or B's email;
      - no mail of B contains `Acme`, `acme.example` or A's email;
      - no member mail contains `Sunny Kumar`.
  - `test_act_link_bound_to_workspace` (in `mkt_act_test.php`, through the router closures)
    - Setup: a token issued in ws1.
    - Assert:
      - GET with `w=1` gives state `ready`;
      - `w=2` (B's workspace, which also has campaign #1) gives `invalid`;
      - no `w` gives `invalid`;
      - `w=abc` gives `invalid`;
      - `w=1` after `mkt_workspaces.status = 'suspended'` gives `invalid`;
      - POST with `w=2` changes nothing in ws1 or ws2.
  - `test_member_confirmation_mail_tag_and_text`
    - Setup: approve through a token in ws1.
    - Assert:
      - the confirmation goes to A, and the subject contains `[MA1-1v1]`;
      - the text says `Approved: <name> v1. Your pieces are ready to post by hand; the next mail has the files.`;
      - the ws0 text is unchanged.
  - `test_member_job_fail_queues_no_notify` (`mkt_jobs_test.php`)
    - Setup: in ws1, `job_fail` runs three times on one job.
    - Assert: the status is `failed` and there is no `notify_fail` row. The ws0 behaviour is unchanged (the existing test).
  - Node test `act page sends the workspace`
    - Setup: load `site/js/mkt-act.js` in the existing vm harness with `location.search = '?w=3&t=abc'`.
    - Assert: the GET URL contains `w=3&t=abc`, and the POST body JSON has `w: '3'` and `t: 'abc'`.
    - The page code passes no `w` when the query has none.
- [ ] **Step 2: Run the tests.** Run `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.**
  - Replace every owner-recipient, From-name, `[MA-…]` and act-URL use in `send_notice`, `send_approval`, `send_publish_summary`, `act_do`'s confirmation, and the `mkt_approval_body` links and media base with the four helpers and `mkt_ws_media_url_base()`.
  - The approval header text for w > 0 is `<brand> · Content Ready for Approval`.
  - In `act_do`, the member approve confirmation copy is: subject `Approved: <tag>`, text `Approved: <name> v<n>. Your pieces are ready to post by hand; the next mail has the files.`, page message `Approved. Your pieces are ready to post by hand: you will get a mail with the files.`
  - Router: both `/api/mkt/act` routes read `w`, from the GET query or the POST body.
    - absent: `mkt_ws_use(0)`;
    - `ctype_digit` and > 0 with an `mkt_workspaces` row in status `active`: `mkt_ws_use(w)`;
    - otherwise: return the `invalid` describe answer without touching any DB.

    Keep the IP rate limit as it is.
  - `job_fail`: queue `notify_fail` only when `mkt_ws_current() === 0`.
  - `mkt-act.js`: pass `w` through when it is present.
- [ ] **Step 4: Run the full suites.** Expected: all pass.
- [ ] **Step 5: Commit:** `mkt mail: member mail to the member only, brand From name, workspace-bound act links and tags`

### Task 3: Inbound mail routing per workspace

**Files:**
- Modify: `api/lib/mkt_mail.php`, `api/lib/mkt_member.php`, `worker/lib/imap.php`
- Test: `tests/mkt_mail_test.php`, `tests/mkt_dispatch_test.php` (the imap_handle cases)

**Interfaces:**
- Consumes: `mkt_notice_to()` and `mkt_tag` (Task 2); `mkt_ws_list(int $uid)` (M1); `mkt_ws_use`.
- Produces:
  - `mkt_mail_auth_ok(string $addr, array $headers): bool` is the DKIM/DMARC/rspamd part of today's `mkt_sender_ok`, moved out without change.
  - `mkt_sender_ok(string $from, array $headers): array` keeps its return shape.
    - The allowed list is `owner_emails` for w = 0 and `mkt_notice_to()` for w > 0.
    - `mkt_local_submit_ok` is tried only for w = 0.
  - `mkt_member_read_only(int $uid, int $w): bool` is the read-only rule now inline in `mkt_member_guard`, moved out. The guard uses it.
  - `mkt_route_mail(array $m): array` returns `mkt_ingest`'s result plus `'ws' => int`. It always ends in workspace 0.
  - Constant `MKT_MEMBER_CMD_PER_DAY = 20`.

- [ ] **Step 1: Write the failing tests.** These use `mkt_test_member`, verified members, and AR = `Authentication-Results: mail.thesunny.in; dkim=pass header.d=acme.example; dmarc=pass header.from=acme.example`.
  - `test_member_mail_routes_to_own_workspace`
    - Setup: From `a@acme.example` with AR.
    - Assert: `ws === 1`, kind `command`; ws1 has 1 `mails` row and 1 `make_brief` job; ws0 has no new `mails` row; the current workspace afterwards is 0.
  - `test_member_mail_dmarc_fail_dropped`
    - Setup: `dmarc=fail`.
    - Assert: kind `ignored`, reason `no_auth`; the row is in ws1; no job; `TS_MAIL_FAKE` is empty.
  - `test_member_mail_dkim_other_domain_dropped`
    - Setup: only `dkim=pass header.d=evil.example`.
    - Assert: `no_auth`.
  - `test_member_local_submit_not_trusted`
    - Setup: headers built exactly like the passing owner local-submit fixture, but with A's address.
    - Assert: `no_auth`.
  - `test_display_name_address_not_used`
    - Setup: From `"owner@example.in" <a@acme.example>`, where `owner@example.in` is in `owner_emails`.
    - Assert: `ws === 1`.
  - `test_owner_address_wins_over_member`
    - Setup: a member signed up with an owner address.
    - Assert: the mail goes to ws 0 (the existing owner path).
  - `test_unknown_sender_stays_ws0_not_owner`: reason `not_owner`, and the row is in ws0, as today.
  - `test_unverified_member_not_routed`: `verified_at` NULL gives `ws === 0` and `not_owner`.
  - `test_member_brand_subject_picks_workspace`
    - Setup: A has ws1 "Acme Tools" and ws2 "Bolt Bikes" (`mkt_test_plan` with `mkt_max_brands` 2).
    - Assert: the subject `[bolt bikes] Diwali post` gives ws 2, and no tag gives ws 1.
  - `test_member_reply_tag_routes_by_ws`
    - Setup: ws2 has version 1 of campaign 1, status `sent`. Subject `Re: x [MA2-1v1]`.
    - Assert: ws 2, kind `reply`.
  - `test_member_tag_of_foreign_ws_not_used`
    - Setup: A sends `[MA9-1v1]`, where ws9 is B's.
    - Assert: ws 1, ignored with reason `unknown_version`, and nothing written in ws9.
  - `test_member_command_cap_shared_with_dashboard`
    - Setup: ws1 already has 20 `command` rows in the last 24 h, 5 of them with `auth_result = 'dashboard'`.
    - Assert: the next mail is ignored with reason `rate`.
  - `test_owner_cap_still_10`: the existing owner cap test still passes unchanged (no edit).
  - `test_member_read_only_mail_ignored`
    - Setup: the ws1 status is `suspended`.
    - Assert: ignored with reason `read_only`, no job.
  - `test_imap_handle_duplicate_member_mail`
    - Setup: the same Message-ID twice from A.
    - Assert: the second `imap_handle` returns the Processed folder (the kind is looked up in ws1).
- [ ] **Step 2: Run the tests.** Run `sh tests/run.sh member_mail` and the other new names. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - **`mkt_route_mail`:**
    1. `addr = mkt_addr(from)`. If `addr` is empty or in ws0 `owner_emails`, return `mkt_ingest($m) + ['ws' => 0]`.
    2. Look up the user by `norm_email(addr)` with `verified_at` not NULL and `blocked = 0`. Take that user's workspaces with status `active`, or `suspended` (so suspended members are logged as `read_only` in their own workspace). If there are none, use the ws0 path.
    3. Pick the workspace by the rulings order.
    4. Run `mkt_ws_use(w)`, then `mkt_ingest($m)` in `try`, and `mkt_ws_use(0)` in `finally`.
  - **`mkt_ingest` for w > 0:**
    - The tag regex is `/\[MA(\d+)-(\d+)v(\d+)\]/`, and it is honoured only when the first number equals w.
    - Any `[MA…]` tag that does not resolve gives `unknown_version`.
    - Caps: `MKT_MEMBER_CMD_PER_DAY` and `MKT_REPLY_PER_DAY`.
    - Before the caps, when `mkt_member_read_only(uid, w)` is true, ignore with reason `read_only`.
  - **`imap_handle`:** call `mkt_route_mail`. Do the duplicate-kind lookup inside `r['ws']`, then return to 0.
- [ ] **Step 4: Run the full suites.** Expected: all pass, with no owner test edited.
- [ ] **Step 5: Commit:** `mkt mail: route member mail by verified sender, DKIM/DMARC for members, per-workspace caps`

### Task 4: Open the member pipeline (worker, plan, approve, brand fixes)

**Files:**
- Modify: `worker/lib/dispatch.php`, `api/lib/mkt_plan.php`, `api/lib/mkt_publish.php`, `api/lib/mkt_act.php`, `worker/lib/render.php`, `api/lib/mkt_mydata.php`, `tests/helpers.php`
- Test: `tests/mkt_worker_ws_test.php`, `tests/mkt_credits_worker_test.php`, `tests/mkt_publish_test.php`, `tests/mkt_render_test.php`, `tests/mkt_mydata_ws_test.php`

**Interfaces:**
- Consumes: Tasks 2 and 3; M3 `mkt_job_reserve` / `mkt_job_settle` / `mkt_credits_stop`.
- Produces:
  - `MKT_MEMBER_JOB_KINDS` (the Global Constraints list);
  - constant `MKT_PUB_MEMBER_HAND`;
  - the test hook `$GLOBALS['MKT_MEMBER_KINDS_TEST']` is removed, together with its uses in tests and helpers.

- [ ] **Step 1: Write the failing tests.**
  - `test_member_command_end_to_end`
    - Setup: copy the fake-provider pattern of `tests/mkt_e2e_test.php`. Member A has 100 trial credits. A mail command is routed to ws1, then worker rounds run until idle.
    - Assert:
      - ws1 has the campaign with version 1 in status `sent`;
      - exactly one approval mail went, to A;
      - `credit_ledger` has `spend` rows with usage not NULL and refs starting `job:w1:`;
      - ws0 has no campaign.
  - `test_member_publish_still_refused`: a `publish` job in ws1 ends `failed` with the error `not available for member workspaces yet`.
  - `test_member_plan_ignores_owner_budget`
    - Setup: ws1 setting `budget_inr_month` = `0`.
    - Assert: `plan_campaign` creates its pieces (> 0), and no `budget_stop` event is written.
  - `test_member_approve_by_hand_and_summary`
    - Setup: approve by token in ws1.
    - Assert:
      - every publication row is `by_hand` with note `MKT_PUB_MEMBER_HAND`;
      - there are 0 `publish` jobs;
      - exactly one summary mail went, to A, containing `Post by hand` and `https://thesunny.in/mkt-media/w1/`;
      - `campaigns.publish_summary_at` is set.
  - `test_owner_approve_unchanged`: the existing ws0 approve tests pass unchanged (no edit).
  - `test_member_out_of_credits_mail_command_notice`
    - Setup: A has total credits 0. A mailed command is routed, then two worker rounds run.
    - Assert:
      - the `make_brief` job is `failed` with an error starting `Out of credits`;
      - exactly one mail went, to A, with subject `AI Marketing Agent – out of credits`, and its text contains the job error and `https://thesunny.in/marketing-agent/dashboard/#credits`;
      - a dashboard-origin command (`auth_result = 'dashboard'`) in the same state sends no mail.
  - `test_brand_logo_cleared_on_file_delete`
    - Setup: ws1 `brand_logo` = id 4. Delete My Data file 4.
    - Assert: the `brand_logo` setting is `''`. Deleting another file leaves it.
  - `test_render_ignores_non_image_logo`
    - Setup: `brand_logo` points at a PDF row, or at an image row whose file is missing.
    - Assert: `render_piece` completes with the initials badge and no exception.
  - `test_member_default_bg_prompt_no_owner_colours`
    - Assert: the ws1 default background prompt contains the brand colours and not `navy`. The ws0 default prompt is unchanged.
- [ ] **Step 2: Run the tests.** Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Extend `MKT_MEMBER_JOB_KINDS` and drop the test hook.
  - Guard `plan_campaign`'s budget block with `mkt_ws_current() === 0`.
  - `pub_enqueue` for w > 0: insert every piece as `by_hand` with `MKT_PUB_MEMBER_HAND` and queue no job.
  - `act_do`: after commit, when w > 0 and the action is approve, call `send_publish_summary(cid)` in a try/catch that logs the event `publish_summary_fail`.
  - `mkt_credits_stop`: when w > 0, the kind is `make_brief`, the mail row's `auth_result` is not `dashboard`, and its `reason` is not yet `credits_notice`:
    1. send the out-of-credits notice through `send_notice`;
    2. set `mails.reason = 'credits_notice'`.
  - The `mydata_file_delete` hook clears `brand_logo` when it equals the deleted id.
  - `render_piece`: use the logo only when the `mydata_files` row has `kind = 'image'` and the file exists.
  - Member default bg prompt: `soft flowing shapes in <c1>, <c2> and <c3> light`.
- [ ] **Step 4: Run the full suites.** Expected: all pass. Report every existing test you edited; only the removal of the hook is allowed.
- [ ] **Step 5: Commit:** `mkt worker: member campaigns run on credits, approve gives post-by-hand pieces, brand logo checks`

### Task 5: Member campaign API

**Files:**
- Modify: `api/lib/mkt_member.php`
- Test: `tests/mkt_member_campaign_test.php` (new)

**Interfaces:**
- Consumes:
  - `mkt_campaigns`, `mkt_campaign`, `mkt_decide`, `mkt_pack` and `mkt_job_retry` (owner functions, which run on the current workspace);
  - `MKT_MEMBER_CMD_PER_DAY` and `MKT_MEMBER_JOB_KINDS`.
- Produces these routes. All go through `mkt_member_route`.
  - **GET `/api/mkt/my/campaigns?status=`** returns `mkt_campaigns(status)`, with each row's `budget_used` removed, plus `requests: mkt_member_requests()`.
  - **GET `/api/mkt/my/campaign?id=`**
    - Returns `mkt_campaign(id)` with `budget_used` removed, plus `stopped: [{job_id, kind, error, out_of_credits}]`.
    - `stopped` lists the `failed` render_piece, send_approval, revise and reply jobs whose piece or version belongs to this campaign.
    - A campaign that does not exist gives 404 `Campaign not found.`
  - **GET `/api/mkt/my/pack?version=`** returns `mkt_pack(version)` (a zip from the current workspace's media root).
  - **POST `/api/mkt/my/campaign-new`** `{text}`:
    - The text is trimmed. Fewer than 10 or more than 4000 characters gives 422 `Please describe the campaign (10 to 4000 characters).`
    - When `MKT_MEMBER_CMD_PER_DAY` `command` mails already exist in the last 24 h, it gives 429 `You can start 20 campaigns a day. Please try again tomorrow.`
    - Otherwise, in one `mkt_tx`, insert a `mails` row and a `make_brief` job, then return `{ok: true, mail_id}`. The row fields:
      - `message_id`: `dash:` + 24 hex characters;
      - `from_addr`: the member's email;
      - `subject`: the first line of the text, clipped to 120 characters;
      - `auth_result`: `dashboard`;
      - status `new`, kind `command`, reason `ok`.
  - **POST `/api/mkt/my/decide`** `{version_id, action, note}` calls `mkt_decide(..., client_ip(), 'member:<uid>')`.
  - **POST `/api/mkt/my/job-retry`** `{id}`:
    - Only a job in this workspace with status `failed` and a kind in `MKT_MEMBER_JOB_KINDS`. Anything else gives 404 `Job not found.`
    - On success it returns `mkt_job_retry(id)`.
  - **`mkt_member_requests(): array`** lists the last 50 `mails` rows of kind `command`, and of kind `ignored` with reason in (`no_auth`, `rate`, `read_only`, `unknown_version`, `reply_cap`). Each row has: `id`, `subject`, `received`, `source` (`dashboard` or `mail`), `campaign_id`, `state` and `message`.

    | Row | `state` | `message` |
    |---|---|---|
    | ignored, `no_auth` | `refused` | `We could not confirm this mail came from you (DKIM/DMARC). Send it from your registered address, or use New campaign here.` |
    | ignored, `rate` | `refused` | `Daily limit of 20 campaigns reached.` |
    | ignored, `reply_cap` | `refused` | `Daily limit of 20 replies reached.` |
    | ignored, `read_only` | `refused` | `Your workspace is read-only.` |
    | ignored, `unknown_version` | `refused` | `This reply did not match a campaign.` |
    | command with a `campaign_id` | `done` | — |
    | latest `make_brief` job queued or running | `working` | — |
    | latest `make_brief` job failed | `failed` | the job error |

    A `failed` row also carries `job_id` and `out_of_credits`, which is true when the error starts with `Out of credits` or `Video limit`.
  - **POST `/api/mkt/my/brand`** becomes a partial update: only keys present in the body are validated and written.

- [ ] **Step 1: Write the failing tests** (`tests/mkt_member_campaign_test.php`):
  - `test_campaign_new_creates_mail_and_job`
  - `test_campaign_new_text_length_422`: 9 characters and 4001 characters.
  - `test_campaign_new_cap_20_per_day_429`: 20 existing rows, of which 10 are mail commands.
  - `test_campaign_new_read_only_403`
  - `test_campaign_new_needs_csrf`
  - `test_member_campaign_other_member_404`
    - Setup: A has campaign #1. B has no campaigns.
    - Assert: B gets 404 from `campaign?id=1`, from `pack?version=1` and from `decide` with A's version id. A's campaign name is not in any response body. Nothing in ws1 changed.
  - `test_member_campaign_ids_collide_isolated`
    - Setup: A and B each have campaign #1, with different names.
    - Assert: each member sees only their own name.
  - `test_member_decide_actor_in_audit`: the `audit_log` row's actor is `member:<uid>`.
  - `test_member_job_retry_rules`: a failed own job gets requeued; a done job gives 404; a `publish` kind gives 404; another workspace's id gives 404.
  - `test_member_requests_states`: one each of done, working, failed out_of_credits (`out_of_credits === true`), refused `no_auth` (the message as in the table) and dashboard source.
  - `test_member_campaign_hides_budget_used`: neither the list nor the detail has the key `budget_used`.
  - `test_member_campaign_stopped_jobs`: a failed `render_piece` for a piece of the campaign is listed with `out_of_credits` true.
  - `test_member_pack_zip_from_ws_media`: the zip contains the ws1 file. A file of ws0 with the same `media_key` is never included.
  - `test_brand_post_partial_update`: POST `{tone: 'calm'}` keeps `brand_name` and the colours.
- [ ] **Step 2: Run the tests.** Run `sh tests/run.sh member_campaign` and the others. Expected: FAIL.
- [ ] **Step 3: Implement** the routes and helpers as listed.
- [ ] **Step 4: Run the full suites.** Expected: all pass.
- [ ] **Step 5: Commit:** `mkt member: campaigns, new campaign, decide, pack, retry and request list routes`

### Task 6: Member Campaigns tab and README

**Files:**
- Modify: `site/js/mkt.js`, `site/js/mkt-act.js` (only if Task 2 left something), `build.js`, `tests/site.test.js` (pins 21.6 → 21.7; `mkt-act.js` → 21.1), `tests/mkt_member_ui.test.js`, `deploy/mkt/README.md`
- Generated: run `node build.js` and commit the regenerated pages.

**Interfaces:**
- Consumes: the Task 5 routes and response shapes.

- [ ] **Step 1: Write the failing node tests** (`tests/mkt_member_ui.test.js`, existing vm harness):
  - `member campaigns tab posts a new campaign once`
    - Setup: fill the textarea and click `Start campaign` twice quickly.
    - Assert: exactly one POST to `/api/mkt/my/campaign-new` with `{text}`, and the button is disabled until the answer arrives.
    - After `ok`, the message `Started. You will get the approval mail in a few minutes.` is shown.
  - `member request out of credits shows Buy credits`: a `failed` request with `out_of_credits` renders a `Buy credits` button, and clicking it selects the `credits` tab.
  - `member failed request shows Retry`: Retry posts `/api/mkt/my/job-retry` `{id: job_id}`.
  - `member refused request shows reason`: the `message` text is shown; no HTML is parsed from the subject.
  - `member campaign view hides owner controls`
    - Assert: no `AI spend` text, and no `Regenerate` or caption-edit controls.
    - The pack link is `/api/mkt/my/pack?version=<id>`.
    - Approve posts `/api/mkt/my/decide`.
  - `member read-only disables new campaign`: with `read_only`, the form is disabled and a note is shown.
- [ ] **Step 2: Run** `node --test tests/*.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - Add the member tab `campaigns: ['Campaigns', …]`, placed after Overview. Top to bottom it holds:
    1. a "New campaign" box: a textarea (maxLength 4000, placeholder `What should the campaign be about? For example: 3 Instagram posts and 1 reel for our Diwali offer, in Hindi and English.`) and a `Start campaign` button;
    2. "Your requests", with state labels: working `Being made`, done `Ready`, failed `Stopped`, refused `Not accepted`;
    3. the campaign list.
  - Reuse `campaignList` / `showCampaign` with member branches; skip only the owner controls named in the tests.
  - Overview tile Credits: show `String(j.credits)`, without the `Coming soon` fallback.
  - Bump the cache-busters in `build.js`, then regenerate.
  - README: add an "M4" section with:
    - the deploy order, the same as M2 (worker rebuild with the api/lib sync; no nginx or Mailcow change);
    - the live checks:
      1. a member mail from Gmail with DKIM routes to their workspace;
      2. a spoofed From (sent without DKIM) is dropped with no reply;
      3. the approval link with `w=` works, and the same token with another `w` says "not valid";
      4. the owner flow is re-tested once.
- [ ] **Step 4: Run both suites.** Expected: all pass.
- [ ] **Step 5: Commit:** `mkt member: Campaigns tab with new campaign, requests and decisions; README M4`
