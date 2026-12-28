<?php
/**
 * WordPress classes the plugin touches. Declaration only: laws/ is scanned and loaded as a whole.
 */

declare(strict_types=1);

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        /** @var array<string, list<string>> */
        public array $errors = [];

        /** @var array<string, mixed> */
        public array $error_data = [];

        public function __construct(string|int $code = '', string $message = '', mixed $data = '')
        {
            if ($code === '') {
                return;
            }
            $this->errors[$code][] = $message;
            if ($data !== '') {
                $this->error_data[$code] = $data;
            }
        }

        /** @return list<string|int> */
        public function get_error_codes(): array
        {
            return array_keys($this->errors);
        }

        public function get_error_code(): string|int
        {
            return $this->get_error_codes()[0] ?? '';
        }

        /** @return list<string> */
        public function get_error_messages(string|int $code = ''): array
        {
            if ($code === '') {
                return array_merge([], ...array_values($this->errors));
            }
            return $this->errors[$code] ?? [];
        }

        public function get_error_message(string|int $code = ''): string
        {
            $code = $code === '' ? $this->get_error_code() : $code;
            return $this->errors[$code][0] ?? '';
        }

        public function get_error_data(string|int $code = ''): mixed
        {
            $code = $code === '' ? $this->get_error_code() : $code;
            return $this->error_data[$code] ?? null;
        }

        public function has_errors(): bool
        {
            return $this->errors !== [];
        }

        public function add(string|int $code, string $message, mixed $data = ''): void
        {
            $this->errors[$code][] = $message;
            if ($data !== '') {
                $this->error_data[$code] = $data;
            }
        }
    }
}

if (! class_exists('WP_Post')) {
    class WP_Post
    {
        public int $ID = 0;
        public string $post_author = '0';
        public string $post_date = '0000-00-00 00:00:00';
        public string $post_date_gmt = '0000-00-00 00:00:00';
        public string $post_content = '';
        public string $post_title = '';
        public string $post_excerpt = '';
        public string $post_status = 'publish';
        public string $comment_status = 'open';
        public string $ping_status = 'open';
        public string $post_password = '';
        public string $post_name = '';
        public string $to_ping = '';
        public string $pinged = '';
        public string $post_modified = '0000-00-00 00:00:00';
        public string $post_modified_gmt = '0000-00-00 00:00:00';
        public string $post_content_filtered = '';
        public int $post_parent = 0;
        public string $guid = '';
        public int $menu_order = 0;
        public string $post_type = 'post';
        public string $post_mime_type = '';
        public string $comment_count = '0';
        public string $filter = 'raw';

        /** @param array<string, mixed> $data */
        public function __construct(array $data = [])
        {
            foreach ($data as $key => $value) {
                if (property_exists($this, $key)) {
                    $this->$key = match ($key) {
                        'ID', 'post_parent', 'menu_order' => (int) $value,
                        default => (string) $value,
                    };
                }
            }
        }

        /** @return array<string, mixed> */
        public function to_array(): array
        {
            return get_object_vars($this);
        }
    }
}

if (! class_exists('WP_User')) {
    class WP_User
    {
        public int $ID = 0;
        public string $user_login = '';
        public string $user_email = '';
        public string $display_name = '';
        public string $user_pass = '';

        /** @var list<string> */
        public array $roles = [];

        /** @var array<string, bool> */
        public array $allcaps = [];

        public function exists(): bool
        {
            return $this->ID > 0;
        }

        public function has_cap(string $cap, mixed ...$args): bool
        {
            return Laws\Support\Fake_Wp::current()->user_can($this->ID, $cap, ...$args);
        }
    }
}

if (! class_exists('WP_Post_Type')) {
    class WP_Post_Type
    {
        public string $label = '';
        public bool $public = false;
        public bool $publicly_queryable = false;
        public bool $show_ui = false;
        public bool $hierarchical = false;
        public bool $exclude_from_search = false;
        public string $_edit_link = 'post.php?post=%d';

        /** @var list<string> */
        public array $supports = [];

        public function __construct(public string $name = '', array $args = [])
        {
            foreach ($args as $key => $value) {
                if (property_exists($this, $key)) {
                    $this->$key = $value;
                }
            }
        }
    }
}

if (! class_exists('WP_Screen')) {
    class WP_Screen
    {
        public function __construct(public string $id = '', public string $base = '', public string $post_type = '', public string $parent_base = '')
        {
        }
    }
}
