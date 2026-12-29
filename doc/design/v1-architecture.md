# v1 architecture (shared contract)

Read `doc/prd/v1-connect-import-share.md` for stories and `doc/design/hoolaha-api-contract.md` for the wire facts. This file is the contract between the three build areas. Do not rename anything listed here; add to it only in your own files.

Rules for all areas: namespace `Hoolaha\<Area>`, WPCS file names, `src/autoload.php` loads everything (no composer runtime autoload, no dependencies), text domain literal `hoolaha`, nonce and capability on every state change, late escaping. Tests in `tests/Unit/<Area>/` mirror `src/`.

## Ownership

| Area | Directories | Entry |
|------|-------------|-------|
| Architect (done) | `src/autoload.php`, `src/class-data.php`, `src/class-urls.php`, `src/class-plugin.php`, `src/Api/interface-*.php`, `src/Api/class-api-exception.php`, `uninstall.php`, `hoolaha.php` | |
| Connect | `src/Api/class-wp-transport.php`, `class-articles-client.php`, `class-publish-client.php` (stubs now, replace bodies), `src/Connection/*`, `src/Admin/*` | `Admin\Settings::register()` |
| Import | `src/Import/*` | `Import\Import_Module::register()` |
| Share | `src/Share/*` | `Share\Share_Module::register()` |

If you need a change in a file you do not own (including `Data` and `Plugin`), say so in your report instead of editing it.

## Wiring (`Hoolaha\Plugin::init`, hooked on `plugins_loaded`)

```php
$credentials = new Connection\Credentials();
$transport   = new Api\Wp_Transport( $credentials );
$articles    = new Api\Articles_Client( $transport );     // implements Api\Articles_Api
$publish     = new Api\Publish_Client( $transport );      // implements Api\Publish_Api
$status      = new Connection\Connection_Status( $credentials, $articles, $publish );
is_admin() && ( new Admin\Settings() )->register();       // Connect (constructor may change, see below)
( new Import\Import_Module( $articles, $status ) )->register();
( new Share\Share_Module( $publish, $status ) )->register();   // not admin-only: posts publish over REST and cron
```

Connect may change `Admin\Settings`' constructor and the line that builds it (it is Connect's file; Plugin::init is the one edit Connect may make outside its area, and only that line). Import and Share modules are called on every request and must gate admin-only hooks themselves with `is_admin()`.

## Shared code (written, final)

| Class | File | Notes |
|-------|------|-------|
| `Hoolaha\Data` | `src/class-data.php` | Option names, meta keys, cron name as constants. `Data::options()` and `Data::post_meta()` drive uninstall. **Any new option or meta key must be added there.** |
| `Hoolaha\Urls` | `src/class-urls.php` | `api_base()`, `signup()`, `terms()`, `privacy()`, `api_keys()`, `connections()`, `brands()`, `article_factory( $brand_id = '' )`, `home()`. The only place with host names. |
| `Hoolaha\Api\Transport` | `src/Api/interface-transport.php` | `request( string $method, string $path, ?array $json = null, array $headers = [] ): array`. Decoded JSON of a 2xx. Throws `Api_Exception`. Base URL and bearer key are added inside. |
| `Hoolaha\Api\Api_Exception` | `src/Api/class-api-exception.php` | Reason constants `UNAUTHORIZED FORBIDDEN_SCOPE NOT_FOUND RATE_LIMITED QUOTA_EXCEEDED CONFLICT UNREACHABLE INVALID_RESPONSE REJECTED`. `from_response( int $status, string $error_code = '', array $details = [] )` maps status to reason. `reason() status() error_code() details() is_retryable() user_message()`. `user_message()` is translated and safe to print (still pass through `esc_html`). |
| `Hoolaha\Api\Articles_Api` | `src/Api/interface-articles-api.php` | `list_articles( $brand_id )`, `get_article( $brand_id, $slug )`, `get_quota()`. Shapes in PHPDoc (`Article_Summary`, `Article`, `Quota`), snake_case keys. |
| `Hoolaha\Api\Publish_Api` | `src/Api/interface-publish-api.php` | `list_channels()`, `submit_post( $idempotency_key, $brand_id, $text, $platforms, $language = null )`, `get_post( $post_id )`. Shapes `Channel`, `Channel_Outcome`, `Post_Result`. |
| `Hoolaha\Connection\Credentials` | `src/Connection/class-credentials.php` | `is_locked()` (constant in wp-config), `key()`, `has_key()`. Read side only; Connect adds save and clear in a new class (see below). `Admin\Settings::get_api_key()` delegates to it. |
| `Hoolaha\Connection\Connection_Status` | `src/Connection/class-connection-status.php` | `state()` returns `none`, `connected`, `unauthorized` or `unreachable`; `articles_enabled()`, `share_enabled()` read the cached option and never call the network; `check()` probes and stores (**stub, Connect implements**). |

Import and Share call Hoolaha only when `$status->articles_enabled()` (Import) or `$status->share_enabled()` (Share) is true. That satisfies E8 (nothing sent before connecting, nothing after disconnecting).

## Connect (src/Api, src/Connection, src/Admin)

Files to write or replace:

- `src/Api/class-wp-transport.php` `Wp_Transport implements Transport`: `wp_remote_request` to `Urls::api_base() . $path`, `Authorization: Bearer`, `Accept: application/json`, `timeout` 15 (writes 20), `sslverify` true, `redirection` 0, `reject_unsafe_urls` true. Decode JSON; non-2xx to `Api_Exception::from_response( status, body.code, body.details )`; `WP_Error` to `UNREACHABLE`; 2xx with non-object JSON to `INVALID_RESPONSE`. With no key, throw `UNAUTHORIZED` without sending. Log (only when `WP_DEBUG_LOG`) method, path, status, code and never headers or the key (E10).
- `src/Api/class-articles-client.php`, `class-publish-client.php`: map camelCase to the snake_case shapes in the interfaces; validate shape (`INVALID_RESPONSE`); `rawurlencode` path segments; refuse a `$brand_id` that fails `wp_is_uuid()` with `NOT_FOUND`.
- `src/Connection/class-connection-status.php`: implement `check()`; store `array{state, articles, share, checked_at}` in `Data::OPTION_CONNECTION` (autoload false).
- `src/Connection/class-key-store.php` (new): `save( string $key )`, `clear()` (delete the option value, set `''`), refuses to write when `Credentials::is_locked()`.
- `src/Admin/class-settings.php` (edit): Settings > Hoolaha page (`manage_options`), slug `hoolaha`, Settings API group `hoolaha_settings`. Import and Share add their settings **sections and fields to the same page** with `add_settings_section( ..., 'hoolaha' )` and register their option in group `hoolaha_settings`, so one form saves everything. Fields owned by Connect: API key (masked, never printed back), brand ID (`Data::OPTION_BRAND_ID`, sanitised with `wp_is_uuid`, verified by a `list_articles` probe on save), consent text with terms and privacy links (D1), status line, links from `Urls`.
- `src/Admin/class-welcome-screen.php` (new): disconnected state of the same page (no redirect on activation): what the plugin does, what data is sent and when, "Create free Hoolaha account" (`Urls::signup()`), which scope to give the key, link to `Urls::api_keys()` (A1, A2, D1).
- `src/Admin/class-notices.php` (new): admin notice with a reconnect link when `Connection_Status::state()` is `unauthorized` (A5). Dismissal not required, shows on the plugin's screens and the Posts list only.

Admin-post actions (all POST, `check_admin_referer` plus `current_user_can( 'manage_options' )`):

| Action | Nonce action | Purpose |
|--------|--------------|---------|
| `hoolaha_disconnect` | `hoolaha_disconnect` | clear key, delete `OPTION_CONNECTION`, keep brand ID |
| `hoolaha_check_connection` | `hoolaha_check_connection` | run `Connection_Status::check()` |

The key itself is saved through `options.php` (Settings API nonce `hoolaha_settings-options`, capability `manage_options` through `register_setting` plus the page capability). The sanitize callback calls `check()` after a new key is stored. Option `hoolaha_api_key` stays autoload false.

## Import (src/Import)

Cap: `edit_posts` (publishing straight away needs `publish_posts` and falls back to draft without it). Menu: submenu of Posts, slug `hoolaha-articles`, title "Hoolaha articles".

- `class-import-module.php` (stub exists): constructor `( Api\Articles_Api $articles, Connection\Connection_Status $status )`. Builds the pieces below, registers `admin_menu` and the admin-post action, plus the settings section.
- `class-articles-screen.php` `Articles_Screen`: lists `list_articles( brand_id )`, per row an Import button (POST to admin-post) or "Imported, edit" link when already imported; empty and quota states from `get_quota()` (B6): no brand ID set, not connected, key lacks `articlefactory` (`articles_enabled()` false), empty list, quota used up (link `Urls::article_factory( $brand )`). Errors through `Api_Exception::user_message()`.
- `class-importer.php` `Importer`: `import( string $brand_id, string $slug ): int|\WP_Error` returns the post ID. Steps: find an existing post by meta (`Data::META_BRAND_ID` plus `Data::META_ARTICLE_SLUG`, any status incl. trash), return its ID instead of creating (B2); `get_article`; convert; `wp_kses_post`; `wp_insert_post` with `Import_Settings` defaults; set the three import meta keys; sideload the cover and set the featured image; apply disclosure. Failure to fetch a cover must not fail the import.
- `class-markdown-to-blocks.php` `Markdown_To_Blocks`: `convert( string $markdown ): string` returns serialized block markup (`<!-- wp:heading -->`, `wp:paragraph`, `wp:list`, `wp:code`, `wp:quote`, `wp:separator`). Pure function, no WordPress calls except `esc_html`/`esc_url`; unit-tested hard. Subset in the contract doc.
- `class-media-sideload.php` `Media_Sideload`: `sideload_cover( string $url, int $post_id, string $title ): int|\WP_Error`. HTTPS only, `wp_safe_remote_get` or `download_url` (which uses it), allowed mime types `image/jpeg|png|webp|gif`, max 10 MB, `media_handle_sideload`, then `set_post_thumbnail`. A URL on the generated-cover route answers 302; follow it.
- `class-import-settings.php` `Import_Settings`: reads and registers `Data::OPTION_IMPORT_SETTINGS`, array `{ status: draft|pending|publish (default draft), author: int user id, 0 = importing user, category: int term id, 0 = site default, tags: string comma separated, disclosure_enabled: bool (default false), disclosure_text: string, disclosure_position: top|bottom }`. Sanitise every key; reject a status the user cannot set; register through `register_setting` in group `hoolaha_settings`.
- Admin-post action `hoolaha_import_article`, nonce action `hoolaha_import_article`, field `slug`, capability `edit_posts`. On success redirect to the new post's edit screen; on failure back to the list with a notice.

Disclosure (B7): when enabled, `Importer` adds a `wp:paragraph` with the text at the top or bottom of the converted content at import time. No front-end filter, so nothing runs for visitors (D3).

## Share (src/Share)

Capabilities: per post `edit_post` for the meta box and `publish_posts` for retry. Settings are `manage_options` (they sit on the Connect page).

- `class-share-module.php` (stub exists): constructor `( Api\Publish_Api $publish, Connection\Connection_Status $status )`. Registers the hooks below and the settings section.
- `class-share-settings.php` `Share_Settings`: `Data::OPTION_SHARE_SETTINGS` = `{ platforms: string[] }`, the default channels for the site brand. Empty means sharing is off site wide. The settings field lists `list_channels()` filtered by `Data::OPTION_BRAND_ID`; if none, a link to `Urls::connections()` (C1).
- `class-share-meta-box.php` `Share_Meta_Box`: classic meta box on every public post type (it also shows in the block editor sidebar area as a meta box panel); hooks `add_meta_boxes`, `save_post`. Nonce action `hoolaha_share_meta`, field `hoolaha_share_nonce`. Stores `Data::META_SHARE_ENABLED` and `Data::META_SHARE_PLATFORMS`. Shows the stored result per channel and a Retry button (C3, C5). Only for users with `edit_post`.
- `class-share-on-publish.php` `Share_On_Publish`: hooks `transition_post_status` (priority 10, 3 args). When `new === 'publish'` and `old !== 'publish'`, the post is not password protected (`post_password` empty), its type is public, sharing is enabled for it, and `META_SHARE_RESULT` does not exist yet (C6, C7): set the result to `scheduled` and `wp_schedule_single_event( time(), Data::CRON_SHARE, array( $post_id ) )`. Never calls Hoolaha inside the publish request (C4). Scheduled posts reach this transition when they go live (C7).
- `class-share-job.php` `Share_Job`: hooked on `Data::CRON_SHARE`, argument `int $post_id`. Rechecks status is `publish` and no password, builds the text (title, excerpt, permalink only, E7), calls `submit_post` with key `"{$post_id}:{$rev}"`, `brand_id` from `Data::OPTION_BRAND_ID`, platforms from post meta or defaults. Stores the result. `Api_Exception::is_retryable()` errors reschedule one single event with backoff 1, 5, 30 minutes, max 3 attempts, then `failed`. `CONFLICT` bumps `META_SHARE_REV` and retries once. Other reasons store `failed` with `user_message()`.
- `class-share-result.php` `Share_Result`: reads and writes `Data::META_SHARE_RESULT`: `{ rev: int, post_id: string, status: scheduled|retrying|queued|posted|partial|failed, channels: Channel_Outcome[] (the Publish_Api shape), message: string, attempts: int, updated_at: int }`. Used by the meta box and the job.
- `class-share-retry.php` `Share_Retry`: admin-post action `hoolaha_share_retry`, nonce action `hoolaha_share_retry_{post_id}` (field `_wpnonce`), field `post_id`, capability `publish_posts` and `edit_post` on that post. Bumps `META_SHARE_REV`, limits platforms to the failed ones, schedules the cron event (C5). Re-sharing an edited post uses the same retry path with all platforms (C6).

Cron event: `hoolaha_share_post` (constant `Data::CRON_SHARE`), single event, args `array( int $post_id )`. No recurring schedule is registered, so deactivation has nothing to clear; uninstall calls `wp_unschedule_hook`.

## Storage summary

| Name | Kind | Autoload | Owner |
|------|------|----------|-------|
| `hoolaha_api_key` | option, string | no | Connect |
| `hoolaha_brand_id` | option, string UUID | no | Connect |
| `hoolaha_connection` | option, `{state, articles, share, checked_at}` | no | Connect |
| `hoolaha_import_settings` | option, array | no | Import |
| `hoolaha_share_settings` | option, array | no | Share |
| `_hoolaha_brand_id`, `_hoolaha_article_slug`, `_hoolaha_published_at` | post meta | n/a | Import |
| `_hoolaha_share_enabled`, `_hoolaha_share_platforms`, `_hoolaha_share_rev`, `_hoolaha_share_result` | post meta | n/a | Share |
| `hoolaha_share_post` | cron single event | n/a | Share |

All options are created with `add_option( ..., '', false )` or `update_option( ..., false )` so they are not autoloaded (the settings are only read on plugin screens and in cron).

## Capabilities and nonces (E2, E3)

| Operation | Capability | Nonce |
|-----------|------------|-------|
| Save settings, key, brand ID, defaults | `manage_options` | Settings API (`hoolaha_settings-options`) |
| Disconnect, re-check | `manage_options` | `hoolaha_disconnect`, `hoolaha_check_connection` |
| Import article | `edit_posts` | `hoolaha_import_article` |
| Share meta box save | `edit_post` (that post) | `hoolaha_share_meta` / `hoolaha_share_nonce` |
| Retry share | `publish_posts` and `edit_post` (that post) | `hoolaha_share_retry_{post_id}` |

No REST routes, no AJAX in v1. If one is added, its `permission_callback` checks a capability, never `__return_true`.

## Out of scope for this contract

P2 and P3 stories (auto import, caption editing, post type filters, approvals, Site Health, privacy policy text, rotation, back-off tuning, multisite). Do not build them. The uninstall list already covers everything v1 stores.
