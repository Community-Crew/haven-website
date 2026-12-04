<?php

namespace App\Services;

use App\Enums\MembershipStatus;
use App\Models\Membership;
use App\Support\Totp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The digital member card. Its QR code is "HAVEN1:<member number>:<code>",
 * where the code is a TOTP from a secret per membership. The app computes it
 * on the phone (so the card works offline), and a Google Wallet pass carries
 * the same secret as a rotating barcode. A screenshot stops working within a
 * minute or two.
 *
 * Checking always looks up the live membership, so a card stops working the
 * moment a membership ends or is suspended.
 */
class MemberCardService
{
    public const PREFIX = 'HAVEN1';

    public const PERIOD = 30;

    public const DIGITS = 8;

    /**
     * Steps either side of now that still count: a phone's clock is rarely
     * exact, and a wallet pass may refresh late.
     */
    public const WINDOW = 2;

    public function hasCard(?Membership $membership): bool
    {
        return $membership?->status === MembershipStatus::ACTIVE && $membership->member_number !== null;
    }

    /**
     * The secret, created on first use. Raw bytes.
     */
    public function secretFor(Membership $membership): string
    {
        if ($membership->card_secret === null) {
            $membership->forceFill(['card_secret' => base64_encode(Totp::generateSecret())])->save();
        }

        return base64_decode($membership->card_secret);
    }

    /**
     * Issues a new secret, so codes from the old one (a lost phone, a shared
     * wallet pass) stop working.
     */
    public function resetSecret(Membership $membership): void
    {
        $membership->forceFill(['card_secret' => base64_encode(Totp::generateSecret())])->save();
    }

    public function payload(Membership $membership, ?int $timestamp = null): string
    {
        $code = Totp::code($this->secretFor($membership), $timestamp ?? time(), self::PERIOD, self::DIGITS);

        return self::PREFIX.":{$membership->member_number}:{$code}";
    }

    /**
     * What the app needs to show the card and compute codes itself.
     *
     * @return array<string, mixed>
     */
    public function card(Membership $membership): array
    {
        return [
            'member_number' => $membership->member_number,
            'name' => $membership->user->name,
            'member_type' => $membership->memberType?->name,
            'has_voting_rights' => (bool) $membership->has_voting_rights,
            'is_beneficiary' => (bool) $membership->memberType?->is_beneficiary,
            'is_honorary' => (bool) $membership->memberType?->is_honorary,
            'member_since' => $membership->joined_at?->toDateString(),
            'code' => [
                'algorithm' => 'TOTP_SHA1',
                'secret' => bin2hex($this->secretFor($membership)),
                'period' => self::PERIOD,
                'digits' => self::DIGITS,
                'pattern' => self::PREFIX.':'.$membership->member_number.':{totp}',
            ],
        ];
    }

    /**
     * @return array{result: 'valid'|'invalid'|'expired'|'inactive', message: string, repeat: bool, member: array<string, mixed>|null}
     */
    public function check(string $scanned, ?int $now = null): array
    {
        $now ??= time();

        if (! preg_match('/^'.self::PREFIX.':(\d{1,9}):(\d{'.self::DIGITS.'})$/', trim($scanned), $matches)) {
            return $this->result('invalid', 'This is not a Haven member card.');
        }

        [, $number, $code] = $matches;
        $membership = Membership::query()->with(['user', 'memberType'])->where('member_number', (int) $number)->first();

        if (! $membership || $membership->card_secret === null) {
            return $this->result('invalid', 'Unknown member number.');
        }

        if (! Totp::verify($this->secretFor($membership), $code, $now, self::PERIOD, self::DIGITS, self::WINDOW)) {
            return $this->result('expired', 'This code has expired. Ask them to show the card live, not a screenshot.', $membership);
        }

        if ($membership->status !== MembershipStatus::ACTIVE) {
            return $this->result('inactive', "This membership is {$membership->status->getLabel()}.", $membership);
        }

        // The same code twice within its lifetime: fine at two doors, odd at one.
        $repeat = ! Cache::add("member-card-scan:{$number}:{$code}", true, self::PERIOD * (2 * self::WINDOW + 1));

        return $this->result('valid', 'Valid member card.', $membership, $repeat);
    }

    /**
     * Gives a membership becoming active its member number. Numbers are never
     * reused, also not after the membership ends.
     */
    public function assignNumber(Membership $membership): void
    {
        if ($membership->member_number !== null || $membership->status !== MembershipStatus::ACTIVE) {
            return;
        }

        // One statement, so two approvals at once can't both read the same
        // maximum without one of them hitting the unique index - then retry.
        retry(3, fn () => DB::update(
            'update memberships set member_number = (select coalesce(max(member_number), 0) + 1 from memberships) where id = ? and member_number is null',
            [$membership->getKey()],
        ), 50, fn ($e) => $e instanceof UniqueConstraintViolationException);

        $membership->member_number = Membership::query()->whereKey($membership->getKey())->value('member_number');
        $membership->syncOriginalAttribute('member_number');
    }

    /**
     * @return array{result: string, message: string, repeat: bool, member: array<string, mixed>|null}
     */
    private function result(string $result, string $message, ?Membership $membership = null, bool $repeat = false): array
    {
        return [
            'result' => $result,
            'message' => $message,
            'repeat' => $repeat,
            'member' => $membership ? [
                'member_number' => $membership->member_number,
                'name' => $membership->user->name,
                'member_type' => $membership->memberType?->name,
                'has_voting_rights' => (bool) $membership->has_voting_rights,
                'status' => $membership->status->value,
            ] : null,
        ];
    }
}
