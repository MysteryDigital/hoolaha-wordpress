# Hoolaha HTTP contract (as read from source, 2026-12-28)

Sources: `hoolaha/backend/internal/articlefactory/adapter/http/*`, `docs/specs/spec-articlefactory.md`, and the unmerged publish branch (`worktrees/hoolaha-publish-scope`: `docs/specs/spec-publish-api.md`, `backend/internal/publishapi/adapter/http`, ADR-0017). The publish routes are not deployed until Hoolaha PR #86 merges.

## Base URL and auth

- Production API base: `https://hoolaha.net/api`. This is the `prod_api_url` the frontend build bakes in as `VITE_API_BASE_URL` (hoolaha `justfile`), and the frontend appends backend paths to it verbatim (`publicIndexUrl` = base + `/public/articlefactory/...`). `https://hoolaha.net/api/health` is the documented public health URL, so `/api` is a reverse-proxy prefix in front of the Go server. The proxy config lives in a separate deploy repo, so whether it strips `/api` could not be verified here: **verify the two real URLs below with a live key before release.**
- Full URLs the plugin calls (base + backend path):
  - `GET  https://hoolaha.net/api/public/articlefactory/brands/{brandId}/index.json`
  - `GET  https://hoolaha.net/api/public/articlefactory/brands/{brandId}/articles/{slug}.md`
  - `GET  https://hoolaha.net/api/api/articlefactory/quota` (backend path `/api/articlefactory/quota`; the doubled `api` is how the frontend's own `/api/...` calls resolve)
  - `GET  https://hoolaha.net/api/api/publish/v1/channels`
  - `POST https://hoolaha.net/api/api/publish/v1/posts`
  - `GET  https://hoolaha.net/api/api/publish/v1/posts/{postId}`
- Auth on all of the above: `Authorization: Bearer <key>` (exactly `Bearer ` plus the key). Key scopes: `articlefactory` for the first three, `publish` for the last three. One key may hold both.
- Send `Accept: application/json`; send `Content-Type: application/json` on POST.
- Only unauthenticated route: `GET .../articles/{slug}/cover` (302 to a signed storage URL). Cover URLs from the API are fetched without a key.
- `Urls::api_base()` returns the base; `HOOLAHA_API_BASE_URL` in wp-config overrides it for staging.

## Errors

Body: `{"error": "<message>", "code"?: "<machine code>", "details"?: {...}}`. The plugin must not show `error` verbatim (E10); it maps status and `code` through `Api_Exception::from_response()`.

| Status | Meaning | `Api_Exception` reason |
|--------|---------|------------------------|
| 401 | Bad, revoked, unknown key **and** a valid key without the route's scope. Hoolaha deliberately returns the same 401 for both (no oracle). | `unauthorized` |
| 403 | Account suspended (`TenantSuspended`). There is **no 403 for a missing scope**, unlike PRD decision 3. | `forbidden_scope` |
| 404 | Article not found (any miss, same body); `post_not_found` (code) for publish. | `not_found` |
| 409 | `idempotency_key_reuse`. | `conflict` |
| 400, 422 | Bad request. 400 code `invalid_request`; 422 code `channel_not_connected`, `details.platforms` lists the unconnected platforms. | `rejected` |
| 429, no code (body `{"error":"rate limit exceeded"}`) | Per-IP or per-tenant rate limit. No `Retry-After` header is sent. | `rate_limited` |
| 429, code `publish_quota_exceeded` or `spend_cutoff_exceeded` | Free-tier 20 posts a day, or spend gate. | `quota_exceeded` |
| 503 (code `publishing_disabled` is the kill switch), other 5xx, network error, timeout | | `unreachable` |
| 2xx but body not the expected shape | | `invalid_response` |

Consequence for A3/A5: "key revoked" and "key lacks scope" are indistinguishable from one call. `Connection_Status::check()` probes one cheap route per scope (`GET quota` for `articlefactory`, `GET channels` for `publish`): 200 on one and 401 on the other means the key is valid but lacks a scope; 401 on both means invalid or revoked. A key with only `articlefactory` makes the publish probe 401 for a perfectly good key, so "401 on both" is the only invalid state.

## Article factory (scope `articlefactory`)

Rate limit: per route and IP, default 5 rps burst 10 (429 when exceeded). Management routes (quota) 1 rps burst 5 per IP and tenant.

### List: `GET /public/articlefactory/brands/{brandId}/index.json`

`200 {"articles": [{"slug","title","excerpt","coverImageUrl","publishedAt"}]}`.

- Newest first, at most 100 (config `maxPublicIndexItems`), no query parameters, no paging.
- `coverImageUrl` and `publishedAt` are `string|null`. `publishedAt` is RFC 3339.
- Always 200. An unknown brand, an other-tenant brand, an archived brand without articles and a brand with no articles all return `{"articles": []}`. A wrong brand ID is therefore **not detectable**: A6 can verify the key, not the brand ID. Show "no articles found for this brand ID" and link to where the ID is shown.
- **There is no article ID in any response.** The stable identity is `(brandId, slug)`. Slugs are immutable across regenerate and unique per brand (`article_slug_per_brand_idx`). The plugin dedups on brand ID plus slug (PRD B2 says "article ID"; the API has none).
- There is no `updatedAt`, tags or author. B9 ("newer version") can only compare `publishedAt` strings, which is a heuristic.

### Article: `GET /public/articlefactory/brands/{brandId}/articles/{slug}.md`

`200 {"title","excerpt","coverImageUrl","publishedAt","markdown"}` (no slug field, no tags). The `.md` suffix is required in the URL. 404 for draft, deleted, unknown slug or brand and other-tenant brands, all indistinguishable. Slugs are lower-cased letters and digits joined by `-`; letters may be non-ASCII, so `rawurlencode` the slug. A collision suffix `-2`, `-3` may be present.

### Quota: `GET /api/articlefactory/quota`

`200 {"used": int, "cap": int, "periodStart": RFC3339, "periodEnd": RFC3339}`. Tenant-wide monthly count of articles **generated** (Free default cap 4). Reading articles never consumes it and never returns a quota error. For B6, "monthly quota used up" means `used >= cap` here, shown next to "no new articles will be written until `periodEnd`".

### Feed

`GET .../feed.xml` (RSS 2.0, newest 50). The plugin does not use it.

### Cover images

`coverImageUrl` is one of: a Pexels CDN URL (hotlink, stock), or `https://hoolaha.net/api/public/articlefactory/brands/{brandId}/articles/{slug}/cover` (generated cover, unauthenticated, answers 302 to a signed storage URL, `Cache-Control: public, max-age=60`), or null. Sideload must follow one redirect (`wp_safe_remote_get` does) and treat the final response's `Content-Type` and size as untrusted.

### Markdown subset

The body is generated by an LLM from the prompt "full article body in Markdown", with em dashes stripped. There is no formal grammar or Markdown validator in Hoolaha. Validation only checks word count, forbidden words and on-topic. Hoolaha's own blog rules (`docs/rules/rules-article-writing.md`) describe the same output style. The converter must support:

- ATX headings `##` to `####` (an H1 is the title, not in the body but handle `#` anyway), paragraphs, soft line breaks.
- Unordered (`-`, `*`) and ordered (`1.`) lists, one level of nesting best effort.
- Fenced code blocks (``` with optional language). Articles are expected to contain at least one, often a schedule or checklist, with unicode and em-dash-free text.
- Inline: `**bold**`, `*italic*`/`_italic_`, `` `code` ``, `[text](https://url)`.
- Block quotes `>` and thematic break `---`: handle, rare.
- Images `![alt](url)` and tables: not instructed, so rare. Tables convert to a `core/table` if the converter supports them, otherwise stay a paragraph of text. Remote images in the body are **not** sideloaded in v1 (E6): drop to the alt text as a link.
- Anything unrecognised becomes a paragraph. Raw HTML in the body is untrusted: pass the final block markup through `wp_kses_post` (E5).

## Publish API (scope `publish`, unmerged, Hoolaha PR #86)

Rate limit: per route, IP and tenant, 2 rps burst 10. Body limit about 66 KiB (composer max text 50,000 chars plus 16 KiB).

### `GET /api/publish/v1/channels`

`200 {"channels": [{"brandId","platform","displayHandle"}]}`. Active connections only, across all brands. Platform ids: `linkedin`, `x`, `facebook`, `bluesky`. No credentials or connection IDs. This is the only way to list brands the account can post to; the plugin filters by its stored brand ID (option `hoolaha_brand_id`).

### `POST /api/publish/v1/posts`

Header `Idempotency-Key` required: 1 to 128 printable ASCII characters (else 400 `invalid_request`). Body:

```json
{"brandId": "<uuid>", "text": "<non-empty>", "platforms": ["linkedin"], "language": "en"}
```

`platforms`: 1 to 10 ids, each an active connection of that brand, else `422 channel_not_connected` with `details.platforms` and nothing is created. A foreign or unknown `brandId` gets the same 422. `language` optional BCP 47 (omit rather than send null is also fine; it is a nullable pointer).

- `201` new post. `200` with header `Idempotent-Replay: true` when the key was seen with the same content (brandId, text, language, sorted platforms hashed): returns the original post's current result and never posts twice.
- Same key, different content: `409 idempotency_key_reuse`.
- Publishing is synchronous: the response already carries the per-channel outcome.

### `GET /api/publish/v1/posts/{postId}`

Same body as POST. `404 post_not_found` for any post not created through this API.

### Post body

```json
{"postId": "...", "status": "queued|posted|partial|failed",
 "channels": [{"platform": "linkedin", "status": "posted|failed|skipped",
   "platformPostId": "...", "publishedAt": "RFC3339",
   "errorCode": "...", "errorMessage": "...", "retryable": true,
   "reason": "not_connected|platform_unsupported|plan_restricted"}]}
```

All channel fields except `platform` and `status` are omitted when empty (`retryable` omitted when false). `status` is `queued` only when no channel outcome exists yet. **No permalink**: only `platformPostId`. `errorMessage` is Hoolaha text and must not be shown raw; map `errorCode` or use a generic message. X on the Free plan comes back as a `skipped` channel with reason `plan_restricted`, not as an HTTP error.

### Idempotency rules the Share area must follow

- Key format: `<wpPostId>:<rev>` where `rev` is post meta `_hoolaha_share_rev`.
- A retry of an interrupted or unreachable attempt reuses the same key and the same text and platforms (safe, replays).
- A retry after a **failed channel** must use a new revision and only the failed platforms; the old key would replay the old failure.
- If the text or platforms changed since the key was used, Hoolaha answers 409. Bump the revision and send again.

## Web URLs (frontend router)

`/register` (signup, plugin appends `?utm_source=wordpress-plugin`), `/terms`, `/privacy`, `/settings/developer` (create API keys, choose scopes), `/connections` (connect channels), `/article-factory` and `/brands/{brandId}/article-factory` (its Integration tab shows the brand ID). All on `https://hoolaha.net`.
