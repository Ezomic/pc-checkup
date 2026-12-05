<?php

declare(strict_types=1);

namespace App\Services\Scans;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Six digits are guessable, so wrong guesses are counted per address and for everyone. Only
 * failures count: a good redemption never moves either counter. The address limit is checked
 * before the code is, but the global one only ever answers a wrong guess, so a flood of junk
 * from many addresses cannot lock everyone else's right code out.
 */
final class ScanCodeThrottle
{
    public const ADDRESS_FAILURES = 5;

    public const ADDRESS_WINDOW_SECONDS = 600;

    public const GLOBAL_FAILURES = 30;

    public const GLOBAL_WINDOW_SECONDS = 1800;

    private const GLOBAL_KEY = 'scan-code:failures';

    /**
     * Seconds until this address may try a code again, or 0 when it may now.
     */
    public function retryAfter(string $ip): int
    {
        return $this->remaining($this->addressKey($ip), self::ADDRESS_FAILURES);
    }

    /**
     * Counts the wrong guess and returns how long a wrong guesser should back off, which is
     * 0 until wrong guesses from everyone together pass the global limit.
     */
    public function recordFailure(string $ip): int
    {
        $wait = $this->remaining(self::GLOBAL_KEY, self::GLOBAL_FAILURES);

        RateLimiter::hit($this->addressKey($ip), self::ADDRESS_WINDOW_SECONDS);
        RateLimiter::hit(self::GLOBAL_KEY, self::GLOBAL_WINDOW_SECONDS);

        return $wait;
    }

    private function remaining(string $key, int $max): int
    {
        return RateLimiter::tooManyAttempts($key, $max) ? RateLimiter::availableIn($key) : 0;
    }

    /**
     * One IPv6 subscriber usually holds a whole /64, so the address count covers the /64.
     */
    private function addressKey(string $ip): string
    {
        return 'scan-code:failures:'.($this->ipv6Network($ip) ?? $ip);
    }

    private function ipv6Network(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);

        // An IPv4-mapped address is one IPv4 client, and its /64 would hold every IPv4 client.
        if ($packed === false || str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return null;
        }

        $network = inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8));

        return $network === false ? null : $network.'/64';
    }
}
