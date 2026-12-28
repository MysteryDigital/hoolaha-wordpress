# Law harness

Everything a law needs to run the Hoolaha plugin without WordPress: an in-memory WordPress (`Fake_Wp`), an in-memory Hoolaha server (`Fake_Hoolaha`), a fake network (`Fake_Http`, `Fake_Web`) and a fixture that wires them to the plugin (`Plugin_Fixture`).

Laws run in their own PHPUnit process (`phpunit.laws.xml.dist`, bootstrap `laws/bootstrap.php`). The bootstrap loads `laws/Support/shims/*.php`, which define the global WordPress functions the plugin calls. Each shim delegates to `Fake_Wp::current()`.

```
just laws                          # all laws
just laws --filter=ConnectionLaw   # one law
```

Do not run `composer install`, `update`, `require` or `dump-autoload`. `Laws\` autoloads from `laws/` by PSR-4 (one class per file).
Unit tests (Brain Monkey, `tests/`) run in another process. Never mix the two.

## How a request works

Every fixture helper that touches the plugin is one WordPress request. WordPress reloads: the hook registry, registered settings, menus and screen start empty, `hoolaha.php` is included again (so `plugins_loaded` registers the plugin's hooks) and `plugins_loaded`, `init`, `wp_loaded` fire. Stored data (options, post meta, posts, cron, users, the fake clock) carries over. This matters: the plugin's in-memory state (for example `Settings::$probed`) lives for one request only, as in production.

The plugin is only ever reached through hooks, `admin-post.php`-style dispatch, the Settings API form and cron, never by calling its classes. Laws may read its classes' constants (`Hoolaha\Data`, `Hoolaha\Urls`).

`wp_die()` and `wp_redirect()` throw (`Wp_Die_Exception`, `Wp_Redirect_Exception`) because WordPress would stop the request there and the plugin calls `exit` after a redirect. The fixture catches both and reports them in a `Request_Result`.

## Quick reference

Build the world in `given()` and release it in `afterRun()`:

```php
protected function given(): void
{
    $this->fx = Plugin_Fixture::boot();                 // or boot(['multisite' => true, 'sites' => 3])
    $this->key = $this->fx->hoolaha->issue_key();       // scopes default to articlefactory + publish
    $this->brand = $this->fx->hoolaha->add_brand();
}

protected function afterRun(): void
{
    $this->fx->shutdown();                              // temp files, current fake
}
```

### Plugin_Fixture

| Call | What it does |
|------|--------------|
| `boot($options)` | New fakes, plugin activated, current fakes replaced. Options: `multisite`, `sites`, `activate` |
| `as_user($role)` / `user($role)` / `as_visitor()` | `subscriber`, `contributor`, `author`, `editor`, `administrator` (user 1, a super admin on multisite), `site_admin` (not super), `super_admin`. `as_user` makes it the current user |
| `connect($key, $brand = null)` | Administrator saves key (and brand) through the real settings form |
| `submit_settings($changes, $nonce)` | Post the settings form as a browser does: unnamed fields keep their stored value, the key field is blank |
| `save_settings($fields, $nonce, $option_page)` | Post exactly these fields to `options.php`. Fields you leave out arrive as null (the brand ID is cleared, as in WordPress) |
| `admin_post($action, $params, $nonce, $nonce_action)` | POST to `admin-post.php`. Returns `Request_Result`. `$nonce`: `valid`, `missing`, `stale`, `wrong_action`, `other_user`, `garbage`. The nonce action defaults to the action name (`hoolaha_share_retry_<id>` for retry; pass `$nonce_action` for `hoolaha_share_approve`, which is `hoolaha_share_approve_<id>`) |
| `visit_screen($screen, $query)` | Output of an admin screen: `plugins`, `dashboard`, `edit-post`, a menu slug (`hoolaha`, `hoolaha-articles`) or `post` with `['post' => $id]` (editor and meta boxes). A refusal comes back as the die message and sets `$fx->last_died` |
| `editor_save($post_id, $fields, $nonce, $share_nonce)` | Save the post editor form: nonce, capability, contributors cannot publish, then `save_post` with `$_POST` set (meta box fields go in `$fields`, e.g. `hoolaha_share_enabled`) |
| `front_request($post_id = null)` | A visitor's page view. Returns `output`, `content`, `raw`, `plugin_changed_content` |
| `create_post`, `update_post`, `publish_post`, `set_post_status`, `schedule_post`, `trash_post`, `untrash_post`, `delete_post` | Real `wp_insert_post` and friends, so `transition_post_status`, `save_post`, revisions and future-post cron fire in core order. No capability check, as in core |
| `run_due_cron()` | One cron run with nobody logged in. Returns the number of events run. Events the handlers schedule wait for the next call |
| `advance_clock($seconds)` | The fake clock (`$fx->wp->now`) only moves when you move it |
| `traffic($host = null)` | Every request the plugin tried to send (`Http_Request`), including blocked and unresolved ones. Check `->outcome` (`sent`, `blocked`, `unresolved`) |
| `snapshot($blog_id = null)` | Plugin data by the names in `Hoolaha\Data`: options, post meta, cron events |
| `unlisted_data($blog_id = null)` | Options (transients and locks too), meta keys and cron hooks that start with `hoolaha` and are not in `Data` |
| `uninstall()` | Runs `uninstall.php` on the main site as administrator |
| `define_constant($name, $on)` | `DISABLE_WP_CRON`, `WP_HTTP_BLOCK_EXTERNAL` (with `WP_ACCESSIBLE_HOSTS` set to a list that lacks Hoolaha: the fake HTTP layer then blocks every host but the site's own) |
| `define_key_constant($on)`, `define_base_url_constant($on)`, `debug_log($on)` | wp-config constants. The key constant's value is `Fake_Hoolaha::CONSTANT_KEY`, already issued upstream |
| `site_health_info()`, `privacy_policy_content()` | The `debug_information` filter and what `wp_add_privacy_policy_content()` recorded |
| `on_site($blog_id, $fn)` | Run code with another site current (multisite) |
| `nonce($state, $action)` | A nonce in a given state, to build your own request |
| `request($context, $fn, $as)` | Run your own code as a request (`admin`, `front`, `cron`, `rest`) |
| `capture($fn)` | Run code, return a `Request_Result` (output, redirect, die) |

`Request_Result`: `output`, `redirect`, `redirect_status`, `died` (the exception, with `response`), `completed()`, `refused()`, `status()`.

`Laws\Support\Health_Page` reads Tools > Hoolaha activity back from its HTML: `cards()` (health findings), `rows()` (log table), `report()` (the bug report text), `says_healthy()`. `DiagnosticsLaw` and `BugReportLaw` use it.

### Fake_Wp (`$fx->wp`)

State and helpers: `now`, `hooks` (`did_action`, `has`, `tags`), `blog` (current site: `options`, `posts`, `meta`, `cron`, `files`), `users`, `log` and `log_text()` (what the plugin wrote with `error_log`), `notices` (`_doing_it_wrong`), `redirects`, `died`, `autoloaded_options()`, `cron_events()`, `revisions_of($id)`, `attachments()`, `post_term_names($id, $taxonomy)`, `leaked_temp_files()`, `menu_pages`, `meta_boxes`, `privacy_policy`, `registered_settings`. It also exposes the WordPress functions as methods (`get_option`, `update_post_meta`, `current_user_can`, `wp_create_nonce`, `get_post`, ...) for laws that need to read or arrange data.

### Fake_Hoolaha (`$fx->hoolaha`)

Setup: `issue_key($scopes, $tenant, $value)`, `revoke_key`, `restore_key`, `set_scopes`, `add_brand`, `add_article($brand, $slug, $title, $markdown, $excerpt, $cover, $published_at)`, `republish($brand, $slug, $markdown, $title)` (upstream edit: newer `publishedAt`), `remove_article`, `connect_channel($brand, $platform, $handle)`, `disconnect_channel`, `generated_cover($brand, $slug, $target_url)`, `queue_outcome($platform, $spec)`, `fail_next($status, $code, $count, $path_contains)`, `quota` (`['used' => 0, 'cap' => 4]`).

Observation: `requests` (every request that reached the host), `requests_to($method, $path_contains)`, `created_posts()`, `posts`, `idempotency`.

Switches (public properties):

| Switch | Effect |
|--------|--------|
| `outage = true` | Network failure (cURL error 7) for every request |
| `force_status = 503` | Every route answers that status |
| `rate_limit_next = n` | The next n requests get 429 with no code (`rate_limited`) |
| `fail_next(500, '', 2, '/posts')` | One-shot error answers, optionally for one route |
| `publish_quota_exceeded = true` | Creating a post gets 429 `publish_quota_exceeded` |
| `daily_publish_cap = 20` | After that many new posts in a fake day, 429 `publish_quota_exceeded` |
| `suspended = true` | 403 `tenant_suspended` for authenticated routes |
| `delay = 30.0` | The server takes 30 s: longer than the request timeout means a timeout error |
| `malformed_json = true` | 200 with broken JSON |
| `wrong_shape = true` | 200 with JSON of the wrong shape |
| `hostile = true` | Titles, excerpts, bodies, channel handles and error messages are replaced by hostile strings (`Fake_Hoolaha::HOSTILE`) |
| `oversize = 6 * 1024 * 1024` | Responses are padded to that size, so `limit_response_size` truncates them |
| `plan = 'free'` | X channels come back `skipped` with reason `plan_restricted` |
| `outcomes['x'] = [...]` | Outcome of every publish to a platform, e.g. `['status' => 'failed', 'errorCode' => 'rate_limited', 'retryable' => true]` |

Idempotency follows the contract: same key and payload returns the first post with `Idempotent-Replay: true` (HTTP 200), same key with another payload is 409, a key outside 1 to 128 printable ASCII characters is 400.

### Fake_Web (`$fx->web`) and Fake_Http (`$fx->http`)

`Fake_Web` answers every host that is not Hoolaha: `respond($url, $status, $body, $headers, $delay)`, `image($url, $type, $bytes, $content_type, $delay)` (real PNG/JPEG/GIF/WebP header bytes, padded), `redirect($from, $to)`, `host_at($host, $ip)` (a name that resolves to an address, for unsafe-address tests), `exist($host)`. A path with no route answers 404. A host that does not exist is a recorded failure (`outcome` = `unresolved`).

`Fake_Http` is `WP_Http::request()`: the `http_request_args` and `pre_http_request` filters, `reject_unsafe_urls` (`wp_http_validate_url`), redirects (`redirection`, re-validated when unsafe URLs are rejected), `limit_response_size` (silently truncates, as core does), `stream` into a file, `timeout`. `$fx->http->log` holds every request.

### Worked example

```php
final class DisconnectLaw extends Law
{
    private Plugin_Fixture $fx;
    private string $key;
    private bool $connected = false;

    protected function given(): void
    {
        $this->fx = Plugin_Fixture::boot();
        $this->key = $this->fx->hoolaha->issue_key();
        $this->fx->as_user('administrator');
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('connect', [], function (): void {
                $this->fx->connect($this->key);
                $this->connected = true;
            })->when(fn () => ! $this->connected),
            $this->action('disconnect', ['nonce' => Gen::choice(['valid', 'missing', 'stale'])], function (string $nonce): void {
                $result = $this->fx->admin_post('hoolaha_disconnect', [], $nonce);
                if ($nonce === 'valid' && $this->connected) {
                    $this->assertTrue($result->completed());
                    $this->connected = false;
                } else {
                    $this->assertTrue($result->refused() || ! $this->connected, 'A bad nonce must not disconnect.');
                }
            }),
        ];
    }

    protected function check(): void
    {
        $stored = (string) $this->fx->wp->get_option('hoolaha_api_key');
        $this->assertSame($this->connected ? $this->key : '', $stored, 'The key is stored exactly while connected.');
    }
}
```

`laws/HarnessSmokeLaw.php` is the shortest complete law. Copy it to start a new one.

## Conventions

- One law per file, class name = file name, ends in `Law.php`, namespace `Laws`, directory `laws/`. Support code lives in `laws/Support/` and its file names must not end in `Law.php`.
- Files under `laws/` are loaded as a whole by lexlegis: declarations only, no code at load time.
- `rejections()` lists only specific plugin exception types, never `\Exception` or `\Throwable`. Prefer to catch nothing: the fixture already turns `wp_die` and redirects into results.
- `check()` must assert something in at least one run. Assert, do not `fail()`.
- Keep a law around 20 seconds. Lower `runs()` and `maxActions()` before weakening a rule.
- Law-specific shims go in `laws/Support/shims/zz-<area>.php`. Guard every function with `if (! function_exists(...))`.
- Never read the real clock. Use `$fx->wp->now` and `advance_clock()`.

### Classifying a failure

1. Read the shrunk steps and the assertion message. Replay with `LEXLEGIS_SEED=<seed> just laws --filter=...`.
2. Reproduce the steps by hand with the fixture in a scratch script. If the plugin does what the steps say and the rule is right, it is a plugin bug: a story to fix. Do not edit `src/` from a law task. Report the seed and steps.
3. If the harness disagrees with WordPress or Hoolaha (compare with the "fidelity limits" below and the contract), it is a harness bug. Fix the fake and say so.
4. If the rule itself is wrong or too strict, fix the law.

### Skipping a law for an unbuilt story

Call `$this->markTestSkipped('Story C11 is not built: the code sends no image.')` first thing in `given()`. lexlegis reports the law as skipped and moves on. Remove the line when the story is built so the law starts to fail where it should.

## WordPress behaviour the fakes reproduce on purpose

These surprised the first law; they are core behaviour, not harness quirks.

- `update_option()` with an unchanged value stores nothing and fires no hooks. Saving the same API key again does not re-probe.
- The metadata API unslashes values: `update_post_meta()` drops backslashes from what the plugin passes unless it calls `wp_slash()` first. Options are not unslashed.
- `$_GET`/`$_POST` arrive slashed (`wp_magic_quotes`). The fixture slashes what it posts.
- `do_settings_sections()` prints only registered sections. A field added to section `default` of a page that has no `default` section never renders.
- Options are strings in the database: `update_option('x', 5)` reads back `'5'`; arrays round-trip serialised.
- Drafts have a floating date; publishing one sets its date to now. `publish` with a date a minute or more ahead becomes `future`, and `publish_future_post` cron publishes it.
- `transition_post_status` fires on every save, also `publish` to `publish`. Revisions are posts and fire it and `save_post` too (`wp_is_post_revision()` tells them apart).
- `update_option()` on an option whose stored value equals its registered default (`register_setting` `default`) adds it again with autoload on. Found by `just wp-test` (real WordPress), then modelled here.
- `wp_schedule_single_event()` drops an event when an identical one (same hook and args) is due within ten minutes of it.
- `wp_safe_remote_get()` does not block link-local addresses (`169.254.x.x`) or IPv6 literals, and `limit_response_size` truncates silently.
- `wp_kses_post()` removes disallowed tags but keeps their text: `<script>x</script>` becomes `x`.

## Fidelity limits

What the fakes do not model. A passing law does not cover these.

- **Hoolaha**: the routes and error shapes come from `doc/design/hoolaha-api-contract.md`, read from source. The deployed proxy, real rate limits (only what a switch says), post status `queued`, `Retry-After`, timing and the real slug and brand rules are not modelled. `publish` routes are not deployed yet.
- **Core filters are not run**: `the_title` (wptexturize), `the_content` (wpautop, blocks), `wp_trim_excerpt` is only approximated in `get_the_excerpt`. Post permalinks are always plain (`?p=ID`).
- **Time zones**: everything is UTC. `wp_date()` ignores the site time zone.
- **kses**: the allowed tag table is written from memory of `wp_kses_allowed_html('post')`; CSS filtering is a conservative allow list; `pre_kses` hooks are not run. `esc_url()` lacks core's IPv6 branch. `sanitize_title()` does not fold accents (non-ASCII letters are dropped). `wp_get_image_mime()` uses PHP's `getimagesize()`; `media_handle_sideload()` does no image resizing or metadata.
- **Users**: roles are the stock five plus super admin. No role editing, user meta, sessions (a nonce session token is `session-<id>`), or `WP_User` caps filters. `user_can()` maps only post meta capabilities.
- **Posts**: no taxonomies beyond `category` and `post_tag`, no post formats, no comments, no sticky posts, no `WP_Query` beyond `get_posts()` with `post_type`, `post_status`, `meta_query`, `numberposts`, `orderby`, `order`, `fields`, `include`, `author`, `post_parent`.
- **Admin screens** are not rendered: a screen is the notices, the settings errors, the page callback and `admin_footer`. No menus, no screen options, no editor JavaScript, no nested forms. The block editor is not simulated; the classic save path (`editor_save`) stands in for it, REST saves have no `$_POST`.
- **Multisite**: sites are separate option, post, meta and cron stores; hooks and users are shared, as one WordPress process. No network admin, no network activation, no `WP_Site`.
- **Cron**: events run only when a law calls `run_due_cron()`. No spawn, no lock, no real `DOING_CRON`. Handler exceptions propagate (a failing handler fails the law).
- **Constants**: `HOOLAHA_API_KEY`, `HOOLAHA_API_BASE_URL`, `WP_DEBUG_LOG`, `DOING_AUTOSAVE` and `WP_UNINSTALL_PLUGIN` are defined once for the process and made to "exist" or not by `defined()` overrides in the `Hoolaha\*` namespaces (`shims/plugin-ns.php`). The same overrides give the plugin the fake clock for `time()` and a log sink for `error_log()`. Code outside those namespaces, and a plugin that calls `\defined()` or `\time()` with a leading backslash, bypasses them.
- **Exit**: `exit` after a redirect is skipped because the redirect throws first. An `exit` the plugin runs without a redirect or `wp_die` would end the process.
- **Network**: no TLS, DNS beyond `Fake_Http::$dns`, cookies, proxies, compression or chunked bodies.

For what fakes cannot show, `just wp-test` runs the plugin in real WordPress (tests/wp): Hoolaha is this `Fake_Hoolaha`, answered at the HTTP layer by tests/wp/hoolaha-fake-http.php.
