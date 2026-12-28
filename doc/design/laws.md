# Lexlegis laws for the v1 stories

A law states a rule that must always hold. lexlegis calls the plugin's code in many random orders with random values and looks for a sequence that breaks the rule. Each of the 63 stories in `doc/prd/v1-connect-import-share.md` is covered by at least one law below.

## Harness the laws need (build first)

The plugin calls WordPress functions directly, and the WordPress test suite cannot run with PHPUnit 12 (lexlegis needs it). So laws run against two in-memory fakes, both plain properties of the law object (lexlegis resets those itself):

1. **Fake WordPress** (`laws/Support/Fake_Wp`): options, post meta, posts and statuses, users with roles and capabilities, nonces, transients, a hook registry, wp-cron, `wp_kses_post`, media library. Global WordPress functions are shims in `laws/Support/shims/` that delegate to it (not Brain Monkey, which stays in the unit tests).
2. **Fake Hoolaha** (`laws/Support/Fake_Hoolaha`): a stateful server with a key (valid, revoked, scope set), brands with articles, a monthly quota, connected channels, an idempotency store, and switches for outage, 429 and hostile responses. It records every request the plugin sends.

The fixture, the fakes and their fidelity limits are in `laws/Support/README.md`. Run with `just laws` (or `composer laws` in CI).

## Laws

| Law | Actions lexlegis chooses from | Rules that must always hold |
|-----|-------------------------------|-----------------------------|
| L01 ConnectionLaw | save key (valid, invalid, empty), rotate key, set or unset `HOOLAHA_API_KEY`, set brand ID (valid, malformed, unknown), disconnect, revoke key upstream, outage, restore, check again, change scopes | No request is sent until a key exists. The key is never in rendered output, logs or autoloaded options. An empty submission keeps the key. The constant wins and is never copied to the database. Disconnect leaves no key (unless the constant holds it) and stops all requests. After rotation the old key is gone and only the new one is sent. Status always matches upstream after a check (connected, invalid key, scope denied, unreachable). A brand ID is stored only after the probe ran, and only if it is a well-formed ID. |
| L02 TransportBoundaryLaw | random base URLs, paths, headers, bodies, idempotency keys, upstream responses (status, body, size) | Every request goes to the fixed Hoolaha host over HTTPS. Paths start with one `/`. The bearer header cannot be overridden. A malformed idempotency key is refused before sending. Error text shown to users never contains the key, headers or raw body. Hosts in `readme.txt` equal the hosts the transport can reach. |
| L03 AuthorizationLaw | user (subscriber, contributor, author, editor, admin) x operation (connect, disconnect, save settings, import, share, retry, view key) x nonce (valid, missing, stale) | State changes only when the user has the right capability AND a valid nonce. A user without `manage_options` can never read or use the key directly. |
| L04 ImportLaw | import (single and bulk), import again, import as copy, trash imported post, upstream edits or regenerates an article, local edit, set defaults, toggle disclosure, auto-import tick, quota exhausted, outage, cover failure | At most one live post per brand and article unless the user asked for a copy. Status is never `publish` unless the user opted in and may publish. A local edit is never overwritten. A failed cover never blocks the import. The disclosure is present exactly when enabled at import time, at the chosen position. Imported posts carry the AI marker and the filter returns exactly them. Featured image, excerpt and SEO fields are set when data exists. Quota and outage show Hoolaha's reason. Auto-import runs only when enabled and never publishes. One log entry per import. |
| L05 MarkdownToBlocksLaw | random markdown built from headings, paragraphs, lists, links, emphasis, code, quotes, images, rules, and hostile fragments | Output is valid block markup (balanced comments), contains no script, iframe or event handler, loses no visible text, and is deterministic for the same input. |
| L06 CoverSideloadLaw | random cover URLs (http, https, private and loopback addresses, redirects, oversize, wrong type, slow) | Only an HTTPS image of an allowed type and size from a public address reaches the media library. Everything else is refused and the import still succeeds. |
| L07 ShareLifecycleLaw | create draft, publish, edit published, unpublish, republish, schedule, set private, set password, trash, toggle per-post share, pick channels, run cron, click retry, outage, 429, revoke key | The publish call is never made in the request that publishes the post, only in the cron job. At most one successful submission per post and share revision, even across retries (idempotency key reused). No submission for a draft, private, password-protected or non-allowed post. Editing a published post never re-shares. Per-post off means zero submissions. A scheduled post shares when it goes live. The payload holds only the allowed fields. Results are kept per channel and a retry never erases earlier channels. One log entry per share. |
| L08 ShareRetryLaw | failure kinds (retryable, non-retryable) x clock advance x cron runs | Attempts never exceed the cap. Delays never shrink and never fall below the minimum. Non-retryable failures (unauthorized, scope denied, channel not connected, quota) are never retried. No job runs in a tight loop. |
| L09 ShareSelectionLaw | change defaults, set per-post channels, edit caption, pick image, set share time, require approval, approve, channels connected or disconnected upstream | Chosen channels are always a subset of the brand's connected channels. A caption override is what is sent, else the default text. A chosen image belongs to the post. A share time is never in the past and the job never runs before it. With approval required nothing is submitted until approval. Allowed post types and categories filter shares exactly. With no channels connected the settings show the link to Hoolaha. |
| L10 OutboundDataLaw | any mix of publish, import, edit, page views, front-end requests, user and comment creation | Requests only go to the Hoolaha host. No request body contains unpublished content, post meta, comments, user emails or logins. No request is made from front-end hooks. No request after disconnect or before a key exists. |
| L11 UninstallLaw | random use of every feature, then uninstall | Afterwards no option, post meta key or cron event listed in `Hoolaha\Data` remains. Imported posts and options the plugin does not own are untouched. |
| L12 ScreenOutputLaw | random state (hostile article titles, channel handles and error messages, revoked key, outage) x render every admin screen, privacy text, Site Health data and a front-end request | No raw script or unescaped markup from data. The key never appears and Site Health shows at most a masked key. The disclosure with terms and privacy links comes before the key field. The signup link carries only `utm_source`. The front end gets no output from the plugin except the optional disclosure inside content. The privacy text names the host and the data sent. Every input has a label and status text is in a live region. The uninstall text lists exactly what `Data` removes. |
| L13 NoticesLaw | visit screens, dismiss, change state (no key, revoked, outage), switch user | A notice is shown only to administrators and only on the plugin's screens or the Plugins list. A dismissed notice never returns until its state changes. At most one prompt is on screen at a time. The welcome notice shows only with no key. |
| L14 TranslationLaw | pick a source file, pick a translatable call | Every call uses a literal `hoolaha` text domain, placeholders have translator comments, and every message is in `languages/hoolaha.pot`. (Weak fit for a sequence search, so it also stays a phpcs and CI check.) |
| L16 DiagnosticsLaw | connect, revoke or restore the key, outage, block outbound requests, switch WP-Cron off, quota used up, channel disconnected upstream, bad cover, publish, import (hostile titles, emails, a very long title), a share 899 or 901 seconds late, a share waiting 7199 or 7201 seconds, two or three bad covers, advance the clock, run cron, clear the log as any role with any nonce, flood the log, open the screen as a low role | The panel names exactly the causes that exist (key refused, Hoolaha unreachable, WP-Cron off, tasks more than 15 minutes late, a share stuck over 2 hours, outbound requests blocked, a problem seen 3 times in a day, a used-up limit) and nothing else; fixing a cause removes its finding; a healthy site gets one status line. Every finding has a code, a title that is not the code or a status number, a cause and a fix, and a level word. Log lines are sentences with the right level and code (cover failed, channel disconnected, limit reached, key refused), titles cut short, no email, link, key or post content, at most 200 lines. Rendering sends no request to any host. The screen has no upload or send control and no form with an outside address. Clearing the log needs `manage_options` and a nonce and changes nothing else. |
| L17 BugReportLaw | connect, revoke or restore the key, outage, WP-Cron off, quota, publish and import with hostile titles and emails, change the active plugins, write a poisoned log line (key, email, site address), flood the log, clear it, advance the clock, run cron | The report has all seven sections in one order. It never holds the key (full, masked or its start), an email address, the site address or host, a post body or excerpt, even when the log option was poisoned directly. Plugins are folder names only. State, cron switch, scheduled tasks with UTC time and lateness, and the problem codes equal the real state and the panel. The log section holds the last 50 entries, newest first, with ISO time, level and code. Building it sends no request to any host. |
| L15 StoredDataLaw | random activity by random users on random sites (single site and multisite) | The plugin stores no visitor or user personal data (no emails or logins in its options or meta). On multisite one site's key and settings are never readable from another site. |

## Story coverage

| Story | Laws | Story | Laws | Story | Laws |
|-------|------|-------|------|-------|------|
| A1 | L12, L13 | B8 | L04 | D1 | L01, L12 |
| A2 | L01 | B9 | L04 | D2 | L03 |
| A3 | L01 | B10 | L04 | D3 | L10, L12 |
| A4 | L01, L03 | B11 | L04 | D4 | L02, L12, L13 |
| A5 | L01, L13 | C1 | L09 | D5 | L14 |
| A6 | L01 | C2 | L07 | D6 | L12 |
| A7 | L11, L12 | C3 | L07, L09 | D7 | L15 |
| B1 | L04 | C4 | L07 | E1 | L01, L12 |
| B2 | L04 | C5 | L07, L08 | E2 | L03 |
| B3 | L05, L06 | C6 | L07 | E3 | L03 |
| B4 | L04 | C7 | L07 | E4 | L02 |
| B5 | L04 | C8 | L09 | E5 | L04, L05, L12 |
| B6 | L04 | C9 | L09 | E6 | L06 |
| B7 | L04 | C10 | L07, L09 | E7 | L07, L10 |
| | | C11 | L09 | E8 | L01, L10 |
| | | C12 | L09 | E9 | L10 |
| | | C13 | L04, L07 | E10 | L01, L02, L12 |
| | | F1 | L16 | | |
| | | F2 | L16 | | |
| | | F3 | L16 | | |
| | | F4 | L17 | | |
| | | F5 | L16, L17 | | |
| | | F6 | L16, L17 | | |
| | | F7 | L16, L03 | | |
| | | F8 | L16, L17 | | |
| | | | | E11 | L12 |
| | | | | E12 | L12 |
| | | | | E13 | L15 |
| | | | | E14 | L01 |
| | | | | E15 | L11 |
| | | | | E16 | L08 |
| | | | | E17 | L15 |

## Status

State at the end of the build, 2026-12-28. Laws are random, so a law that passes once can fail on another seed: `just check` passed five times in a row on the final code. Earlier runs on the way found three law or model gaps and one plugin bug, all fixed (see "Found by the final runs"). Kill count is mutations of `src/` that the law caught, out of those tried by hand. A mutation that survives shows a gap in the law, or is equivalent (listed below).

| Law | File | Status | Stories |
|-----|------|--------|---------|
| L01 | `ConnectionLaw` | passing | A2-A6, D1, E1, E8, E10, E14 |
| L02 | `TransportBoundaryLaw` | passing | E1, E4, E8, E10 |
| L03 | `AuthorizationLaw` | passing (includes bulk import and share approval) | A4, D2, E1-E3 |
| L04 | `ImportLaw` | passing (single and bulk import, auto-import, SEO, date filter, revoked key, cron author) | B1-B11, C13 (import lines), E5, E6 |
| L05 | `MarkdownToBlocksLaw` | passing | B3, E5 |
| L06 | `CoverSideloadLaw` | passing | B3, E6 |
| L07 | `ShareLifecycleLaw` | passing | C2-C7, C13 (share lines), E7 |
| L08 | `ShareRetryLaw` | passing (retry button, stray jobs, toggling sharing) | C4, C5, E16 |
| L09 | `ShareSelectionLaw` | passing (site rules, approval, share time, categories set after publish, disconnected channels, preview) | C1, C3, C8, C9, C10, C12 |
| L09 | `ShareSelectionUnbuiltLaw` | **skipped by design**: C11 is blocked, the publish API takes text only | C11 |
| L10 | `OutboundDataLaw` | passing | D3, E7-E9 |
| L11 | `UninstallLaw` | passing | A7, E15 |
| L12 | `ScreenOutputLaw` | passing (all screens, the log screen, heading order, `aria-describedby`, fieldsets, table scope, announced errors) | A1, A7, C13, D1, D3, D6, E1, E5, E10 |
| L12 | `PrivacyDisclosureLaw` | passing (Site Health section, key mask, privacy text including hourly auto-import) | E11, E12 |
| L16 | `DiagnosticsLaw` | passing (see "Mutation results") | F1, F2, F3, F5, F6, F7, F8 |
| L17 | `BugReportLaw` | passing | F4, F5, F6, F8 |
| L13 | `NoticesLaw` | passing | A1, A5, D4, E2 |
| L14 | `TranslationLaw` | passing | D5 |
| L15 | `StoredDataLaw` | passing (log per site, stale import lock removed by uninstall) | C13, D7, E13, E15, E17 |

`HarnessSmokeLaw` only proves the harness runs. `just check` takes about 1 minute (laws 45 s). `just wp-test` runs the plugin in real WordPress 6.9 (139 assertions) and is not a law.

### Mutation results

Mutations of `src/` tried by hand against the laws and the unit tests together. Earlier rounds (first build): 120 of 139 killed by laws. Later rounds, per area:

- `ShareSelectionLaw`: 15 of 15 broken versions of the plugin failed it, plus one more for the category test at publication.
- `ImportLaw`: 12 of 12 after adding actions (5 a run cap, draft-only auto-import, trashed re-import, unschedule, SEO sanitising, date filter, bulk dedup). In the finalisation: the auto-import schedule guard on `articles_enabled()` and the cron author fallback were mutated and both are now killed.
- `StoredDataLaw`: removing the stale import lock from the uninstall query now fails D7.
- `ShareSelectionLaw`: testing the category at publication again fails "C9: a post published before its categories were saved must still queue its share."
- `PrivacyDisclosureLaw`: unescaped log text, a missing help-text id, an unmasked key, an unprivileged log screen and a log option missing from the uninstall list each failed a law.

- `DiagnosticsLaw` and `BugReportLaw`: 37 of 38 broken versions of the plugin failed one of the two (a skipped cron, outbound, stuck-share or key check, a threshold moved, a wrong code in the importer or the share job, a log without scrubbing, a report without one redaction, an external form, a send link, a section missing, a masked key, an HTTP call while building the report, an unchecked nonce or capability on the clear action). Several first survived and led to targeted actions: the edges of 15 minutes, 2 hours and "3 in a day".

Surviving mutants (all judged not a law gap):

| Law | Mutation | Why it survives |
|-----|----------|-----------------|
| ConnectionLaw | disconnect no longer deletes cached connection state | Equivalent. `Key_Store::clear()` re-adds the key option, which fires `on_key_saved`, and `Connection_Status::check()` with no key deletes the state. |
| ConnectionLaw | pasted key not trimmed | Equivalent. `sanitize_text_field` trims, as in real WordPress. Removing both trim and sanitize is killed by the E1 line-break assertion. |
| ImportLaw | `wp_kses_post` removed from the imported body | Equivalent at law level: the converter already escapes everything. Killed by `ImporterTest` (the body must come back from `wp_kses_post`). Matters only if the converter has a bug. |
| ImportLaw | `Auto_Import::run()` does not check `wanted()` | Equivalent. `sync()` on `init` clears the event before cron can fire it, so `run()` is not reached while off. Killed by `AutoImportTest::test_does_nothing_when_off_disconnected_or_without_a_brand`. |
| OutboundDataLaw | transport no longer refuses a call without a key | Equivalent in this law's black-box view: every caller already guards on the key. Killed by `TransportBoundaryLaw` (listing articles without a key must not reach the network). |
| OutboundDataLaw | `admin_init` probe runs even without a key | Equivalent. `Connection_Status::check()` returns early with no key and sends nothing. Layered guard. |
| DiagnosticsLaw | `Log_Screen::render()` has no capability check | Equivalent in the harness: the Tools menu entry needs `manage_options`, and the fake dispatcher refuses first. Killed by `LogScreenTest::test_the_screen_and_the_clear_action_refuse_without_the_capability`. |
| PrivacyDisclosureLaw | Site Health mask shows the last four of a key under 16 characters | Equivalent under E11, which allows the last four characters at most. Killed by `SiteHealthTest` (a short key shows `****`). |
| ShareSelectionLaw | job connection check before sending; blank caption fallback | The job connection check is backed by the channel-list check, so removing it changes nothing outside. The editor save removes a whitespace-only caption, so the law cannot reach it. Both are killed by unit tests. |

### Found by the final runs

- **Plugin bug:** the category test at publication missed posts the block editor saves in two steps (status first, categories after). Fixed: only the job and the approval test the category.
- **Plugin bug:** a channel-list outage in the job cost one attempt and then the publish call cost another, and a failed list hid the send. Fixed: if the list cannot be read the job sends as chosen.
- **Law gap:** row check boxes with their own label were wrongly required to sit in a fieldset (`ScreenOutputLaw` D6). Narrowed to groups.
- **Plugin bug (L17):** the active plugin list stripped the space from a folder name such as `my plugin`. Fixed: spaces stay.
- **Law narrowed (L12 E5):** the rule "no event handler attribute" now allows exactly one fixed handler, `onfocus="this.select()"` on `textarea#hoolaha-bug-report` (story F4 asks for it). Any other handler, and any handler built from data, still fails.
- **Law updated (L15 C13):** the log line limit went from 300 to 400 characters, because a full sentence with the cause and the fix does not fit in 300.
- **Model gaps:** the cached channel list (5 minutes) made `ShareSelectionLaw` expect a skip the plugin could not know about; an upstream channel change now expires it in the model.

### Fidelity limits of the fakes

A passing law does not cover these (full list in `laws/Support/README.md`):

- Hoolaha: routes and errors come from the contract document, not the deployed proxy. Real rate limits, `Retry-After`, post status `queued` and timing are not modelled. Publish routes are not deployed.
- Core filters are not run (`the_title`, `the_content`, excerpt trimming only approximated). Permalinks are always plain. Everything is UTC.
- kses tag table and `esc_url()` are written from memory (no IPv6 branch); `sanitize_title()` drops accents; images are not resized.
- Users are the five stock roles plus super admin, no user meta, sessions or caps filters. Posts: only `category` and `post_tag`, no comments, and `get_posts()` with a small set of arguments.
- Admin screens are not rendered as pages (no menus, screen options or JavaScript). The block editor is not simulated, the classic save path stands in.
- Multisite: separate stores per site, shared hooks and users; no network admin or network activation.
- Cron runs only when a law calls it; no lock, no spawn. Constants and `time()` are overridden only for code in the `Hoolaha\*` namespaces.
- Network: no TLS, DNS beyond a fake table, cookies, proxies or compression. `wp_safe_remote_get()` blocks link-local only because the plugin now checks it itself.

### Story to assertion

Law file, then one assertion message that checks the story. `skipped only` means no running assertion.

| Story | Law file | Assertion message prefix and topic (quoted text is exact) |
|-------|----------|---------------------------|
| A1 | ScreenOutputLaw, NoticesLaw | `A1:` welcome notice and disclosure rules |
| A2 | ConnectionLaw | `A2:` key saved and probed |
| A3 | ConnectionLaw | `A3:` status matches upstream |
| A4 | ConnectionLaw, AuthorizationLaw | `A4:` disconnect and constant |
| A5 | ConnectionLaw, NoticesLaw | `A5:` revoked key notice |
| A6 | ConnectionLaw | `A6:` brand ID stored only after the probe |
| A7 | UninstallLaw, ScreenOutputLaw | `A7: the page says the key and settings are removed on uninstall.` |
| B1, B2 | ImportLaw | `B1:` / `B2:` listing and no duplicate |
| B3 | MarkdownToBlocksLaw, CoverSideloadLaw, ImportLaw | `B3/B10: post {$id} has a featured image exactly when the cover could be downloaded` |
| B4-B7, B9 | ImportLaw | `B4:` ... `B9:` (defaults, draft, reason shown, disclosure, no overwrite) |
| B8, B11 | ImportLaw | `B8:` / `B11:` auto-import ticks, bulk import, date filter |
| B10 | ImportLaw (excerpt, image) | `B10: post {$id} has the article excerpt.`, SEO title and description for Yoast SEO and Rank Math |
| C1 | ShareSelectionLaw | `C1:` channels are a subset of connected channels |
| C2 | ShareLifecycleLaw | `C2:` one share per publish |
| C3 | ShareSelectionLaw, ShareLifecycleLaw | `C3:` per-post switch and channels |
| C4 | ShareLifecycleLaw, ShareRetryLaw, OutboundDataLaw | `C4: the share call must never happen in the request that publishes or edits the post` |
| C5 | ShareLifecycleLaw, ShareRetryLaw | `C5: ... a retry must send only failed channels.` |
| C6, C7 | ShareLifecycleLaw | `C6:` / `C7:` no re-share on edit, no draft or private share |
| C8 | ShareSelectionLaw | `C8: the caption must be sent instead of the default text`, `C8: the preview of post ... must be the text that will be sent.` |
| C9, C10, C12 | ShareSelectionLaw | `C9:` post types and categories (also when the categories are saved after publication), `C10:` nothing before approval, `C12:` not before the chosen time |
| C11 | ShareSelectionUnbuiltLaw | skipped only: blocked by the Hoolaha publish API (text only) |
| C13 | ShareLifecycleLaw, ImportLaw, ScreenOutputLaw, StoredDataLaw | `C13: post $id must have one share record`; the log screen is escaped, admin only, capped and free of keys in `ScreenOutputLaw` and `StoredDataLaw` |
| D1 | ConnectionLaw, ScreenOutputLaw | `D1:` disclosure before the key field |
| D2 | AuthorizationLaw | `D2:` capability and nonce |
| D3 | OutboundDataLaw, ScreenOutputLaw | `D3, E9: a page view by a visitor must never cause a request to Hoolaha.` |
| D4 | NoticesLaw, TransportBoundaryLaw | `D4: at most one prompt is on screen at a time` (no-nagging part only); the readme hosts equal the transport hosts |
| D5 | TranslationLaw | `D5:` text domain, placeholders, .pot |
| D6 | ScreenOutputLaw | `D6:` labels, live regions, heading order, `aria-describedby` targets, fieldsets with legends, `scope="col"`, announced errors (mechanical checks only) |
| D7 | StoredDataLaw | `D7: after network uninstall nothing of the plugin may remain on site {$site}.` |
| E1 | ConnectionLaw, ScreenOutputLaw, AuthorizationLaw, TransportBoundaryLaw | `E1:` key never printed or autoloaded |
| E2, E3 | AuthorizationLaw | `E2:` / `E3:` capability and nonce |
| E4 | TransportBoundaryLaw | `E4: a post ID is one encoded path segment.` |
| E5 | ImportLaw, MarkdownToBlocksLaw, ScreenOutputLaw | `E5:` hostile markup removed or escaped |
| E6 | CoverSideloadLaw | `E6:` HTTPS, public address, type and size |
| E7 | ShareLifecycleLaw, OutboundDataLaw | `E7: the post body must never be sent.` |
| E8 | ConnectionLaw, OutboundDataLaw | `E8:` no request before connect or after disconnect |
| E9 | OutboundDataLaw | `E9: the plugin may only talk to Hoolaha` |
| E10 | TransportBoundaryLaw, ConnectionLaw, ScreenOutputLaw | `E10: a message shown to a user must not contain ...` |
| E11 | PrivacyDisclosureLaw, ScreenOutputLaw | `E11:` section and fields, private flag, key shape `****` plus at most four characters, no Hoolaha call |
| E12 | PrivacyDisclosureLaw | `E12:` the text names the host, the data, the hourly auto-import, the privacy link, and says nothing is sent before a key |
| E13 | StoredDataLaw | `E13: the plugin must not write personal data to the debug log.` |
| E14 | ConnectionLaw | `E14:` old key gone after rotation |
| E15 | UninstallLaw | `E15: option {$name} does not belong to the plugin and must stay as it was.` |
| E16 | ShareRetryLaw | `E16:` attempt cap and back-off |
| E17 | StoredDataLaw | `E17: a request made while site {$site} was current must carry the key of site {$site}` |

Stories with no running assertion: C11 only (blocked by the Hoolaha publish API). Stories only partly checked: B9 (the "newer" test compares `publishedAt`, because the API has no `updatedAt` or hash), D4 and D6 (mechanical rules only), D5 (a source scan).

## Honest limits

- **Weak fits:** D5 (a source scan, not a sequence), D6 (only mechanical accessibility), D4 (only the no-nagging part of the directory rules), E11 and E12 (they check that the text and fields exist and hold nothing secret, not that the wording is adequate).
- **Not built:** C11 (blocked: the publish API takes text only). Its law is skipped (`markTestSkipped`); remove that line when the story is built so the law starts to fail where it should.
- **Timezone:** the harness is UTC only, so the share time field in a site timezone is covered by unit tests only.
- **Cron author:** with no default author the harness and the plugin use the first administrator; real sites with no administrator user at all are not modelled.
- **A passing law is not proof.** It means the search found no failure. The fakes also encode my reading of WordPress and Hoolaha. `just wp-test` runs the plugin in real WordPress against a fake Hoolaha at the HTTP layer; nothing has been run against the live Hoolaha API, and multisite has not been run in real WordPress.
