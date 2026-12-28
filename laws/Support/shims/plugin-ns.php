<?php
/**
 * Namespaced overrides for the plugin's own namespaces.
 *
 * PHP looks for an unqualified function call in the current namespace first and only then in the
 * global one. So defining defined(), time() and error_log() in Hoolaha\* lets the laws control what
 * the plugin sees without touching src/: constants that "exist" or not per run, the fake clock, and a
 * log the laws can scan. Code outside the plugin namespaces is not affected.
 */

declare(strict_types=1);

namespace Hoolaha {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Admin {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Api {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Connection {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Import {
    // The fake DNS stands in for the resolver, as gethostbyname() returns the name when it cannot resolve.
    if (! function_exists(__NAMESPACE__ . '\\gethostbyname')) {
        function gethostbyname(string $hostname): string
        {
            return \Laws\Support\Plugin_Env::gethostbyname($hostname);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Share {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
    if (! function_exists(__NAMESPACE__ . '\\error_log')) {
        function error_log(string $message, int $type = 0, ?string $destination = null, ?string $headers = null): bool
        {
            return \Laws\Support\Plugin_Env::error_log($message);
        }
    }
}

namespace Hoolaha\Activity {
    if (! function_exists(__NAMESPACE__ . '\\defined')) {
        function defined(string $name): bool
        {
            return \Laws\Support\Plugin_Env::defined($name);
        }
    }
    // The log stamps entries with the fake clock.
    if (! function_exists(__NAMESPACE__ . '\\time')) {
        function time(): int
        {
            return \Laws\Support\Plugin_Env::time();
        }
    }
}
