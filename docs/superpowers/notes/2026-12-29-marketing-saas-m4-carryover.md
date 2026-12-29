# Marketing SaaS M4: carry-over notes

M4 (member campaigns and mail) is built on branch `marketing-saas`, commits af20487..659b6e9. Nothing is deployed.

Tests at the end of M4:
- PHP: 905 passed, 0 failed.
- `sh tests/run.sh member_`: 66 passed, 0 failed.
- Node: 161 passed, 0 failed.

## Rulings made while building M4
Each ruling ends with what it costs if it is wrong.

1. **No Reply-To on member mail.** This deviates from spec 6.3. Replies to the approval mail must reach the agent, and `contact_email` stays in the brand contact line. Cost if wrong: one option on `mail_send_html`.
2. **The plan comes from the `subscriptions` row** (M3 F5); `users.plan_id` is only the fallback. Cost if wrong: admin-extended members get the wrong limits.
3. **Routing by sender.** Mail always goes to ws0 if it comes from an address in `owner_emails`. Otherwise it goes to a verified, unblocked member. Anything else goes to ws0, where it is ignored as `not_owner`. Cost if wrong: an owner who is also a member cannot mail their member workspace.
4. **Workspace pick order:**
   1. the sender's own `[MA<w>-…]` tag;
   2. a `[Brand name]` subject part;
   3. the lowest workspace id.

   Cost if wrong: mail lands in the member's first workspace.
5. **Member APPROVE in M4.** Every piece becomes `by_hand` and the summary mail is sent right after the decision; M5 replaces this with spec 6.7. Cost if wrong: none, because M5 rewrites this branch.
6. **`plan_campaign` skips the owner budget for w > 0**, and no budget mail is sent for w > 0. Cost if wrong: none; members are bounded by credits and the platform cap.
7. **A mail to a read-only workspace is ignored with reason `read_only`.** Refused mails show in the member's request list as "Not accepted".
8. **Four existing tests were edited in Task 1:** `test_user_limits_trial_vs_paid` and three recover tests (through `mcw_fake` and `mcw_member`). The new plan source of truth and the `mkt_call` routing forced these edits. Cost if wrong: none.
9. **M2's `test_member_job_kind_guard` now uses a `publish` job as its example of a refused kind.** M4 opens `make_brief` to members. Cost if wrong: none.
10. **The member summary heading reads "Ready to post by hand"** (not "Posted"), and the body reads "Your pieces for X are ready to post by hand." Cost if wrong: two strings.
11. **The member decide route answers 422 for validation errors and 409 for a version that is already decided**, not 200 with `ok:false`. Cost if wrong: none.
12. **A stop on a mailed command that is not "Out of credits"** (the platform cap or the AI budget) sends a neutral "paused for now" notice. The notice says nothing was charged and asks the member to press Retry later; it no longer says "Buy credits". Cost if wrong: one string.
13. **A request waiting for a clarification gets the new state `clarify`**, shown as "Needs a detail". Cost if wrong: one state.
14. **A "Video limit" stop still shows "Buy credits" on the dashboard**, because the plan table says so, even though buying credits does not lift a plan limit. Cost if wrong: a confusing button while online pay is off.
15. **These final-review minors are deferred:**
    - the mail-side cap count can race with a dashboard start, so the count can reach 21;
    - the lowest-id fallback can pick a suspended workspace;
    - a spoofer can fill a member's request list with refused rows;
    - REQUEST CHANGES links still work in a read-only workspace.

## Tell the owner
- **Downgrade gap.** `user_set_plan` to a plan without marketing leaves an older active marketing subscription in place until its end date, so that member keeps the marketing limits. `sub_grant_plan` writes only the new plan's own projects.
- **The private company name already appears in public tests.** Examples: the `mkt_test_local_hdrs` host, plus some e2e and gst test strings. They were there before M4.
- **Fix the README pre-deploy SQL before using it.** The check flags anyone who ever had a paid marketing payment, including users whose plan has properly ended. Before deploy, narrow it to periods that are still running (for example, `users.plan_ends > now`), and do not re-grant expired users.

## Deferred minors (from the task reviews)
- **T1**
  - A job whose credit hold cannot be read stays `running` and logs an ADMIN line on every recover.
- **T2**
  - Member exceptions and events still use "owner" wording.
  - `w=01` is accepted as `w=1`.
  - The From header is tested only through the helper (`TS_MAIL_RAW` could check it in a real message).
  - The contact-email no-leak checks are vacuous for now.
- **T3**
  - There are two owner-address parsers: `mkt_owner_addrs` and `mkt_owner_emails`.
  - The first tag naming the sender's own workspace ends the search.
  - The read-only check runs without a credit tick.
  - The guard repeats two lookups.
  - The duplicate check is per workspace.
  - A member with an expired plan is judged on the stored balance.
  - The beta list is not checked on mail.
- **T4**
  - A failed member summary mail is never retried, because `pub_sweep` runs in ws0 only; due in M5.
  - The out-of-credits notice is claimed before it is sent, so a failed send is never repeated.
  - One test unsets a global outside its `finally`.
- **T5**
  - Two parallel campaign-new calls can give 500 (SQLITE_BUSY) instead of 429.
  - The request list runs one `json_extract` query per row.
  - `mkt_brand.php` has an empty if-block.
  - The brand route parses `body()` twice.
- **T6**
  - `readOnly` is set only when Overview loads.
  - The "Open campaign" link is an `href="#"` anchor.
  - Retry re-enables itself after a successful retry.
- **Fix wave**
  - The paused text can end in "..": `$err` already ends in a period.
  - The clarify mail says "send the command again" while the dashboard says "Start a new campaign"; the wording differs.
- **Parked for M6:** the crawler resume cursor, the `mkt_url_in_origins` hoist, a `mkt_brand()` cache, video Range support and animated WebP.

## Before deploy
Follow the M4 section of `deploy/mkt/README.md`:
1. Rebuild the worker together with the `api/lib` sync; no nginx or Mailcow change is needed.
2. Live checks:
   1. a member mail from Gmail with DKIM routes to the member's workspace;
   2. a spoofed From is dropped with no reply;
   3. an approval link with `w=` works, and another `w` gives "not valid";
   4. the owner flow is tested once more.

## Next: M5
- Member publishing to their own accounts.
- The spec 6.7 review flags, replacing post-by-hand.
- `social_import`.
- A summary retry for members.
