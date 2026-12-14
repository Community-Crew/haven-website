<?php

namespace App\Mail;

use App\Mail\Support\RendersInlinedMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * The one mail a former resident still gets (see GuardOutgoingMail): tells
 * them when their data will be anonymized, and who to reply to if they were
 * marked as moved out by mistake. Listed in mail.breaker.bulk_mailables,
 * since a Vestide import or a bulk action legitimately sends a batch.
 */
class ResidentMovedOutMail extends Mailable
{
    use Queueable, RendersInlinedMail, SerializesModels;

    /**
     * @param  bool  $requestedByUser  they deleted their account themselves,
     *                                 rather than being marked as moved out
     */
    public function __construct(public User $user, public bool $requestedByUser = false) {}

    public function build(): self
    {
        $data = [
            'key' => $this->requestedByUser ? 'mail.account_deleted' : 'mail.resident_moved_out',
            'requestedByUser' => $this->requestedByUser,
            'user' => $this->user,
            'date' => $this->user->anonymizesAt()->locale($this->user->locale ?? 'nl')->translatedFormat('j F Y'),
        ];

        return $this->subject(__($data['key'].'.subject'))
            ->replyTo(config('mail.contact_address'))
            ->html($this->renderInlined('mail.resident-moved-out', $data))
            ->text('mail.resident-moved-out-text', $data);
    }
}
