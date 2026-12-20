<?php

namespace App\Traits;

use App\Models\User;

/**
 * For the models that decide whether an NDA blocks a role (positions, who
 * holds them, signatures): any change clears what User worked out about
 * NDA-blocked roles, so the next permission check reads it fresh.
 */
trait ForgetsNdaState
{
    protected static function bootForgetsNdaState(): void
    {
        static::saved(fn () => User::forgetNdaState());
        static::deleted(fn () => User::forgetNdaState());
    }
}
