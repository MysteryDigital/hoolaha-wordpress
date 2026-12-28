<?php
/**
 * Media library and file downloads of the fake WordPress.
 *
 * Temporary files are real files in the system temp directory, so the plugin's
 * filesize() and unlink calls work. Every one is tracked: see leaked_temp_files().
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

use Laws\Support\Wp_Text;

trait Media
{
    private const UPLOAD_MIMES = ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp'];

    /** @var list<string> */
    public array $temp_files = [];

    /** When true the media library refuses every sideload (disk full, folder not writable). Core leaves the temp file where it is. */
    public bool $sideload_fails = false;

    public function wp_tempnam(string $filename = ''): string|false
    {
        $path = tempnam(sys_get_temp_dir(), 'hlaw');
        if ($path === false) {
            return false;
        }
        $this->temp_files[] = $path;
        return $path;
    }

    /** Temp files created through wp_tempnam() that still exist: a plugin that fails and does not clean up leaves some. @return list<string> */
    public function leaked_temp_files(): array
    {
        return array_values(array_filter($this->temp_files, 'file_exists'));
    }

    public function cleanup_temp_files(): void
    {
        foreach ($this->temp_files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->temp_files = [];
    }

    public function wp_delete_file(string $file): void
    {
        $delete = $this->hooks->apply('wp_delete_file', $file);
        if (! empty($delete) && is_string($delete) && is_file($delete)) {
            unlink($delete);
        }
    }

    public function wp_get_image_mime(string $file): string|false
    {
        $info = is_file($file) ? @getimagesize($file) : false;
        return is_array($info) && isset($info['mime']) ? $info['mime'] : false;
    }

    /** Core download_url(): wp_safe_remote_get into a temp file; a non-200 answer leaves nothing behind. */
    public function download_url(string $url, int $timeout = 300): string|\WP_Error
    {
        if ($url === '') {
            return new \WP_Error('http_no_url', 'No URL Provided.');
        }
        $tmp = $this->wp_tempnam((string) basename((string) parse_url($url, PHP_URL_PATH)));
        if ($tmp === false) {
            return new \WP_Error('http_no_file', 'Could not create temporary file.');
        }
        $response = $this->http()->request($url, ['timeout' => $timeout, 'stream' => true, 'filename' => $tmp, 'reject_unsafe_urls' => true]);
        if ($response instanceof \WP_Error) {
            @unlink($tmp);
            return $response;
        }
        $code = (int) $response['response']['code'];
        if ($code !== 200) {
            @unlink($tmp);
            return new \WP_Error('http_404', trim((string) $response['response']['message']), ['code' => $code]);
        }
        return $tmp;
    }

    /**
     * Core media_handle_sideload(): moves the temp file into the library and creates the attachment.
     *
     * @param array{name: string, tmp_name: string} $file_array
     */
    public function media_handle_sideload(array $file_array, int $post_id = 0, ?string $desc = null): int|\WP_Error
    {
        $tmp = $file_array['tmp_name'];
        if (! is_file($tmp) || filesize($tmp) === 0) {
            return new \WP_Error('upload_error', 'File is empty. Please upload something more substantial. This error could also be caused by uploads being disabled in your php.ini or by post_max_size being defined as smaller than upload_max_filesize in php.ini.');
        }
        if ($this->sideload_fails) {
            return new \WP_Error('upload_error', 'Unable to create the upload directory.');
        }
        $name = Wp_Text::sanitize_file_name($file_array['name']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = null;
        foreach (self::UPLOAD_MIMES as $exts => $m) {
            if (in_array($ext, explode('|', $exts), true)) {
                $mime = $m;
            }
        }
        // Core also compares the real image type with the extension and refuses a mismatch.
        if ($mime === null || $this->wp_get_image_mime($tmp) !== $mime) {
            return new \WP_Error('upload_error', 'Sorry, you are not allowed to upload this file type.');
        }
        $bytes = (string) file_get_contents($tmp);
        unlink($tmp);
        $dir = gmdate('Y/m', $this->now);
        $url = $this->home_url("wp-content/uploads/{$dir}/{$name}");
        $title = $desc ?? (string) preg_replace('/\.[^.]+$/', '', $name);
        $id = $this->wp_insert_post(
            Wp_Text::slash(['post_mime_type' => $mime, 'guid' => $url, 'post_parent' => $post_id, 'post_title' => $title, 'post_type' => 'attachment', 'post_status' => 'inherit']),
            true
        );
        if ($id instanceof \WP_Error) {
            return $id;
        }
        $this->blog->files[$id] = $bytes;
        $this->update_post_meta($id, '_wp_attached_file', "{$dir}/{$name}");
        return $id;
    }

    public function wp_get_attachment_url(int $id): string|false
    {
        $post = $this->get_post($id);
        return $post && $post->post_type === 'attachment' ? $post->guid : false;
    }

    /** @return list<\WP_Post> every attachment of the current site */
    public function attachments(): array
    {
        return array_values(array_filter(array_map(fn (\WP_Post $p): \WP_Post => clone $p, $this->blog->posts), static fn (\WP_Post $p): bool => $p->post_type === 'attachment'));
    }
}
