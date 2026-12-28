<?php
/**
 * The data of one site: what a blog's tables hold. Multisite has several.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Wp_Blog
{
    /** @var array<string, array{value: string, autoload: string}> option name => stored string and autoload flag */
    public array $options = [];

    /** @var array<int, \WP_Post> */
    public array $posts = [];

    /** @var array<int, array<string, list<string>>> post id => meta key => stored strings */
    public array $meta = [];

    /** @var array<string, array<int, array{term_id: int, name: string, slug: string}>> taxonomy => term id => term */
    public array $terms = [];

    /** @var array<int, array<string, list<int>>> post id => taxonomy => term ids */
    public array $relationships = [];

    /** @var array<int, string> attachment id => file bytes */
    public array $files = [];

    /** @var array<int, array<string, array<string, array{schedule: string|false, args: array<mixed>, interval?: int}>>> */
    public array $cron = [];

    public int $next_id = 10;

    public int $next_term = 2;

    public function __construct(public int $id, public string $url, string $name = 'Law Test Site')
    {
        $defaults = [
            'siteurl' => $url, 'home' => $url, 'blogname' => $name, 'blogdescription' => 'Just another site',
            'admin_email' => 'admin@example.test', 'date_format' => 'F j, Y', 'time_format' => 'g:i a',
            'timezone_string' => 'UTC', 'gmt_offset' => '0', 'default_category' => '1', 'WPLANG' => '',
            'permalink_structure' => '', 'blog_public' => '1', 'users_can_register' => '0',
        ];
        foreach ($defaults as $name => $value) {
            $this->options[$name] = ['value' => $value, 'autoload' => 'yes'];
        }
        $this->terms['category'][1] = ['term_id' => 1, 'name' => 'Uncategorized', 'slug' => 'uncategorized'];
    }
}
