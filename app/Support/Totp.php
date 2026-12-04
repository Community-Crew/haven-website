<?php

namespace App\Support;

/**
 * RFC 6238 time-based one-time codes (HMAC-SHA1), the same algorithm Google
 * Wallet uses for rotating barcodes ("TOTP_SHA1"), so a code from the app and
 * one from a wallet pass are checked the same way.
 */
class Totp
{
    public static function generateSecret(): string
    {
        return random_bytes(20);
    }

    public static function code(string $secret, int $timestamp, int $period, int $digits): string
    {
        $counter = intdiv($timestamp, $period);
        $hash = hash_hmac('sha1', pack('J', $counter), $secret, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Whether $code was valid at any step within $window steps of $now -
     * phones and scanners are never exactly in sync.
     */
    public static function verify(string $secret, string $code, int $now, int $period, int $digits, int $window = 1): bool
    {
        for ($step = -$window; $step <= $window; $step++) {
            if (hash_equals(self::code($secret, $now + $step * $period, $period, $digits), $code)) {
                return true;
            }
        }

        return false;
    }
}
