<?php
/**
 * Options, transients and the Settings API of the fake WordPress.
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

use Laws\Support\Wp_Text;

trait Options
{
    /** @var array<string, list<string>> option group => option names */
    public array $registered_settings = [];

    /** @var array<string, array<string, mixed>> option name => register_setting() args */
    public array $setting_args = [];

    /** @var array<string, array<string, array{id: string, title: string, callback: mixed}>> page => section id => section */
    public array $settings_sections = [];

    /** @var array<string, array<string, array<string, array{id: string, title: string, callback: mixed, args: array<string, mixed>}>>> page => section => field id => field */
    public array $settings_fields = [];

    /** @var list<array{setting: string, code: string, message: string, type: string}> */
    public array $settings_errors = [];

    public function get_option(string $option, mixed $default = false, bool $passed_default = true): mixed
    {
        $option = trim($option);
        if ($option === '') {
            return false;
        }
        $pre = $this->hooks->apply("pre_option_{$option}", false, [$option, $default]);
        if ($pre !== false) {
            return $pre;
        }
        if (! isset($this->blog->options[$option])) {
            return $this->hooks->apply("default_option_{$option}", $default, [$option, $passed_default]);
        }
        return $this->hooks->apply("option_{$option}", Wp_Text::from_db($this->blog->options[$option]['value']), [$option]);
    }

    public function sanitize_option(string $option, mixed $value): mixed
    {
        return $this->hooks->apply("sanitize_option_{$option}", $value, [$option, $value]);
    }

    public function add_option(string $option, mixed $value = '', string $deprecated = '', mixed $autoload = 'yes'): bool
    {
        $option = trim($option);
        if ($option === '') {
            return false;
        }
        $value = $this->sanitize_option($option, $value);
        if (isset($this->blog->options[$option])) {
            return false;
        }
        $this->hooks->run_action('add_option', [$option, $value]);
        $this->blog->options[$option] = ['value' => Wp_Text::to_db($value), 'autoload' => $autoload === 'no' || $autoload === false ? 'no' : 'yes'];
        $this->hooks->run_action("add_option_{$option}", [$option, $value]);
        $this->hooks->run_action('added_option', [$option, $value]);
        return true;
    }

    public function update_option(string $option, mixed $value, mixed $autoload = null): bool
    {
        $option = trim($option);
        if ($option === '') {
            return false;
        }
        $value = $this->sanitize_option($option, $value);
        $old = $this->get_option($option);
        $value = $this->hooks->apply("pre_update_option_{$option}", $value, [$old, $option]);
        $value = $this->hooks->apply('pre_update_option', $value, [$option, $old]);
        if ($value === $old || Wp_Text::maybe_serialize($value) === Wp_Text::maybe_serialize($old)) {
            return false;
        }
        // Core: a stored value equal to the registered default counts as "missing". The option is added again, so its autoload flag is lost.
        if (isset($this->blog->options[$option]) && $this->hooks->apply("default_option_{$option}", false, [$option, false]) === $old) {
            unset($this->blog->options[$option]);
        }
        if (! isset($this->blog->options[$option])) {
            return $this->add_option($option, $value, '', $autoload ?? 'yes');
        }
        $this->hooks->run_action('update_option', [$option, $old, $value]);
        $this->blog->options[$option]['value'] = Wp_Text::to_db($value);
        if ($autoload !== null) {
            $this->blog->options[$option]['autoload'] = $autoload === 'no' || $autoload === false ? 'no' : 'yes';
        }
        $this->hooks->run_action("update_option_{$option}", [$old, $value, $option]);
        $this->hooks->run_action('updated_option', [$option, $old, $value]);
        return true;
    }

    public function delete_option(string $option): bool
    {
        $option = trim($option);
        if ($option === '' || ! isset($this->blog->options[$option])) {
            return false;
        }
        $this->hooks->run_action('delete_option', [$option]);
        unset($this->blog->options[$option]);
        $this->hooks->run_action("delete_option_{$option}", [$option]);
        $this->hooks->run_action('deleted_option', [$option]);
        return true;
    }

    /** Names of the options WordPress would load on every request. @return list<string> */
    public function autoloaded_options(): array
    {
        return array_keys(array_filter($this->blog->options, static fn (array $o): bool => $o['autoload'] === 'yes'));
    }

    public function set_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        $timeout = '_transient_timeout_' . $transient;
        $name = '_transient_' . $transient;
        if ($this->get_option($name) === false) {
            $autoload = 'yes';
            if ($expiration) {
                $autoload = 'no';
                $this->add_option($timeout, $this->now + $expiration, '', 'no');
            }
            $result = $this->add_option($name, $value, '', $autoload);
        } else {
            $update = true;
            $result = false;
            if ($expiration) {
                if ($this->get_option($timeout) === false) {
                    $this->delete_option($name);
                    $this->add_option($timeout, $this->now + $expiration, '', 'no');
                    $result = $this->add_option($name, $value, '', 'no');
                    $update = false;
                } else {
                    $this->update_option($timeout, $this->now + $expiration);
                }
            }
            if ($update) {
                $result = $this->update_option($name, $value);
            }
        }
        if ($result) {
            $this->hooks->run_action("set_transient_{$transient}", [$value, $expiration, $transient]);
            $this->hooks->run_action('setted_transient', [$transient, $value, $expiration]);
        }
        return $result;
    }

    public function get_transient(string $transient): mixed
    {
        $pre = $this->hooks->apply("pre_transient_{$transient}", false, [$transient]);
        if ($pre !== false) {
            return $pre;
        }
        $value = $this->get_option('_transient_' . $transient);
        $timeout = $this->get_option('_transient_timeout_' . $transient);
        if ($timeout !== false && (int) $timeout < $this->now) {
            $this->delete_option('_transient_' . $transient);
            $this->delete_option('_transient_timeout_' . $transient);
            $value = false;
        }
        return $this->hooks->apply("transient_{$transient}", $value, [$transient]);
    }

    public function delete_transient(string $transient): bool
    {
        $result = $this->delete_option('_transient_' . $transient);
        if ($result) {
            $this->delete_option('_transient_timeout_' . $transient);
            $this->hooks->run_action('deleted_transient', [$transient]);
        }
        return $result;
    }

    /** @param array<string, mixed> $args */
    public function register_setting(string $group, string $option, array $args = []): void
    {
        $args += ['type' => 'string', 'default' => null, 'sanitize_callback' => null];
        $this->registered_settings[$group][] = $option;
        $this->setting_args[$option] = $args;
        if (is_callable($args['sanitize_callback'])) {
            $this->hooks->add("sanitize_option_{$option}", $args['sanitize_callback']);
        }
        // Core: a registered default answers get_option() when the call passed no default of its own.
        $this->hooks->add(
            "default_option_{$option}",
            fn (mixed $default, string $name, bool $passed): mixed => $passed ? $default : ($this->setting_args[$name]['default'] ?? $default),
            10,
            3
        );
    }

    public function add_settings_section(string $id, string $title, mixed $callback, string $page): void
    {
        $this->settings_sections[$page][$id] = ['id' => $id, 'title' => $title, 'callback' => $callback];
    }

    /** @param array<string, mixed> $args */
    public function add_settings_field(string $id, string $title, mixed $callback, string $page, string $section = 'default', array $args = []): void
    {
        $this->settings_fields[$page][$section][$id] = ['id' => $id, 'title' => $title, 'callback' => $callback, 'args' => $args];
    }

    /** Core prints only the sections that were registered; fields in an unregistered section never appear. */
    public function do_settings_sections(string $page): void
    {
        foreach ($this->settings_sections[$page] ?? [] as $section) {
            if ($section['title'] !== '') {
                echo "<h2>{$section['title']}</h2>\n";
            }
            if ($section['callback']) {
                ($section['callback'])($section);
            }
            if (! isset($this->settings_fields[$page][$section['id']])) {
                continue;
            }
            echo '<table class="form-table" role="presentation">';
            $this->do_settings_fields($page, $section['id']);
            echo '</table>';
        }
    }

    public function do_settings_fields(string $page, string $section): void
    {
        foreach ($this->settings_fields[$page][$section] ?? [] as $field) {
            $class = '';
            if (! empty($field['args']['class'])) {
                $class = ' class="' . Wp_Text::esc_html($field['args']['class']) . '"';
            }
            echo "<tr{$class}>";
            if (! empty($field['args']['label_for'])) {
                echo '<th scope="row"><label for="' . Wp_Text::esc_html($field['args']['label_for']) . '">' . $field['title'] . '</label></th>';
            } else {
                echo '<th scope="row">' . $field['title'] . '</th>';
            }
            echo '<td>';
            ($field['callback'])($field['args']);
            echo '</td></tr>';
        }
    }

    public function settings_fields(string $group): void
    {
        echo "<input type='hidden' name='option_page' value='" . Wp_Text::esc_html($group) . "' />";
        echo '<input type="hidden" name="action" value="update" />';
        $this->wp_nonce_field("{$group}-options");
    }

    public function add_settings_error(string $setting, string $code, string $message, string $type = 'error'): void
    {
        $this->settings_errors[] = ['setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type];
    }

    /** @return list<array{setting: string, code: string, message: string, type: string}> */
    public function get_settings_errors(string $setting = '', bool $sanitize = false): array
    {
        if ($sanitize) {
            $this->sanitize_option($setting, $this->get_option($setting));
        }
        if (! empty($_GET['settings-updated']) && $this->settings_errors === []) {
            $stored = $this->get_transient('settings_errors');
            if (is_array($stored)) {
                $this->settings_errors = $stored;
            }
            $this->delete_transient('settings_errors');
        }
        return array_values(array_filter($this->settings_errors, static fn (array $e): bool => $setting === '' || $e['setting'] === $setting));
    }

    public function settings_errors(string $setting = '', bool $sanitize = false): void
    {
        $seen = [];
        foreach ($this->get_settings_errors($setting, $sanitize) as $e) {
            if (isset($seen[$e['code']])) {
                continue;
            }
            $seen[$e['code']] = true;
            $type = $e['type'] === 'updated' ? 'success' : $e['type'];
            echo '<div id="setting-error-' . Wp_Text::esc_html($e['code']) . '" class="notice notice-' . Wp_Text::esc_html($type) . ' settings-error is-dismissible"><p><strong>' . $e['message'] . '</strong></p></div>';
        }
    }

    /** @param array<string, string>|null $other */
    public function submit_button(?string $text = null, string $type = 'primary', string $name = 'submit', bool $wrap = true, ?array $other = null): void
    {
        $classes = ['button'];
        foreach (explode(' ', $type) as $t) {
            if ($t === 'secondary' || $t === 'button-secondary') {
                continue;
            }
            $classes[] = in_array($t, ['primary', 'small', 'large'], true) ? 'button-' . $t : $t;
        }
        $attrs = '';
        foreach ($other ?? [] as $k => $v) {
            if ($k === 'id') {
                continue;
            }
            $attrs .= ' ' . Wp_Text::esc_html($k) . '="' . Wp_Text::esc_html($v) . '"';
        }
        $button = '<input type="submit" name="' . Wp_Text::esc_html($name) . '" id="' . Wp_Text::esc_html($other['id'] ?? $name) . '" class="' . Wp_Text::esc_html(implode(' ', $classes)) . '" value="' . Wp_Text::esc_html($text ?? 'Save Changes') . '"' . $attrs . ' />';
        echo $wrap ? '<p class="submit">' . $button . '</p>' : $button;
    }
}
