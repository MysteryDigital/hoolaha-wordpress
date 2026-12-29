# Hoolaha WordPress plugin: v1 (connect, import, share)

Status: built, except C11 (blocked, see Remaining dependencies). Revised 2026-12-28 after reading the Hoolaha source and after the build.

## Problem and goal

Goal: increase signups at hoolaha.net. The plugin is free and goes to WordPress users. It lets a WordPress site use exactly two Hoolaha features without leaving WordPress:

1. Write WordPress articles with the Hoolaha article factory.
2. Post to social channels through Hoolaha when WordPress content is published.

A user needs a Hoolaha account to use either feature, so the plugin is a funnel: install, create an account, connect, get value.

## Scope rule

The plugin only enables the two features above. It does **not** configure Hoolaha. Brands, topics, the article schedule, regenerating articles, connecting social channels, plans and billing all stay on hoolaha.net. The plugin may link to them.

## Decisions

- **No AI disclosure from Hoolaha.** Hoolaha does not add one to posts or articles it produces. The plugin has its own option to add a disclosure to imported articles (story B7). It is off by default.
- **i18n uses the official WordPress way** (story D5). No custom translation system.
- **Connect with an API key.** Hoolaha has no OAuth for third-party apps. A user creates a key on hoolaha.net and pastes it into the plugin.
- **A channel disconnected after it was chosen is skipped, not sent.** When the job runs it re-reads the cached channel list and sends only to connected channels. A dropped channel is stored as `skipped` with the reason `channel_disconnected` and shown as "channel no longer connected". If the channel list cannot be read (outage), the job sends to the chosen channels as they are and lets Hoolaha refuse a gone one, so an outage costs one attempt, not two. The share fails only when no channel remains ("Channel no longer connected."), and nothing is sent. A skipped or failed channel can be retried once it is connected again. Hoolaha is not asked to refuse it (it would answer 422).
- **Approval needs only `publish_posts`.** With approval required, anyone who can publish posts (and edit that post) can approve. The post box says so.
- **Retry buttons only show when they work.** "Share again" and "Retry" render only when pressing them would queue a share.
- **Articles are pulled, not pushed.** The plugin reads from Hoolaha's article factory API. Hoolaha has no write path into a site, and the plugin does not need one.

## What the Hoolaha source says

| Question | Answer | Source |
|----------|--------|--------|
| Connect method | API keys only. A key carries a purpose scope (`mcp` or `articlefactory`). A leaked key limited to `articlefactory` cannot touch brands, connections or posts. | `docs/adr/0011`, `docs/adr/0012` |
| Article API | With an `articlefactory`-scoped key: per-brand `index.json`, article by slug (markdown body plus metadata), RSS feed, cover image, and a quota route. Read-only. Articles are markdown, so the plugin must convert them to blocks. | `articlefactory/adapter/http/routes.go`, `spec-articlefactory.md` |
| Cover images | Hotlinked from Pexels, or a generated cover that Hoolaha stores. | `spec-articlefactory.md` |
| Free tier | Defaults: 1 brand, 4 articles per month, 20 posts per day, 100 MiB storage, small daily AI caps. X publishing is not on Free. All set by env config, so they may change. | `billing/config.go` |
| Channel connection | Done on hoolaha.net (redirect OAuth for LinkedIn, X, Facebook; app password for BlueSky). One connection per platform per brand. | `spec-social-connections.md` |
| **Creating and publishing a post with an API key** | **Not possible today.** Composer and publishing are HTTP routes that accept a session only. The MCP server has no composer or publishing tools. | `composer/adapter/http`, `mcpserver` registrations |
| RSS auto-publish | Exists today. A tenant adds a feed URL to a brand. Hoolaha polls it, writes a short teaser, finds an image, and posts or drafts to chosen channels. | `spec-rss-autopublish.md` |

## Priorities

- **P1**: needed for the first release.
- **P2**: soon after.
- **P3**: later.

## User stories

### A. Discover, sign up, connect

| ID | P | Story |
|----|---|-------|
| A1 | P1 | As an admin who just activated the plugin, I see a short welcome screen that explains what it does and a "Create free Hoolaha account" button. The link carries a source tag (`utm_source=wordpress-plugin`) and no site data, so Hoolaha can count plugin signups. |
| A2 | P1 | As a new Hoolaha user, I paste an API key to connect, and the screen tells me which scope to give it and links to where I make one. |
| A3 | P1 | As an admin, I see the connection status (connected, invalid key, Hoolaha unreachable). |
| A4 | P1 | As an admin, I can disconnect, and I can supply the key through `wp-config.php` instead. |
| A5 | P1 | As an admin whose key was revoked, I get a clear notice with a reconnect action, and nothing else on my site breaks. |
| A6 | P1 | As an admin, I paste the ID of the Hoolaha brand whose articles this site imports, and the plugin checks it right away. The screen links to where the ID is shown in Hoolaha. This is a setting in the plugin and changes nothing in Hoolaha. |
| A7 | P2 | As an admin who uninstalls, I am told what is removed. My content stays. |

### B. Article factory to WordPress

| ID | P | Story |
|----|---|-------|
| B1 | P1 | As an editor, I see the articles the article factory produced for my brand and I can import one as a draft. |
| B2 | P1 | As an editor, importing the same article twice never creates a duplicate (the Hoolaha article ID is stored in post meta). |
| B3 | P1 | As an editor, an imported article is converted from markdown to native blocks, and its cover image is saved to the media library, not hotlinked. |
| B4 | P1 | As an editor, I set import defaults once: post status, author, category and tags. |
| B5 | P1 | As a site owner, nothing is published automatically unless I opt in. The default is draft. |
| B6 | P1 | As an editor, when Hoolaha has no articles, or my monthly quota is used up, I see Hoolaha's reason and a link to hoolaha.net. |
| B7 | P2 | As a site owner, I can turn on an option that adds a disclosure to imported articles. I set the text and whether it goes at the top or bottom. It is off by default, and Hoolaha adds none of its own. |
| B8 | P2 | As an editor, I can turn on automatic import, so new articles arrive on their own. |
| B9 | P2 | As an editor, an article already imported is never overwritten by a later sync. If Hoolaha has a newer version, I see that and can import it as a separate draft. |
| B10 | P2 | As an editor, imported articles set the featured image, excerpt and SEO title and description, compatible with common SEO plugins. |
| B11 | P3 | As an editor, I can bulk import and filter by date. |

### C. Post to channels when WordPress content changes

These stories depend on a new Hoolaha key scope (see open question 1). Hoolaha has no API-key route that creates or publishes a post today.

| ID | P | Story |
|----|---|-------|
| C1 | P1 | As an admin, I see the channels already connected in Hoolaha and choose which are the site defaults. If none are connected, a link takes me to hoolaha.net to connect one. |
| C2 | P1 | As an author, when I publish a post, a social post is created and sent to the default channels without extra steps. |
| C3 | P1 | As an author, I can turn sharing off for one post and choose channels per post, from a panel in the editor sidebar. |
| C4 | P1 | As an author, publishing never waits on Hoolaha. If the service is slow or down, my post publishes and sharing retries in the background. |
| C5 | P1 | As an author, I see the result per post and channel (queued, posted with a link, or failed with a reason), and I can retry a failure. |
| C6 | P1 | As an author, editing a published post does not re-share it unless I ask, so followers are not spammed. |
| C7 | P1 | As an author, drafts, private and password-protected posts are never shared, and scheduled posts share when they go live. |
| C8 | P2 | As an author, I can edit the caption per channel and see a preview before posting. |
| C9 | P2 | As an admin, I choose which post types and categories get shared. |
| C10 | P2 | As an admin, I can require approval before anything is posted. |
| C11 | P2 | **Blocked, not built.** As an author, the featured image goes with the social post, and I can pick another. The Hoolaha publish API takes text only. |
| C12 | P3 | As an author, I can pick the share time. |
| C13 | P3 | As an admin, I can see a log of all shares and imports. |

### D. Privacy, trust and platform rules

| ID | P | Story |
|----|---|-------|
| D1 | P1 | As an admin, I am told exactly what data goes to Hoolaha (post content, images, site URL) and when, with links to the terms and privacy policy, before I connect. Nothing is sent until I do. |
| D2 | P1 | As an admin, only users with the right capability can connect, change settings or import: `manage_options` for settings, `edit_posts` and `publish_posts` for per-post actions. |
| D3 | P1 | As a visitor, I see nothing from the plugin on the public site, apart from the disclosure when B7 is on. No tracking, no scripts. |
| D4 | P2 | As a wordpress.org reviewer, I find the plugin follows directory rules: external service disclosed in the readme, no locked features, no nagging prompts. |
| D5 | P1 | As a site owner who does not use English, I get the plugin in my language, using the official WordPress i18n system (rules below). |
| D6 | P2 | As a user of assistive technology, I can use every screen with a keyboard and screen reader. |
| D7 | P3 | As a multisite admin, each site connects on its own, and network uninstall cleans up each site. |

### D5 rules (official WordPress i18n)

- Every user-facing string uses a gettext function (`__()`, `_e()`, `_x()`, `_n()`, `esc_html__()` and so on) with the text domain `hoolaha`, which matches the plugin slug and the header.
- The `Text Domain` and `Domain Path: /languages` headers stay set in `hoolaha.php`.
- Text domains are literal strings, never variables or constants.
- Placeholders in translated strings carry a `/* translators: */` comment and numbered placeholders (`%1$s`).
- Plurals use `_n()`. Dates and numbers use `wp_date()` and `number_format_i18n()`.
- JavaScript strings use `@wordpress/i18n` and `wp_set_script_translations()`.
- Ship a `.pot` file in `languages/`, generated with `wp i18n make-pot`. Run it in CI so it never goes stale.
- Translations are served by translate.wordpress.org once the plugin is in the directory, so the plugin does not call `load_plugin_textdomain()` (not needed since WordPress 4.6).
- phpcs already enforces the text domain through `WordPress.WP.I18n`.
- Hoolaha's own article language is separate. Articles arrive in the language the brand uses, and the plugin does not translate them.

### E. Security and privacy: data access

Data the plugin handles: the Hoolaha API key (a secret), article content coming in from Hoolaha, and post content and images going out to Hoolaha.

| ID | P | Story |
|----|---|-------|
| E1 | P1 | As a site owner, the API key is stored as a non-autoloaded option, never printed back into any page, never in the page source, and never in logs, exports or error messages. A key set in `wp-config.php` is never copied into the database. |
| E2 | P1 | As a site owner, only administrators (`manage_options`) can connect, change or remove the key. Editors and authors cannot read it or use it directly. |
| E3 | P1 | As a site owner, every state-changing action (connect, import, share, retry, disconnect) checks a nonce and a capability on the server, whether it goes through admin-post, AJAX or the REST API. A REST route never uses `__return_true` as its permission callback. |
| E4 | P1 | As a site owner, the plugin talks only to the Hoolaha API host over HTTPS, with certificate checks on and a timeout, using `wp_remote_*`. The host is fixed in code or a documented constant, not taken from user input, so a pasted value cannot make the server call another address. |
| E5 | P1 | As a site owner, article content from Hoolaha is treated as untrusted. It is sanitised with `wp_kses_post` before it is saved, so it cannot add scripts, iframes or event handlers, even if Hoolaha or the connection is compromised. |
| E6 | P1 | As a site owner, an image URL from Hoolaha is downloaded only over HTTPS through WordPress's own safe functions (`wp_safe_remote_get`, `media_handle_sideload`). The file type and size are checked, and a URL that resolves to a private or local address is refused. |
| E7 | P1 | As an author, only content I chose to share leaves the site. Drafts, private posts, password-protected posts, post meta, comments, user lists and emails are never sent. Only the post fields the share needs (title, link, excerpt, chosen image) are sent. |
| E8 | P1 | As a site owner, nothing is sent to Hoolaha until I connect (D1), and disconnecting stops all calls at once. |
| E9 | P1 | As a site owner, the plugin collects no usage data or analytics and makes no calls home. The only outbound traffic is the two features I use. |
| E10 | P1 | As a site owner, when Hoolaha returns an error, I see a short generic message, never the raw response, headers or my key. The detail goes to the debug log only when `WP_DEBUG_LOG` is on, with the key removed. |
| E11 | P2 | As a site owner, a Site Health "Info" entry shows the connection state but masks the key (last four characters at most) and is safe to paste into a support request. |
| E12 | P2 | As a privacy officer, the plugin adds its disclosure text to the site's privacy policy page (`wp_add_privacy_policy_content`): what is sent, to whom, and why. |
| E13 | P2 | As a privacy officer, the plugin stores no personal data of site visitors or users. If a stored share log names an author, it hooks into WordPress's personal data export and erase tools. |
| E14 | P2 | As a site owner, I can rotate the key: pasting a new one replaces the old and the old one is removed from the database right away. |
| E15 | P1 | As a site owner, on uninstall the key, the options, the share log and the plugin's post meta are removed, and nothing else is touched. Imported posts stay. |
| E16 | P2 | As a site owner, failed calls back off and do not retry in a tight loop, so a bad key or an outage cannot hammer Hoolaha or slow my site. |
| E17 | P3 | As a multisite admin, each site stores its own key. One site's key is never readable from another site, and a super admin sees the same masked view as anyone. |

### F. Supportability: understandable problems and a manual bug report

| ID | P | Story |
|----|---|-------|
| F1 | P1 | As a non-technical site owner, a "Hoolaha health" panel tells me in plain words whether everything works, and when something does not it says what is wrong, the likely cause, and what to do next. No error codes or stack traces without a plain explanation. |
| F2 | P1 | As a site owner, every entry in the activity log reads as a sentence I understand ("Sharing 'My post' to LinkedIn failed: the channel was disconnected in Hoolaha. Reconnect it at hoolaha.net."), marked as OK, problem or warning, with the time in my site's timezone. |
| F3 | P1 | As a site owner, the plugin spots common causes by itself and names them: key refused or lacking a scope, Hoolaha unreachable, monthly quota used, a channel no longer connected, WP-Cron disabled or not running so shares and imports never start, a share or import stuck for hours, a cover image blocked, a security plugin blocking outbound requests. Each cause has a plain explanation and a fix. |
| F4 | P1 | As a site owner whom support asked for details, I can open "Bug report", review the text, and copy it myself. It is plain text in a read-only box with a clear note saying what it contains and that nothing is sent anywhere. |
| F5 | P1 | As a site owner, the plugin never sends logs or a bug report anywhere by itself. There is no button that uploads, emails or posts it. I decide whether to paste it into a support message. |
| F6 | P1 | As a privacy-conscious owner, the log and the bug report never contain the API key (not even masked), user emails or logins, post content beyond a short title, or the site address. Titles in the log are cut short. I can read the whole report before I share it. |
| F7 | P1 | As a site owner, the log is bounded (recent entries only) and I can clear it. Clearing needs the right capability and a nonce, and removes only the log. |
| F8 | P2 | As support staff, the bug report has stable sections (versions, connection state, settings that are not secret, feature switches, cron state, detected problems with their codes, recent log entries) so reports are easy to compare. Every plain-language message also carries a short problem code, so I can look it up. |

## Non-goals for v1

- Configuring anything in Hoolaha from WordPress: brands, topics, article schedule, regenerating or deleting articles, connecting channels, plans and billing.
- Plan and usage screens, or upgrade prompts, in WordPress.
- Other CMSs, and any front-end output beyond the optional disclosure.

## Resolved questions and remaining dependencies

1. **Decided: add a new key scope in Hoolaha.** The plugin publishes social posts through a new purpose-scoped key (working name `publish`, following ADR-0012) with routes to create and publish a post and to list connected channels. This is Hoolaha work and section C depends on it. It must be specified in Hoolaha first (an ADR amendment and spec), and its route shapes then replace the assumptions in section C. Ship section B first. Open points for that spec: idempotency key per WordPress post (so a retry never double-posts), the result and status route (C5), whether the key can only create posts for channels the tenant already connected, and the Free-tier 20 posts a day cap and X exclusion surfacing as clear errors.
2. **Decided: the user pastes a brand ID.** An `articlefactory`-scoped key cannot list brands. Brand listing sits behind session-only routes, and the article factory routes all take a brand ID in the path. So A6 is a text field for the brand ID. The plugin checks it by fetching `index.json` and shows the brand's articles or a clear error. Hoolaha shows no standalone brand ID field, but opening a brand from the Brands page puts the ID in the address (`/brands/<id>/...`), and the Integration tab's URLs contain it too. So the settings screen links to the Brands page and says where the ID is. No Hoolaha change is needed. (Opening the link in a new tab asks for a login again, because Hoolaha keeps its session per tab.)
3. **Decided: one key field, two scopes.** Hoolaha stores a key's scopes as a list and the key form accepts several, so one key can hold both `articlefactory` and `publish`. The plugin has one key field. It does not read the key's scopes. It tries each feature and treats a scope-denied response (403) as "this key is not allowed to do that", then shows which features are on and which scope to add. A user who only wants article import can issue a key with just `articlefactory`.
4. **Decided: download covers into the media library, with a known residual risk.** Pexels' licence says photos "can be downloaded and used for free", names websites and blogs as allowed uses, and says attribution is not required. Hoolaha makes the Pexels API calls, not the plugin, so the API rule about a prominent Pexels link is Hoolaha's to meet. The plugin only fetches a cover URL from Hoolaha. Hoolaha's index exposes no photographer or credit field, so the plugin cannot add a credit. Generated covers are Hoolaha's own images. Residual risk: Pexels' API terms page (`/api-terms/`) returned 404 when read, so its rules on storing images are unconfirmed. If Pexels objects, the fallback is to hotlink the cover URL and set it as the featured image by URL, with no stored copy.

## Build status

Built, with a running law and unit tests: A1-A7, B1-B11 (B9: the article list has no `updatedAt` or content hash, so "newer" compares `publishedAt` only), C1-C10, C12, C13, D1-D7, E1-E17. A real WordPress run (`just wp-test`) covers connect, import, share, uninstall and the admin screens.

Not built: C11 (below).

Known limits kept on purpose: automatic import gives posts to the first administrator when no default author is set, because wp-cron has no user. An import cap of 20 articles per bulk request is a guess about PHP time limits. Multisite is covered by laws against fakes only.

## Remaining dependencies (not questions)

- **Hoolaha PR #86** (the `publish` scope and `/api/publish/v1` routes) must merge and deploy before section C can be built or tested against the real service. Section B has no such dependency.
- **No post permalink from the publish API.** Story C5 shows a link only when Hoolaha returns one. Until a Hoolaha change stores a URL, C5 shows status per channel and the platform post ID.
- **No scheduling in the publish API.** Sharing happens when the WordPress post goes live, called from a background task.
- **C11 needs an image field in the Hoolaha publish API.** `POST /api/publish/v1/posts` takes text only (brand, text, platforms, language). Until Hoolaha accepts an image (an uploaded file or a public URL), the plugin cannot send the featured image or another one. Specify it in Hoolaha first, then build C11. Its law (`ShareSelectionUnbuiltLaw`) stays skipped with that reason.
