# Marketing SaaS M1 — rulings and carry-over items

M1 (workspace core) is built on branch `marketing-saas`, ending at 04e337d. These are the rulings made while it was
built, and the minor review findings deferred to later milestones. Plan for every later milestone (M2–M6) must read
this list.

## Rulings

- **Where the project row is created.** The `marketing-agent` project row is added by `INSERT OR IGNORE` at the end
  of `seed()`, not in `migrate()`.
  - Why: `seed()` adds the demo projects only when the projects table is empty, so a row added by `migrate()` would
    stop them being seeded.
- **`test_owner_routes_select_ws0`** wraps the route in `mkt_capture()`. It asserts only that the route does not
  throw "no workspace" and that workspace 0 is the one selected.
- **`projects_test`:** the expected project count changes from 8 to 9 because of the row above.
- **Test helper name.** The helper is `mkt_mcall()` in `tests/mkt_member_test.php`, because `mkt_call()` already
  exists in the worker.
- **`test_mktadm_posts_audited`** skips `POST /api/mkt/my/*`. Those routes are guarded for members, not audited as
  admin actions; onboarding writes its own audit row.
- **Member API status codes:** 422 for a validation error, 409 when the workspace limit is reached, 429 when rate
  limited. The front-end shows `msg` whatever the status.
- **Mailcow `thesunny.conf`** also returns 404 for `/mkt-media/` music folders and dot-files (an edge guard).
- **Cache-buster:** `mkt.js?v=21.4`.
- **Launch gate.** While the project is unpublished, only emails listed in the app setting `mkt_beta_emails` can
  use `/api/mkt/my/*`. Publishing the project lifts the gate.

## Deferred minors (pick up in the named milestone)

**M4 (member campaigns and mail):**

- `mkt_email.php:39` builds the media URL without the `w<N>/` prefix. It must use `mkt_ws_media_url_base()`.

**M6 (security suite):**

- Tests still needed:
  - POST `/api/mkt/act` through the router;
  - a suspended workspace is read-only;
  - project state `none` gives 403;
  - the CSRF error message is asserted.
- Status codes are not yet asserted in the onboarding tests.

**Before launch (publishing the project):**

- Expired members have no desk link to the read-only dashboard. Spec 6.2 says they may still view and download.
- `mkt.js` gaps:
  - when the session dies mid-load, the login note and the app both show;
  - an overview 409 `need:onboarding` is not sent to the onboarding form;
  - a network error on `/api/me` says "log in".
- No test checks that the JS copy of the category list matches `MKT_CATEGORIES` in PHP.

**Polish (any time):**

- `mkt_ws_test` hygiene:
  - `putenv` cleanup is not in `finally`;
  - the key test catches any RuntimeException;
  - the 0750 mode is not asserted.
- The `open_url` test is thin.
- The 200-character limit is checked on the input, not on the normalised result.
- The overview re-reads the workspace list.
- The open OAuth routes select workspace 0 before their own admin check. This is harmless.
- `/mkt-media/.foo`: a dot-file directly under the media root is not blocked. This gap is older than M1.
- A failed onboarding can leave an orphan `w<N>.sqlite` file. It is harmless because ids are never reused.
