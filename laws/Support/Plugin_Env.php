<?php
/**
 * What the namespaced overrides in shims/plugin-ns.php call: the plugin's view of constants, time and its log.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Plugin_Env
{
    public static function defined(string $name): bool
    {
        $wp = Fake_Wp::maybe();
        if ($wp !== null && array_key_exists($name, $wp->constants)) {
            return $wp->constants[$name];
        }
        return \defined($name);
    }

    public static function time(): int
    {
        return Fake_Wp::maybe()?->now ?? \time();
    }

    public static function gethostbyname(string $host): string
    {
        $ip = Fake_Wp::maybe()?->http()->lookup($host);
        return is_string($ip) ? $ip : $host;
    }

    public static function error_log(string $message): bool
    {
        Fake_Wp::maybe()?->error_log($message);
        return true;
    }
}
