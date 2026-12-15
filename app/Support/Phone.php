<?php

namespace App\Support;

use App\Rules\RealPhoneNumber;
use Propaganistas\LaravelPhone\PhoneNumber;
use Throwable;

/**
 * Residents' phone numbers: one definition of "a real number" for every
 * place that takes one. A number without a country code is read as Dutch;
 * internationals enter theirs with one (the app has a country picker that
 * adds it). Stored as E.164.
 */
class Phone
{
    public const DEFAULT_COUNTRY = 'NL';

    /**
     * Personal numbers only - no 0800/0900, shared-cost, pagers or
     * company VoIP lines (085/088). Countries where mobile and fixed lines
     * can't be told apart (e.g. the US) still pass: PhoneNumber::isOfType()
     * adds FIXED_LINE_OR_MOBILE for these.
     */
    protected const ALLOWED_TYPES = ['mobile', 'fixed_line'];

    /**
     * Validation rule, used as `'phone' => ['required', 'string', Phone::rule()]`.
     */
    public static function rule(): RealPhoneNumber
    {
        return new RealPhoneNumber;
    }

    public static function normalize(string $number): string
    {
        return (new PhoneNumber($number, self::DEFAULT_COUNTRY))->formatE164();
    }

    public static function isReal(?string $number): bool
    {
        if (blank($number)) {
            return false;
        }

        try {
            $phone = new PhoneNumber($number, self::DEFAULT_COUNTRY);

            return $phone->isValid()
                && $phone->isOfType(self::ALLOWED_TYPES)
                && ! self::looksMadeUp((string) $phone->toLibPhoneObject()->getNationalNumber());
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Valid by the numbering plan but obviously typed to get past the form,
     * like 06 12345678 or 06 00000000: the last 7 digits are one digit
     * repeated or a straight run up or down.
     */
    protected static function looksMadeUp(string $nationalNumber): bool
    {
        $digits = array_map('intval', str_split(substr($nationalNumber, -7)));
        $steps = array_unique(array_map(fn ($a, $b) => $b - $a, array_slice($digits, 0, -1), array_slice($digits, 1)));

        return count($steps) === 1 && in_array(reset($steps), [-1, 0, 1], true);
    }
}
