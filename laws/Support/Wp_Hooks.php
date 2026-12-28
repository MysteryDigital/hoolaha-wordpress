<?php
/**
 * The WordPress hook registry (add_action, add_filter, do_action, apply_filters and friends).
 */

declare(strict_types=1);

namespace Laws\Support;

final class Wp_Hooks
{
    /** @var array<string, array<int, list<array{callable, int}>>> tag => priority => [callback, accepted args] */
    private array $callbacks = [];

    /** @var array<string, int> */
    private array $action_counts = [];

    /** @var array<string, int> */
    private array $filter_counts = [];

    /** @var list<string> */
    private array $stack = [];

    public function add(string $tag, callable $callback, int $priority = 10, int $accepted_args = 1): true
    {
        $this->callbacks[$tag][$priority][] = [$callback, $accepted_args];
        ksort($this->callbacks[$tag]);
        return true;
    }

    public function remove(string $tag, callable $callback, int $priority = 10): bool
    {
        foreach ($this->callbacks[$tag][$priority] ?? [] as $i => [$cb]) {
            if ($cb === $callback) {
                unset($this->callbacks[$tag][$priority][$i]);
                $this->callbacks[$tag][$priority] = array_values($this->callbacks[$tag][$priority]);
                return true;
            }
        }
        return false;
    }

    public function remove_all(string $tag, int|false $priority = false): true
    {
        if ($priority === false) {
            unset($this->callbacks[$tag]);
        } else {
            unset($this->callbacks[$tag][$priority]);
        }
        return true;
    }

    /** has_filter(): without a callback, whether any is registered; with one, its priority or false. */
    public function has(string $tag, callable|false $callback = false): bool|int
    {
        if (empty($this->callbacks[$tag])) {
            return false;
        }
        if ($callback === false) {
            return true;
        }
        foreach ($this->callbacks[$tag] as $priority => $list) {
            foreach ($list as [$cb]) {
                if ($cb === $callback) {
                    return $priority;
                }
            }
        }
        return false;
    }

    /** @param list<mixed> $args */
    public function run_action(string $tag, array $args): void
    {
        $this->action_counts[$tag] = ($this->action_counts[$tag] ?? 0) + 1;
        $this->filter_counts[$tag] = ($this->filter_counts[$tag] ?? 0) + 1;
        $this->stack[] = $tag;
        try {
            foreach (array_keys($this->callbacks[$tag] ?? []) as $priority) {
                // Count is re-read each pass: a callback may add another at the same priority.
                for ($i = 0; $i < count($this->callbacks[$tag][$priority] ?? []); $i++) {
                    [$cb, $accepted] = $this->callbacks[$tag][$priority][$i];
                    $cb(...array_slice($args, 0, $accepted));
                }
            }
        } finally {
            array_pop($this->stack);
        }
    }

    /** @param list<mixed> $args extra arguments after the value */
    public function apply(string $tag, mixed $value, array $args = []): mixed
    {
        $this->filter_counts[$tag] = ($this->filter_counts[$tag] ?? 0) + 1;
        if (empty($this->callbacks[$tag])) {
            return $value;
        }
        $this->stack[] = $tag;
        try {
            foreach (array_keys($this->callbacks[$tag]) as $priority) {
                for ($i = 0; $i < count($this->callbacks[$tag][$priority] ?? []); $i++) {
                    [$cb, $accepted] = $this->callbacks[$tag][$priority][$i];
                    $value = $cb(...array_slice([$value, ...$args], 0, $accepted));
                }
            }
        } finally {
            array_pop($this->stack);
        }
        return $value;
    }

    public function did_action(string $tag): int
    {
        return $this->action_counts[$tag] ?? 0;
    }

    public function did_filter(string $tag): int
    {
        return $this->filter_counts[$tag] ?? 0;
    }

    public function current(): string|false
    {
        return $this->stack === [] ? false : $this->stack[array_key_last($this->stack)];
    }

    public function doing(?string $tag = null): bool
    {
        return $tag === null ? $this->stack !== [] : in_array($tag, $this->stack, true);
    }

    /** Names of tags that have at least one callback (for laws that inspect what the plugin hooks). */
    public function tags(): array
    {
        return array_keys(array_filter($this->callbacks, static fn (array $p): bool => $p !== []));
    }
}
