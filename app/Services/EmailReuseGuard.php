<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Counts how often one email address is submitted and locks it after repeated
 * attempts. Alerts are claimed once per window so the real inbox is not spammed.
 */
class EmailReuseGuard
{
    public const ALERT_AFTER = 3;

    public const LOCK_AFTER = 8;

    public const WINDOW_MINUTES = 30;

    public const LOCK_MINUTES = 30;

    public function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * @return array{count: int, locked: bool, warn: bool}
     */
    public function record(string $email): array
    {
        $email = $this->normalize($email);
        $state = $this->state($email);

        if ($this->isLocked($state)) {
            return [
                'count' => (int) $state['count'],
                'locked' => true,
                'warn' => true,
            ];
        }

        $state['count'] = (int) $state['count'] + 1;
        $locked = $state['count'] >= self::LOCK_AFTER;
        if ($locked) {
            $state['locked_until'] = now()->addMinutes(self::LOCK_MINUTES)->timestamp;
        }

        $this->put($email, $state);

        return [
            'count' => $state['count'],
            'locked' => $locked,
            'warn' => $state['count'] >= self::ALERT_AFTER,
        ];
    }

    public function claim(string $email, string $flag): bool
    {
        $flag = match ($flag) {
            'owner', 'owner_alerted' => 'owner_alerted',
            'admin', 'admin_alerted' => 'admin_alerted',
            default => null,
        };
        if ($flag === null) {
            return false;
        }

        $email = $this->normalize($email);
        $state = $this->state($email);
        if (! empty($state[$flag])) {
            return false;
        }

        $state[$flag] = true;
        $this->put($email, $state);

        return true;
    }

    public function canSendConfirmation(string $email): bool
    {
        $key = 'email-confirm-sent:'.hash('sha256', $this->normalize($email));
        if (Cache::has($key)) {
            return false;
        }

        Cache::put($key, true, now()->addMinutes(2));

        return true;
    }

    public function clear(string $email): void
    {
        Cache::forget($this->key($this->normalize($email)));
    }

    /**
     * @return array{count: int, locked_until: ?int, owner_alerted: bool, admin_alerted: bool}
     */
    protected function state(string $email): array
    {
        $state = Cache::get($this->key($email), []);

        return [
            'count' => (int) ($state['count'] ?? 0),
            'locked_until' => isset($state['locked_until']) ? (int) $state['locked_until'] : null,
            'owner_alerted' => (bool) ($state['owner_alerted'] ?? false),
            'admin_alerted' => (bool) ($state['admin_alerted'] ?? false),
        ];
    }

    /**
     * @param  array{count: int, locked_until: ?int, owner_alerted: bool, admin_alerted: bool}  $state
     */
    protected function isLocked(array $state): bool
    {
        return is_int($state['locked_until']) && $state['locked_until'] > now()->timestamp;
    }

    /**
     * @param  array{count: int, locked_until: ?int, owner_alerted: bool, admin_alerted: bool}  $state
     */
    protected function put(string $email, array $state): void
    {
        Cache::put($this->key($email), $state, now()->addMinutes(self::WINDOW_MINUTES));
    }

    protected function key(string $email): string
    {
        return 'email-reuse:'.hash('sha256', $email);
    }
}
