<?php

namespace App\Support;

use App\Models\RegistrationCode;
use App\Models\Sublet;

/**
 * The XXXX-XXXX code someone activates their account with - a unit's
 * registration code or a sublet code. Both share this one shape because the
 * app's activation screen only accepts it, and unique across both tables so
 * a code always means exactly one thing.
 */
class ActivationCode
{
    public static function generate(): string
    {
        do {
            // random_bytes rather than fake(): faker is require-dev only.
            $code = sprintf('%s-%s', strtoupper(bin2hex(random_bytes(2))), strtoupper(bin2hex(random_bytes(2))));
        } while (RegistrationCode::where('code', $code)->exists() || Sublet::where('code', $code)->exists());

        return $code;
    }
}
