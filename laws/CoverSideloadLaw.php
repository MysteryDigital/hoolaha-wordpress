<?php

declare(strict_types=1);

namespace Laws;

use Laws\Support\Fake_Web;
use Laws\Support\Plugin_Fixture;
use Lexlegis\Gen;
use Lexlegis\Law;

/**
 * L06: cover images (B3, E6). Random cover URLs are served by the fake web; the article is imported through
 * the admin form. Only an HTTPS image of an allowed type and size from a public address may reach the media
 * library, however the URL gets there (redirects included). Anything else is refused and the import still works.
 */
final class CoverSideloadLaw extends Law
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const HOSTS = [
        'public' => ['img-public.example', null],
        'private_10' => ['lan10.example', '10.1.2.3'],
        'private_192' => ['lan192.example', '192.168.1.9'],
        'private_172' => ['lan172.example', '172.20.0.4'],
        'loopback_name' => ['localhost', '127.0.0.1'],
        'loopback_ip' => ['127.0.0.1', null],
        'private_ip' => ['10.0.0.8', null],
        
        'unknown' => ['no-such-host.example', null],
        'link_local' => ['metadata.example', '169.254.169.254'],
    ];
    private const TYPES = ['png', 'jpg', 'gif', 'webp', 'text', 'html', 'svg', 'not_found', 'server_error', 'slow'];
    private const EXT = ['png' => 'png', 'jpg' => 'jpg', 'gif' => 'gif', 'webp' => 'webp'];

    private Plugin_Fixture $fx;

    private string $brand = '';

    private int $n = 0;

    /** Files of 10 MB are kept by the fakes for the whole run: only one per run keeps memory in check. */
    private bool $big_used = false;

    /** @var int attachments the rules say must exist */
    private int $expected_attachments = 0;

    /** @var array<int, array{stored: bool, md5: string, ext: string, label: string}> post ID => outcome */
    private array $imported = [];

    protected function given(): void
    {
        // The 10 MB boundary file is held by the route, the response, the download and the library at once.
        ini_set('memory_limit', '768M');
        $this->fx = Plugin_Fixture::boot();
        $brand = $this->fx->hoolaha->add_brand();
        $this->fx->connect($this->fx->hoolaha->issue_key(), $brand);
        $this->brand = $brand;
        $this->n = 0;
        $this->big_used = false;
        $this->expected_attachments = 0;
        $this->imported = [];
    }

    protected function afterRun(): void
    {
        $this->fx->shutdown();
    }

    protected function actions(): array
    {
        return [
            $this->action('import_with_cover', [
                'scheme' => Gen::choice(['https', 'https', 'https', 'http']),
                'host' => Gen::choice(array_keys(self::HOSTS)),
                'redirect' => Gen::choice(['none', 'none', 'to_public_https', 'to_http', 'to_private', 'to_link_local', 'loop']),
                'type' => Gen::choice(self::TYPES),
                'size' => Gen::choice(['small', 'small', 'max_minus_one', 'max', 'over']),
                'lying' => Gen::bool(),
                'library_full' => Gen::choice([false, false, false, true]),
            ], function (string $scheme, string $host, string $redirect, string $type, string $size, bool $lying, bool $library_full): void {
                $this->fx->wp->sideload_fails = $library_full;
                if ($library_full) { // Only a cover that passes every check reaches the library, so make this one pass.
                    [$scheme, $host, $redirect, $type, $size] = ['https', 'public', 'none', 'png', 'small'];
                }
                $this->import_cover($scheme, $host, $redirect, $type, $size, $lying, $library_full);
            }),
            $this->action('wait', ['seconds' => Gen::int(1, 3600)], function (int $seconds): void {
                $this->fx->advance_clock($seconds);
            }),
        ];
    }

    private function url(string $scheme, string $host_kind, string $path): string
    {
        [$host, $ip] = self::HOSTS[$host_kind];
        if ($ip !== null) {
            $this->fx->web->host_at($host, $ip);
        }
        return "{$scheme}://{$host}{$path}";
    }

    private function serve(string $url, string $type, string $size, bool $lying): void
    {
        $web = $this->fx->web;
        $bytes = match ($size) {
            'max_minus_one' => self::MAX_BYTES - 1,
            'max' => self::MAX_BYTES,
            'over' => self::MAX_BYTES + 100,
            default => 2048,
        };
        switch ($type) {
            case 'png':
            case 'jpg':
            case 'gif':
            case 'webp':
                // A lying server says the file is a page: the plugin must look at the bytes.
                $web->image($url, $type, $bytes, $lying ? 'text/html' : null);
                break;
            case 'text':
                $web->respond($url, 200, 'just words', ['Content-Type' => $lying ? 'image/png' : 'text/plain']);
                break;
            case 'html':
                $web->respond($url, 200, '<html><script>alert(1)</script></html>', ['Content-Type' => $lying ? 'image/png' : 'text/html']);
                break;
            case 'svg':
                $web->respond($url, 200, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', ['Content-Type' => $lying ? 'image/png' : 'image/svg+xml']);
                break;
            case 'server_error':
                $web->respond($url, 500, 'oops');
                break;
            case 'slow':
                $web->respond($url, 200, Fake_Web::image_bytes('png', 2048), ['Content-Type' => 'image/png'], 30.0);
                break;
            default: // not_found
                $web->exist((string) parse_url($url, PHP_URL_HOST));
        }
    }

    private function import_cover(string $scheme, string $host, string $redirect, string $type, string $size, bool $lying, bool $library_full = false): void
    {
        $slug = 'cover-' . ++$this->n;
        if ($size !== 'small' && ($this->big_used || ! in_array($type, ['png', 'jpg', 'gif', 'webp'], true))) {
            $size = 'small';
        }
        $this->big_used = $this->big_used || $size !== 'small';
        $start = $this->url($scheme, $host, "/{$slug}");
        $final = $start;
        $final_host = $host;
        $final_scheme = $scheme;
        $exists = $host !== 'unknown'; // An unknown name must stay unknown: serving it would create the host.
        if ($redirect !== 'none' && $exists) {
            $final_host = match ($redirect) {
                'to_private' => 'private_10',
                'to_link_local' => 'link_local',
                default => 'public',
            };
            $final_scheme = $redirect === 'to_http' ? 'http' : 'https';
            $final = $redirect === 'loop' ? $start : $this->url($final_scheme, $final_host, "/final-{$slug}");
            $this->fx->web->redirect($start, $final);
        }
        if ($exists && $redirect !== 'loop') {
            $this->serve($final, $type, $size, $lying);
        }

        $served = in_array($type, ['png', 'jpg', 'gif', 'webp'], true);
        $too_big = in_array($size, ['max', 'over'], true); // Exactly 10 MB is already too big: the rule is "under 10 MB".
        // Allowed: HTTPS on a public address with no redirect, a real image of an allowed type under 10 MB, an answer in time.
        $stored = $scheme === 'https' && $host === 'public' && $final_scheme === 'https' && $final_host === 'public'
            && $redirect === 'none' && $served && ! $too_big && ! $library_full; // The plugin follows no redirect: a CDN hop is refused, never followed into http or a private host.
        $bytes = $served ? Fake_Web::image_bytes($type, $size === 'max_minus_one' ? self::MAX_BYTES - 1 : 2048) : '';

        $this->fx->hoolaha->add_article($this->brand, $slug, "Cover {$slug}", "Body.\n", 'Excerpt.', $start);
        $this->fx->as_user('editor');
        $before = $this->fx->wp->get_posts(['post_type' => 'post', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1]);
        $result = $this->fx->admin_post('hoolaha_import_article', ['slug' => $slug]);
        $label = ($library_full ? 'library full ' : '') . "scheme={$scheme} host={$host} redirect={$redirect} type={$type} size={$size} lying=" . ($lying ? 'yes' : 'no');

        $this->assertTrue($result->completed(), "B3: the import must finish whatever happens to the cover ({$label}).");
        $created = array_values(array_diff($this->fx->wp->get_posts(['post_type' => 'post', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => -1]), $before));
        $this->assertCount(1, $created, "B3: a cover that fails never blocks the import: the post must be created ({$label}).");
        $this->imported[(int) $created[0]] = ['stored' => $stored, 'md5' => md5($bytes), 'ext' => self::EXT[$type] ?? '', 'label' => $label];
        $this->expected_attachments += $stored ? 1 : 0;
    }

    protected function check(): void
    {
        $attachments = $this->fx->wp->attachments();
        $this->assertCount($this->expected_attachments, $attachments, 'E6: exactly the covers that are HTTPS images of an allowed type and size on a public address are in the media library.' . $this->describe());
        $this->assertSame([], $this->fx->wp->leaked_temp_files(), 'E6: a refused or failed cover download leaves no temporary file behind.');

        foreach ($this->imported as $post_id => $m) {
            $thumb = (int) $this->fx->wp->get_post_thumbnail_id($post_id);
            $this->assertSame($m['stored'], $thumb > 0, "E6: post {$post_id} has a featured image only if the cover was acceptable ({$m['label']}).");
            if ($m['stored']) {
                $attachment = $this->fx->wp->get_post($thumb);
                $this->assertSame($post_id, (int) $attachment->post_parent, 'The cover is attached to its post, not hotlinked.');
                $this->assertSame('image/' . ($m['ext'] === 'jpg' ? 'jpeg' : $m['ext']), $attachment->post_mime_type, "E6: the stored type follows the real bytes ({$m['label']}).");
                $this->assertStringStartsWith($this->fx->wp->home_url(), (string) $this->fx->wp->wp_get_attachment_url($thumb), 'B3: the featured image lives on this site.');
                $this->assertSame($m['md5'], md5($this->fx->wp->blog->files[$thumb] ?? ''), 'E6: the stored file is the downloaded image, unchanged.');
            }
        }

        foreach ($this->fx->traffic() as $request) {
            if ($request->host === 'hoolaha.net' || $request->outcome !== 'sent') {
                continue;
            }
            $this->assertGreaterThan(0, (int) ($request->args['limit_response_size'] ?? 0), "E6: a cover download must cap the response size, or a huge file is read into memory first ({$request->url}).");
            $this->assertLessThanOrEqual(10 * 1048576, (int) $request->args['limit_response_size'], 'E6: the cover size cap is at most 10 MB.');
            $this->assertSame('https', $request->scheme, "E6: no cover may be fetched over plain http, redirects included ({$request->url}).");
            $this->assertNotContains($request->host, ['lan10.example', 'lan192.example', 'lan172.example', 'localhost', '127.0.0.1', '10.0.0.8', 'metadata.example', 'no-such-host.example'], "E6: a private, loopback or link-local address must never be contacted ({$request->url}).");
        }
    }

    private function describe(): string
    {
        return "\nCovers so far:\n" . implode("\n", array_map(static fn (array $m): string => ($m['stored'] ? 'accept ' : 'refuse ') . $m['label'], $this->imported));
    }

    protected function runs(): int
    {
        return 200;
    }

    protected function maxActions(): int
    {
        return 5;
    }
}
