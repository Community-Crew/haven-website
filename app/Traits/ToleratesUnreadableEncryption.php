<?php

namespace App\Traits;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Log;

/**
 * An encrypted attribute that can't be decrypted (written around the cast,
 * or with another APP_KEY) reads as null instead of throwing, so one bad
 * value doesn't take down every page that shows the model. It's still
 * reported, once per value per request, so it gets noticed and fixed.
 *
 * Laravel funnels every encrypted cast through fromEncryptedString() -
 * reading, and comparing old and new values on save - so this is the one
 * place to catch it.
 */
trait ToleratesUnreadableEncryption
{
    /** @var array<string, true> */
    protected static array $reportedUnreadable = [];

    public function fromEncryptedString($value)
    {
        try {
            return parent::fromEncryptedString($value);
        } catch (DecryptException $e) {
            $key = static::class.':'.$this->getKey().':'.md5((string) $value);

            if (! isset(static::$reportedUnreadable[$key])) {
                static::$reportedUnreadable[$key] = true;
                Log::error('Encrypted attribute could not be decrypted', ['model' => static::class, 'id' => $this->getKey()]);
                report($e);
            }

            return null;
        }
    }

    /**
     * Whether this stored attribute is there but can't be decrypted - for
     * telling "empty" apart from "broken" in the admin.
     */
    public function hasUnreadable(string $attribute): bool
    {
        $raw = $this->getRawOriginal($attribute);

        if ($raw === null || $raw === '') {
            return false;
        }

        try {
            static::currentEncrypter()->decrypt($raw, false);

            return false;
        } catch (DecryptException) {
            return true;
        }
    }
}
