#!/usr/bin/env bash
# The Hoolaha plugin inside real WordPress (Docker). Hoolaha itself is the fake of laws/Support, answered
# at the HTTP layer by the must-use plugin next to this file. Everything is asserted with real exit codes.
# KEEP=1 leaves the containers running afterwards (http://localhost:$HOOLAHA_WP_PORT, admin / admin-pass).
set -uo pipefail
cd "$(dirname "$0")/../.."

export HOOLAHA_WP_PORT="${HOOLAHA_WP_PORT:-8089}"
BASE="http://localhost:${HOOLAHA_WP_PORT}"
KEY='hk_live_wptest_secretkey_ABCD1234'
TMP="$(mktemp -d)"
# HOOLAHA_PHP_HEADER=8.2 runs the plugin on an older PHP than its header allows: WordPress would refuse to
# activate it, so the container gets a copy whose "Requires PHP" is lowered. The code itself is untouched.
if [ -n "${HOOLAHA_PHP_HEADER:-}" ]; then
	export HOOLAHA_PLUGIN_DIR="$TMP/plugin"
	mkdir "$HOOLAHA_PLUGIN_DIR"
	tar --exclude=.git --exclude=vendor -cf - . | tar -C "$HOOLAHA_PLUGIN_DIR" -xf -
	sed -i "s/^ \* Requires PHP: .*/ * Requires PHP:      ${HOOLAHA_PHP_HEADER}/" "$HOOLAHA_PLUGIN_DIR/hoolaha.php"
fi
PASS=0
FAIL=0

dc() { docker compose -f tests/wp/docker-compose.yml "$@"; }
wp() { dc exec -T cli wp "$@" </dev/null; }
# Run PHP in WordPress with the fake Hoolaha as $f.
fake() { wp eval '$f = hoolaha_fake(); '"$1"; }

teardown() {
	local code=$?
	[ "${KEEP:-0}" = 1 ] || dc down -v --remove-orphans >/dev/null 2>&1
	rm -rf "$TMP"
	exit "$code"
}
trap teardown EXIT
trap 'exit 130' INT TERM

ok() { PASS=$((PASS + 1)); printf 'ok    %s\n' "$1"; }
no() { FAIL=$((FAIL + 1)); printf 'FAIL  %s\n' "$1"; [ -z "${2:-}" ] || printf '      %s\n' "$2"; }
eq() { if [ "$2" = "$3" ]; then ok "$1"; else no "$1" "expected '$2', got '$3'"; fi; }
has() { if [[ "$2" == *"$3"* ]]; then ok "$1"; else no "$1" "missing '$3'"; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then ok "$1"; else no "$1" "found '$3'"; fi; }
matches() { if [[ "$2" =~ $3 ]]; then ok "$1"; else no "$1" "'$2' does not match $3"; fi; }

# get JAR PATH -> $STATUS, $BODY
get() {
	STATUS=$(curl -sS -b "$1" -c "$1" -o "$TMP/body" -w '%{http_code}' "$BASE$2")
	BODY=$(<"$TMP/body")
}
# post JAR PATH curl-args... -> $STATUS, $BODY, $LOCATION (never follows redirects)
post() {
	local jar=$1 path=$2
	shift 2
	STATUS=$(curl -sS -b "$jar" -c "$jar" -D "$TMP/head" -o "$TMP/body" -w '%{http_code}' "$@" "$BASE$path")
	BODY=$(<"$TMP/body")
	LOCATION=$(tr -d '\r' <"$TMP/head" | sed -n 's/^[Ll]ocation: //p' | head -n1)
}
login() {
	curl -sS -c "$1" -b 'wordpress_test_cookie=WP%20Cookie%20check' -o /dev/null -w '%{http_code}' \
		--data-urlencode "log=$2" --data-urlencode "pwd=$3" --data-urlencode 'testcookie=1' "$BASE/wp-login.php"
}
# The nonce of the form that has option_page (Settings API), of the one-button form for an action,
# and of an article's import form: all read from the real HTML.
nonce_settings() { perl -0ne 'print $1 if /name=.option_page..*?name="_wpnonce" value="(\w+)"/s' <<<"$BODY"; }
nonce_action() { A="$1" perl -0ne 'print $1 if /name="action" value="\Q$ENV{A}\E" \/>\s*<input[^>]*name="_wpnonce" value="(\w+)"/s' <<<"$BODY"; }
nonce_bulk() { perl -0ne 'print $1 if /name="_wpnonce" value="(\w+)"[^>]*\/>(?:(?!<\/form>).)*?name="action" value="hoolaha_bulk_import"/s' <<<"$BODY"; }
nonce_import() { S="$1" perl -0ne 'print $1 if /name="_wpnonce" value="(\w+)"(?:(?!<\/form>).)*?name="slug" value="\Q$ENV{S}\E"/s' <<<"$BODY"; }
rest_nonce() { curl -sS -b "$1" "$BASE/wp-admin/admin-ajax.php?action=rest-nonce"; }
# rest_post JAR NONCE JSON -> $STATUS, $BODY
rest_post() { post "$1" '/?rest_route=/wp/v2/posts' -H "X-WP-Nonce: $2" -H 'Content-Type: application/json' --data "$3"; }
post_ids_by_slug() { wp post list --post_type=post --post_status=any --meta_key=_hoolaha_article_slug --meta_value="$1" --field=ID | tr '\n' ' ' | sed 's/ *$//'; }
cron_count() { wp cron event list --format=csv --fields=hook | grep -c '^hoolaha_share_post$' || true; }
db() { wp db query "$1" --skip-column-names; }
fake_posts() { fake 'echo count($f->requests_to("POST", "/publish/v1/posts"));'; }

# Set up -------------------------------------------------------------------------------------------------------------
echo '== start WordPress'
dc down -v --remove-orphans >/dev/null 2>&1
dc up -d --quiet-pull --wait --wait-timeout 180 >/dev/null 2>&1 || { dc logs --tail 50; no 'containers start'; exit 1; }
for _ in $(seq 60); do dc exec -T cli test -f wp-config.php && break; sleep 1; done
wp core install --url="$BASE" --title='Hoolaha test' --admin_user=admin --admin_password=admin-pass --admin_email=admin@example.test --skip-email >/dev/null || { no 'core install'; exit 1; }
wp user create contrib contrib@example.test --role=contributor --user_pass=contrib-pass >/dev/null
for _ in $(seq 30); do [ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/")" = 200 ] && break; sleep 1; done
eq 'WordPress answers over HTTP' 200 "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/")"
echo "   $(wp core version) on PHP $(wp eval 'echo PHP_VERSION;')"

# Activation ---------------------------------------------------------------------------------------------------------
echo '== activation'
wp plugin activate hoolaha-wordpress >/dev/null 2>"$TMP/err"
eq 'wp plugin activate exits 0' 0 $?
eq 'plugin is active' active "$(wp plugin get hoolaha-wordpress --field=status)"
eq 'the activation hook created the key option, empty' '' "$(wp option get hoolaha_api_key)"
eq 'the key option is not autoloaded' no "$(wp eval 'echo array_key_exists("hoolaha_api_key", wp_load_alloptions()) ? "yes" : "no";')"
wp plugin deactivate hoolaha-wordpress >/dev/null && wp plugin activate hoolaha-wordpress >/dev/null
eq 'deactivate and activate again exit 0' 0 $?

# Seed the fake Hoolaha (state is shared with the web server through a file)
BRAND=$(fake '$f->issue_key(null, "t1", "'"$KEY"'"); $b = $f->add_brand(); echo $b;')
matches 'the fake issued a brand' "$BRAND" '^[0-9a-f-]{36}$'
fake '$f->connect_channel("'"$BRAND"'", "linkedin", "@lk"); $f->connect_channel("'"$BRAND"'", "bluesky", "@bs");
$f->add_article("'"$BRAND"'", "alpha", "Alpha Article", "## Alpha heading\n\nA paragraph with **bold** and [a link](https://example.com).\n\n- one\n- two\n", "Alpha excerpt.", "https://images.fixture.test/alpha.png");
$f->add_article("'"$BRAND"'", "beta", "Beta Article", "Beta text\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))\n\n<img src=x onerror=alert(1)>\n", "Beta excerpt.");
$f->add_article("'"$BRAND"'", "delta", "Delta Article", "Delta text.\n", "Delta excerpt.", "https://images.fixture.test/notimage.png");
$f->add_article("'"$BRAND"'", "epsilon", "Epsilon Article", "Epsilon text\n\n<script>alert(2)</script>\n", "Epsilon excerpt.", "https://images.fixture.test/missing.png");'

# Settings page and saving the key -----------------------------------------------------------------------------------
echo '== Settings > Hoolaha'
ADMIN="$TMP/admin.jar"
CONTRIB="$TMP/contrib.jar"
eq 'admin login answers 302' 302 "$(login "$ADMIN" admin admin-pass)"
has 'admin has a logged-in cookie' "$(<"$ADMIN")" wordpress_logged_in
get "$ADMIN" '/wp-admin/options-general.php?page=hoolaha'
eq 'settings page: 200' 200 "$STATUS"
has 'settings page: key field' "$BODY" 'name="hoolaha_api_key"'
has 'settings page: key field is a password input' "$BODY" 'type="password" class="regular-text" id="hoolaha_api_key"'
has 'settings page: brand field' "$BODY" 'name="hoolaha_brand_id"'
has 'settings page: disclosure' "$BODY" 'What is sent to Hoolaha'
DISC=$(grep -b -o 'What is sent to Hoolaha' <<<"$BODY" | head -n1 | cut -d: -f1)
FIELD=$(grep -b -o 'name="hoolaha_api_key"' <<<"$BODY" | head -n1 | cut -d: -f1)
if [ -n "$DISC" ] && [ -n "$FIELD" ] && [ "$DISC" -lt "$FIELD" ]; then ok 'the disclosure comes before the key field'; else no 'the disclosure comes before the key field' "disclosure at $DISC, field at $FIELD"; fi
eq 'nothing was sent to Hoolaha before a key was saved' 0 "$(fake 'echo count($f->requests);')"

NONCE=$(nonce_settings)
matches 'settings form carries a nonce' "$NONCE" '^[0-9a-f]{10}$'
post "$ADMIN" /wp-admin/options.php --data-urlencode 'option_page=hoolaha_settings' --data-urlencode 'action=update' --data-urlencode "_wpnonce=bad${NONCE}" \
	--data-urlencode "hoolaha_api_key=$KEY" --data-urlencode "hoolaha_brand_id=$BRAND"
eq 'options.php with a bad nonce is refused' 403 "$STATUS"
eq 'a refused save stored no key' '' "$(wp option get hoolaha_api_key)"
post "$ADMIN" /wp-admin/options.php --data-urlencode 'option_page=hoolaha_settings' --data-urlencode 'action=update' --data-urlencode "_wpnonce=$NONCE" \
	--data-urlencode "hoolaha_api_key=$KEY" --data-urlencode "hoolaha_brand_id=$BRAND"
eq 'saving the key redirects' 302 "$STATUS"
eq 'the key is stored' "$KEY" "$(wp option get hoolaha_api_key)"
eq 'the stored key is not autoloaded' no "$(wp eval 'echo array_key_exists("hoolaha_api_key", wp_load_alloptions()) ? "yes" : "no";')"
eq 'the brand ID is stored' "$BRAND" "$(wp option get hoolaha_brand_id)"
eq 'the connection was probed and is connected' connected "$(wp option get hoolaha_connection --format=json | perl -ne 'print $1 if /"state":"(\w+)"/')"
eq 'Hoolaha saw the key as a bearer token' yes "$(fake 'echo $f->requests[0]->header("Authorization") === "Bearer '"$KEY"'" ? "yes" : "no";')"
get "$ADMIN" '/wp-admin/options-general.php?page=hoolaha&settings-updated=true'
lacks 'the page never prints the key back' "$BODY" "$KEY"
has 'the page says Connected' "$BODY" 'Connected'
has 'the connection state is a pill with a word' "$BODY" 'hoolaha-pill hoolaha-pill--ok"><strong>Connected'
has 'the settings page loads the admin stylesheet' "$BODY" 'plugins/hoolaha-wordpress/assets/admin.css'
SETTINGS_BODY=$BODY
get "$ADMIN" '/wp-admin/index.php'
lacks 'other admin screens do not load it' "$BODY" 'hoolaha-wordpress/assets/admin.css'
get "$ADMIN" '/wp-admin/edit.php?page=hoolaha-articles'
has 'the articles screen loads it, and scrolls its table in a region' "$BODY" 'hoolaha-table" role="region"'
BODY=$SETTINGS_BODY
has 'the page offers the stored-key placeholder' "$BODY" 'Saved. Leave blank to keep.'
has 'the share section lists the connected channels' "$BODY" 'name="hoolaha_share_settings[platforms][]" value="linkedin"'
eq 'deactivate and activate keep the key' "$KEY" "$(wp plugin deactivate hoolaha-wordpress >/dev/null; wp plugin activate hoolaha-wordpress >/dev/null; wp option get hoolaha_api_key)"

# A browser sends the whole form: key blank keeps the stored one. Also pick channels and turn automatic import on.
NONCE=$(nonce_settings)
post "$ADMIN" /wp-admin/options.php --data-urlencode 'option_page=hoolaha_settings' --data-urlencode 'action=update' --data-urlencode "_wpnonce=$NONCE" \
	--data-urlencode 'hoolaha_api_key=' --data-urlencode "hoolaha_brand_id=$BRAND" \
	--data-urlencode 'hoolaha_share_settings[platforms][]=linkedin' --data-urlencode 'hoolaha_share_settings[platforms][]=bluesky' \
	--data-urlencode 'hoolaha_import_settings[auto_import]=1'
eq 'a blank key field keeps the stored key' "$KEY" "$(wp option get hoolaha_api_key)"
eq 'default channels are stored' 'linkedin,bluesky' "$(wp eval 'echo implode(",", get_option("hoolaha_share_settings")["platforms"]);')"
eq 'automatic import schedules its cron event' 1 "$(wp cron event list --format=csv --fields=hook | grep -c '^hoolaha_auto_import$')"

# Import -------------------------------------------------------------------------------------------------------------
echo '== Posts > Hoolaha articles'
get "$ADMIN" '/wp-admin/edit.php?page=hoolaha-articles'
eq 'articles screen: 200' 200 "$STATUS"
for t in 'Alpha Article' 'Beta Article' 'Delta Article'; do has "articles screen lists $t" "$BODY" "$t"; done
N_ALPHA=$(nonce_import alpha)
N_BULK=$(nonce_bulk)
matches 'the import form carries a nonce' "$N_ALPHA" '^[0-9a-f]{10}$'

post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_import_article -d slug=alpha -d "_wpnonce=bad$N_ALPHA"
eq 'import with a bad nonce is refused' 403 "$STATUS"
eq 'a refused import created nothing' '' "$(post_ids_by_slug alpha)"
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_import_article -d slug=alpha -d "_wpnonce=$N_ALPHA"
eq 'import redirects to the editor' 302 "$STATUS"
has 'the redirect opens the new post' "$LOCATION" 'post.php?post='
ALPHA=$(post_ids_by_slug alpha)
matches 'one post carries the article slug' "$ALPHA" '^[0-9]+$'
eq 'the post is a draft' draft "$(wp post get "$ALPHA" --field=post_status)"
eq 'the title is the article title' 'Alpha Article' "$(wp post get "$ALPHA" --field=post_title)"
CONTENT=$(wp post get "$ALPHA" --field=post_content)
has 'the body is block markup (heading)' "$CONTENT" '<!-- wp:heading'
has 'the body is block markup (list)' "$CONTENT" '<!-- wp:list'
has 'the body keeps the link' "$CONTENT" 'href="https://example.com"'
THUMB=$(wp post meta get "$ALPHA" _thumbnail_id)
matches 'a featured image is set' "$THUMB" '^[0-9]+$'
eq 'the featured image is an attachment in the media library' attachment "$(wp post get "$THUMB" --field=post_type)"
eq 'the attachment is a PNG' image/png "$(wp post get "$THUMB" --field=post_mime_type)"
eq 'the attachment belongs to the imported post' "$ALPHA" "$(wp post get "$THUMB" --field=post_parent)"
eq 'the file is on disk' 1 "$(wp eval 'echo file_exists(get_attached_file('"$THUMB"')) ? 1 : 0;')"
ATT=$(wp post list --post_type=attachment --format=count)
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_import_article -d slug=alpha -d "_wpnonce=$N_ALPHA"
eq 'importing again redirects to the same post' 302 "$STATUS"
eq 'importing again creates no second post' "$ALPHA" "$(post_ids_by_slug alpha)"
eq 'importing again downloads no second image' "$ATT" "$(wp post list --post_type=attachment --format=count)"

post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_bulk_import -d 'slugs[]=beta' -d 'slugs[]=delta' -d 'slugs[]=alpha' -d "_wpnonce=$N_BULK"
eq 'bulk import redirects' 302 "$STATUS"
BETA=$(post_ids_by_slug beta)
DELTA=$(post_ids_by_slug delta)
matches 'bulk import created beta' "$BETA" '^[0-9]+$'
matches 'bulk import created delta, a bad cover never blocks it' "$DELTA" '^[0-9]+$'
eq 'bulk import left alpha alone' "$ALPHA" "$(post_ids_by_slug alpha)"
eq 'a cover that is not an image sets no featured image' '' "$(wp post meta get "$DELTA" _thumbnail_id 2>/dev/null || true)"
BETA_BODY=$(wp post get "$BETA" --field=post_content)
lacks 'hostile markdown: no script in the stored body' "$BETA_BODY" '<script'
lacks 'hostile markdown: no javascript: link' "$BETA_BODY" 'javascript:'
lacks 'hostile markdown: no raw img tag' "$BETA_BODY" '<img'
get "$ADMIN" '/wp-admin/edit.php?page=hoolaha-articles'
has 'the bulk summary is shown once' "$BODY" 'beta: imported.'
has 'the summary names the one left alone' "$BODY" 'alpha: already imported, left as it is.'
has 'the list shows imported articles as Imported' "$BODY" 'Imported'
get "$ADMIN" '/wp-admin/edit.php?page=hoolaha-articles'
lacks 'the summary is gone on reload' "$BODY" 'beta: imported.'
has 'the cover host was asked for the covers' "$(dc exec -T web cat wp-content/hoolaha-fake-web.log </dev/null)" 'GET https://images.fixture.test/alpha.png 200'

# Contributors -------------------------------------------------------------------------------------------------------
echo '== a contributor'
eq 'contributor login answers 302' 302 "$(login "$CONTRIB" contrib contrib-pass)"
get "$CONTRIB" '/wp-admin/options-general.php?page=hoolaha'
eq 'cannot open Settings > Hoolaha' 403 "$STATUS"
lacks 'and sees no key field' "$BODY" 'hoolaha_api_key'
get "$CONTRIB" '/wp-admin/tools.php?page=hoolaha-activity'
eq 'cannot open the activity log' 403 "$STATUS"
post "$CONTRIB" /wp-admin/admin-post.php -d action=hoolaha_disconnect -d '_wpnonce=0123456789'
eq 'cannot disconnect (bad nonce)' 403 "$STATUS"
post "$CONTRIB" /wp-admin/admin-post.php -d action=hoolaha_disconnect
eq 'cannot disconnect (no nonce)' 403 "$STATUS"
eq 'the key survived' "$KEY" "$(wp option get hoolaha_api_key)"
get "$CONTRIB" '/wp-admin/edit.php?page=hoolaha-articles'
eq 'can open the articles screen' 200 "$STATUS"
N_EPS=$(nonce_import epsilon)
post "$CONTRIB" /wp-admin/admin-post.php -d action=hoolaha_import_article -d slug=epsilon -d "_wpnonce=$N_EPS"
EPS=$(post_ids_by_slug epsilon)
matches 'can import an article' "$EPS" '^[0-9]+$'
eq 'and it is a draft owned by the contributor' "draft contrib" "$(wp post get "$EPS" --field=post_status) $(wp user get "$(wp post get "$EPS" --field=post_author)" --field=user_login)"
lacks 'kses keeps scripts out of what a contributor imports' "$(wp post get "$EPS" --field=post_content)" '<script'
eq 'a missing cover (404) still leaves the draft' '' "$(wp post meta get "$EPS" _thumbnail_id 2>/dev/null || true)"

CN=$(rest_nonce "$CONTRIB")
EVENTS=$(cron_count)
rest_post "$CONTRIB" "$CN" '{"title":"Contributor tries","content":"x","status":"publish"}'
eq 'cannot publish through REST' 403 "$STATUS"
has 'REST says why' "$BODY" 'rest_cannot_publish'
rest_post "$CONTRIB" "$CN" '{"title":"Contributor pending","content":"x","status":"pending"}'
eq 'can submit for review' 201 "$STATUS"
eq 'a post that is not published schedules no share' "$EVENTS" "$(cron_count)"

# Sharing ------------------------------------------------------------------------------------------------------------
echo '== sharing'
AN=$(rest_nonce "$ADMIN")
rest_post "$ADMIN" "$AN" '{"title":"Shared post","content":"<!-- wp:paragraph --><p>Hello world.</p><!-- /wp:paragraph -->","excerpt":"Hello excerpt.","status":"publish"}'
eq 'admin publishes through REST' 201 "$STATUS"
SHARED=$(perl -ne 'print $1 if /^\{"id":(\d+)/' <<<"$BODY")
matches 'REST returned the post ID' "$SHARED" '^[0-9]+$'
eq 'publishing scheduled exactly one share event' 1 "$(cron_count)"
eq 'its args are the post ID' "[$SHARED]" "$(wp eval 'foreach (_get_cron_array() as $ev) { foreach ($ev as $hook => $e) { if ($hook === "hoolaha_share_post") { echo json_encode(array_values($e)[0]["args"]); } } }')"
eq 'nothing was sent yet' 0 "$(fake_posts)"
wp cron event run hoolaha_share_post >/dev/null
eq 'wp cron event run exits 0' 0 $?
eq 'exactly one publish request went out' 1 "$(fake_posts)"
KEYHDR=$(fake '$r = $f->requests_to("POST", "/publish/v1/posts")[0]; echo $r->header("Idempotency-Key");')
matches 'it carried the idempotency key' "$KEYHDR" "^${SHARED}:[0-9]+\$"
BODYREQ=$(fake '$r = $f->requests_to("POST", "/publish/v1/posts")[0]; echo $r->body;')
has 'it posts to the chosen brand' "$BODYREQ" "\"brandId\":\"$BRAND\""
has 'it names both channels' "$BODYREQ" '"platforms":["linkedin","bluesky"]'
has 'it carries the title' "$BODYREQ" 'Shared post'
lacks 'it never carries the API key in the body' "$BODYREQ" "$KEY"
eq 'the share result is stored as posted' posted "$(wp eval 'echo get_post_meta('"$SHARED"', "_hoolaha_share_result", true)["status"] ?? "";')"
wp cron event run --due-now >/dev/null
eq 'a further cron run sends nothing more' 1 "$(fake_posts)"

# The imported draft, published: block markup renders on the real front end, and it is shared once too.
wp post update "$ALPHA" --post_status=publish >/dev/null
eq 'publishing the imported post schedules its share' 1 "$(cron_count)"
get "$TMP/none.jar" "/?p=$ALPHA"
eq 'front end: the imported post renders' 200 "$STATUS"
has 'front end: heading' "$BODY" 'Alpha heading'
has 'front end: list' "$BODY" '<li>one</li>'
lacks 'front end: no script from the article' "$BODY" 'alert(1)'
wp cron event run hoolaha_share_post >/dev/null
eq 'one more request for the second post, none repeated' 2 "$(fake_posts)"
eq 'the two idempotency keys differ' 2 "$(fake 'echo count(array_unique(array_map(fn($r) => $r->header("Idempotency-Key"), $f->requests_to("POST", "/publish/v1/posts"))));')"

# Admin surfaces -----------------------------------------------------------------------------------------------------
echo '== Site Health, privacy, activity'
get "$ADMIN" '/wp-admin/site-health.php?tab=debug'
eq 'Site Health debug tab: 200' 200 "$STATUS"
has 'Site Health has the Hoolaha section' "$BODY" 'API host'
has 'Site Health shows the host' "$BODY" 'hoolaha.net'
has 'Site Health masks the key' "$BODY" '****1234'
lacks 'Site Health never shows the whole key' "$BODY" "$KEY"
get "$ADMIN" '/wp-admin/options-privacy.php?tab=policyguide'
if [ "$STATUS" != 200 ]; then get "$ADMIN" '/wp-admin/privacy-policy-guide.php'; fi
eq 'privacy policy guide: 200' 200 "$STATUS"
has 'the privacy policy text is offered' "$BODY" 'This site can connect to Hoolaha'
get "$ADMIN" '/wp-admin/tools.php?page=hoolaha-activity'
eq 'activity log: 200' 200 "$STATUS"
has 'activity log lists an import' "$BODY" 'Imported &quot;Alpha Article&quot; as draft.'
has 'activity log lists a share' "$BODY" 'Shared &quot;Shared post&quot; to LinkedIn, Bluesky.'
has 'the activity screen has the health panel' "$BODY" 'Hoolaha health'
has 'WP-Cron is switched off here, and the panel says so' "$BODY" '<code>cron_disabled</code>'
has 'a finding says why and what to do' "$BODY" 'Why this happens'

# Revoked key --------------------------------------------------------------------------------------------------------
echo '== revoked key'
fake '$f->revoke_key("'"$KEY"'");'
get "$ADMIN" '/wp-admin/options-general.php?page=hoolaha'
NONCE=$(nonce_action hoolaha_check_connection)
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_check_connection -d "_wpnonce=$NONCE"
eq 'Check again redirects' 302 "$STATUS"
eq 'the connection is now unauthorized' unauthorized "$(wp option get hoolaha_connection --format=json | perl -ne 'print $1 if /"state":"(\w+)"/')"
get "$ADMIN" '/wp-admin/edit.php'
has 'Posts shows the Reconnect notice' "$BODY" 'Reconnect'
has 'the notice says what is paused' "$BODY" 'no longer accepts your API key'
get "$ADMIN" '/wp-admin/edit.php?page=hoolaha-articles'
has 'the articles screen shows the same single notice' "$BODY" 'Reconnect'
BEFORE=$(cron_count)
rest_post "$ADMIN" "$AN" '{"title":"Published while revoked","content":"x","status":"publish"}'
eq 'the site still publishes' 201 "$STATUS"
eq 'but no share is queued' "$BEFORE" "$(cron_count)"
get "$ADMIN" '/wp-admin/options-general.php?page=hoolaha'
has 'Settings says the key is invalid' "$BODY" 'Invalid or revoked key'
has 'Settings > Hoolaha counts the findings in words' "$BODY" 'Hoolaha health:'

echo '== health panel and bug report'
get "$ADMIN" '/wp-admin/tools.php?page=hoolaha-activity'
eq 'activity screen: 200' 200 "$STATUS"
has 'the health panel shows the refused key' "$BODY" '<code>unauthorized</code>'
has 'in plain words' "$BODY" 'Hoolaha does not accept your connection key'
has 'the level is a word' "$BODY" '>Problem</span>'
has 'the bug report box is there' "$BODY" 'id="hoolaha-bug-report"'
has 'it is read-only' "$BODY" 'readonly'
has 'the screen says nothing is sent' "$BODY" 'Nothing is sent anywhere'
lacks 'no upload field' "$BODY" 'type="file"'
eq 'the only form on the screen clears the log' 1 "$(grep -o '<form' <<<"$BODY" | wc -l | tr -d ' ')"
REPORT=$(perl -0ne 'print $1 if /<textarea id="hoolaha-bug-report"[^>]*>(.*?)<\/textarea>/s' <<<"$BODY")
has 'the report has its sections' "$REPORT" '== Recent log =='
has 'the report names the problem with its code' "$REPORT" 'unauthorized: Hoolaha does not accept your connection key'
has 'the report knows WP-Cron is off' "$REPORT" 'DISABLE_WP_CRON: yes'
lacks 'the page never holds the key' "$BODY" "$KEY"
lacks 'the report never holds the key' "$REPORT" "$KEY"
lacks 'the report never holds a masked key' "$REPORT" '****1234'
lacks 'the report never holds the site address' "$REPORT" "$BASE"
lacks 'the report never holds the site host' "$REPORT" 'localhost'
lacks 'the report never holds an email address' "$REPORT" '@example.test'
NONCE=$(nonce_action hoolaha_clear_log)
matches 'the clear form carries a nonce' "$NONCE" '^[0-9a-f]{10}$'
LOG_BEFORE=$(wp eval 'echo count((array) get_option("hoolaha_activity_log"));')
if [ "$LOG_BEFORE" -gt 0 ]; then ok "the log has $LOG_BEFORE entries before clearing"; else no 'the log has entries before clearing'; fi
post "$CONTRIB" /wp-admin/admin-post.php -d action=hoolaha_clear_log -d "_wpnonce=$NONCE"
eq 'a contributor cannot clear the log' 403 "$STATUS"
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_clear_log -d "_wpnonce=bad$NONCE"
eq 'a bad nonce cannot clear the log' 403 "$STATUS"
eq 'the log is still there' "$LOG_BEFORE" "$(wp eval 'echo count((array) get_option("hoolaha_activity_log"));')"
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_clear_log -d "_wpnonce=$NONCE"
eq 'an administrator clears the log' 302 "$STATUS"
has 'and lands back on the screen' "$LOCATION" 'hoolaha-activity'
eq 'the log option is gone' gone "$(wp eval 'echo false === get_option("hoolaha_activity_log") ? "gone" : "kept";')"
eq 'clearing left the key alone' "$KEY" "$(wp option get hoolaha_api_key)"

# The key works again, so the data for the uninstall check is all present
fake '$f->restore_key("'"$KEY"'");'
get "$ADMIN" '/wp-admin/options-general.php?page=hoolaha'
NONCE=$(nonce_action hoolaha_check_connection)
post "$ADMIN" /wp-admin/admin-post.php -d action=hoolaha_check_connection -d "_wpnonce=$NONCE" >/dev/null
rest_post "$ADMIN" "$AN" '{"title":"Pending at uninstall","content":"x","status":"publish"}'
eq 'a share event is waiting for the uninstall check' 1 "$(cron_count)"
wp eval 'set_transient("hoolaha_import_error_1", "x", 600);'
BEFORE_OPT=$(db "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%hoolaha%'")
BEFORE_META=$(db "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '%hoolaha%'")
if [ "$BEFORE_OPT" -gt 0 ] && [ "$BEFORE_META" -gt 0 ]; then ok "before uninstall the plugin owns $BEFORE_OPT options and $BEFORE_META meta rows"; else no 'the plugin owns data before the uninstall' "$BEFORE_OPT options, $BEFORE_META meta"; fi
has 'a transient exists before the uninstall' "$(db "SELECT option_name FROM wp_options WHERE option_name LIKE '\\_transient\\_%hoolaha%'")" hoolaha
POSTS_BEFORE=$(wp post list --post_type=post --post_status=any --format=count)
ATT_BEFORE=$(wp post list --post_type=attachment --format=count)

echo '== uninstall'
# --skip-delete: the plugin directory is the working tree; only the uninstall routine must run.
wp plugin uninstall hoolaha-wordpress --deactivate --skip-delete >/dev/null
eq 'wp plugin uninstall exits 0' 0 $?
eq 'no option, lock or transient is left' 0 "$(db "SELECT COUNT(*) FROM wp_options WHERE option_name LIKE '%hoolaha%'")"
eq 'no post meta is left' 0 "$(db "SELECT COUNT(*) FROM wp_postmeta WHERE meta_key LIKE '%hoolaha%'")"
eq 'no user meta is left' 0 "$(db "SELECT COUNT(*) FROM wp_usermeta WHERE meta_key LIKE '%hoolaha%'")"
eq 'no cron event is left' 0 "$(wp cron event list --format=csv --fields=hook | grep -c hoolaha || true)"
eq 'imported posts stay' "$POSTS_BEFORE" "$(wp post list --post_type=post --post_status=any --format=count)"
eq 'the media library stays' "$ATT_BEFORE" "$(wp post list --post_type=attachment --format=count)"
eq 'Alpha Article is still there' 'Alpha Article' "$(wp post get "$ALPHA" --field=post_title)"
eq 'the plugin files are untouched' yes "$([ -f hoolaha.php ] && echo yes || echo no)"

# Debug log ----------------------------------------------------------------------------------------------------------
echo '== debug log'
LOG=$(dc exec -T web sh -c 'cat wp-content/debug.log 2>/dev/null || true' </dev/null)
PLUGIN_ERRORS=$(grep -E 'PHP (Notice|Warning|Deprecated|Fatal error|Parse error|Strict)' <<<"$LOG" | grep -c 'plugins/hoolaha-wordpress' || true)
ANY_FATAL=$(grep -cE 'PHP (Fatal error|Parse error)' <<<"$LOG" || true)
eq 'no PHP notice, warning, deprecation or fatal comes from the plugin' 0 "$PLUGIN_ERRORS"
eq 'no PHP fatal anywhere' 0 "$ANY_FATAL"
eq 'a request-body or log line never contains the API key' 0 "$(grep -c "$KEY" <<<"$LOG" || true)"
OTHER=$(grep -cE 'PHP (Notice|Warning|Deprecated)' <<<"$LOG" || true)
[ "$OTHER" = 0 ] || { echo "   note: $OTHER PHP notices from WordPress itself or the mu-plugin:"; grep -E 'PHP (Notice|Warning|Deprecated)' <<<"$LOG" | head -n 5; }
if [ "$PLUGIN_ERRORS" != 0 ]; then grep 'plugins/hoolaha-wordpress' <<<"$LOG" | head -n 10; fi

echo
echo "wp-test: $PASS passed, $FAIL failed"
[ "$FAIL" = 0 ]
