<?php
/**
 * wp-cron of the fake WordPress: scheduling is faithful, "running" is explicit (run_due_cron).
 */

declare(strict_types=1);

namespace Laws\Support\Concerns;

trait Cron
{
    private const SCHEDULES = ['hourly' => 3600, 'twicedaily' => 43200, 'daily' => 86400, 'weekly' => 604800];

    /** @param array<mixed> $args */
    private function cron_sig(array $args): string
    {
        return md5(serialize($args));
    }

    /**
     * Core drops an event when an identical one (same hook and args) is already due within ten minutes of it.
     *
     * @param array<mixed> $args
     */
    public function wp_schedule_single_event(int $timestamp, string $hook, array $args = [], bool $wp_error = false): bool|\WP_Error
    {
        $next = $this->wp_next_scheduled($hook, $args);
        if ($next !== false && abs($next - $timestamp) <= 10 * 60) {
            return $wp_error ? new \WP_Error('duplicate_event', 'A duplicate event already exists.') : false;
        }
        $this->blog->cron[$timestamp][$hook][$this->cron_sig($args)] = ['schedule' => false, 'args' => $args];
        ksort($this->blog->cron);
        return true;
    }

    /** @param array<mixed> $args */
    public function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = [], bool $wp_error = false): bool|\WP_Error
    {
        if (! isset(self::SCHEDULES[$recurrence])) {
            return $wp_error ? new \WP_Error('invalid_schedule', 'Event schedule does not exist.') : false;
        }
        $this->blog->cron[$timestamp][$hook][$this->cron_sig($args)] = ['schedule' => $recurrence, 'args' => $args, 'interval' => self::SCHEDULES[$recurrence]];
        ksort($this->blog->cron);
        return true;
    }

    /** @param array<mixed> $args */
    public function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        $sig = $this->cron_sig($args);
        foreach ($this->blog->cron as $ts => $hooks) {
            if (isset($hooks[$hook][$sig])) {
                return $ts;
            }
        }
        return false;
    }

    /** @param array<mixed> $args */
    public function wp_unschedule_event(int $timestamp, string $hook, array $args = []): bool
    {
        $sig = $this->cron_sig($args);
        if (! isset($this->blog->cron[$timestamp][$hook][$sig])) {
            return false;
        }
        unset($this->blog->cron[$timestamp][$hook][$sig]);
        if ($this->blog->cron[$timestamp][$hook] === []) {
            unset($this->blog->cron[$timestamp][$hook]);
        }
        if ($this->blog->cron[$timestamp] === []) {
            unset($this->blog->cron[$timestamp]);
        }
        return true;
    }

    /** @param array<mixed> $args */
    public function wp_clear_scheduled_hook(string $hook, array $args = []): int
    {
        $count = 0;
        $sig = $this->cron_sig($args);
        foreach (array_keys($this->blog->cron) as $ts) {
            if (isset($this->blog->cron[$ts][$hook][$sig])) {
                $this->wp_unschedule_event($ts, $hook, $args);
                $count++;
            }
        }
        return $count;
    }

    public function wp_unschedule_hook(string $hook): int
    {
        $count = 0;
        foreach (array_keys($this->blog->cron) as $ts) {
            if (isset($this->blog->cron[$ts][$hook])) {
                $count += count($this->blog->cron[$ts][$hook]);
                unset($this->blog->cron[$ts][$hook]);
                if ($this->blog->cron[$ts] === []) {
                    unset($this->blog->cron[$ts]);
                }
            }
        }
        return $count;
    }

    /** @param array<mixed> $args */
    public function wp_get_scheduled_event(string $hook, array $args = [], ?int $timestamp = null): object|false
    {
        $ts = $timestamp ?? $this->wp_next_scheduled($hook, $args);
        $event = $ts === false ? null : ($this->blog->cron[$ts][$hook][$this->cron_sig($args)] ?? null);
        if ($event === null) {
            return false;
        }
        $object = (object) ['hook' => $hook, 'timestamp' => $ts, 'schedule' => $event['schedule'], 'args' => $event['args']];
        if (isset($event['interval'])) {
            $object->interval = $event['interval'];
        }
        return $object;
    }

    /** @return list<array{timestamp: int, hook: string, args: array<mixed>, schedule: string|false}> every pending event of the current site, soonest first */
    public function cron_events(): array
    {
        $out = [];
        foreach ($this->blog->cron as $ts => $hooks) {
            foreach ($hooks as $hook => $sigs) {
                foreach ($sigs as $event) {
                    $out[] = ['timestamp' => $ts, 'hook' => $hook, 'args' => $event['args'], 'schedule' => $event['schedule']];
                }
            }
        }
        return $out;
    }

    /**
     * Run what wp-cron.php would run at the fake clock: every event due now, once, in order.
     * Events that handlers schedule meanwhile wait for the next call, as in a real cron run.
     *
     * @return int events run
     */
    public function run_due_events(): int
    {
        $due = array_filter($this->cron_events(), fn (array $e): bool => $e['timestamp'] <= $this->now);
        foreach ($due as $e) {
            $this->wp_unschedule_event($e['timestamp'], $e['hook'], $e['args']);
            if ($e['schedule'] !== false) {
                $this->wp_schedule_event($this->now + self::SCHEDULES[$e['schedule']], $e['schedule'], $e['hook'], $e['args']);
            }
            $this->hooks->run_action($e['hook'], $e['args']);
        }
        return count($due);
    }
}
