<?php
/**
 * Constants of WordPress and of the plugin's wp-config options.
 *
 * A PHP constant cannot be undefined, so the values below are fixed for the whole process and the
 * plugin namespaces get a defined() shim (plugin-ns.php) that reports them as defined or not,
 * according to Fake_Wp::$constants. HOOLAHA_API_KEY is Fake_Hoolaha::CONSTANT_KEY.
 */

declare(strict_types=1);

$hoolaha_law_constants = [
    'KB_IN_BYTES' => 1024, 'MB_IN_BYTES' => 1048576, 'GB_IN_BYTES' => 1073741824,
    'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800,
    'MONTH_IN_SECONDS' => 2592000, 'YEAR_IN_SECONDS' => 31536000,
    'OBJECT' => 'OBJECT', 'ARRAY_A' => 'ARRAY_A', 'ARRAY_N' => 'ARRAY_N',
    // Virtual constants: defined here, "exist" only while Fake_Wp::$constants says so.
    'WP_DEBUG_LOG' => true,
    'DOING_AUTOSAVE' => true,
    'HOOLAHA_API_KEY' => 'hk_const_0001',
    'HOOLAHA_API_BASE_URL' => 'https://staging.hoolaha.example/api',
    'WP_UNINSTALL_PLUGIN' => 'hoolaha/hoolaha.php',
];
foreach ($hoolaha_law_constants as $hoolaha_name => $hoolaha_value) {
    if (! defined($hoolaha_name)) {
        define($hoolaha_name, $hoolaha_value);
    }
}
unset($hoolaha_law_constants, $hoolaha_name, $hoolaha_value);
