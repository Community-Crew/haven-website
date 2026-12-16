<?php

namespace App\Mail;

use App\Mail\Support\RendersInlinedMail;
use App\Models\AgendaItemRegistration;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Moved up from an activity's waiting list into a spot.
 */
class ActivityWaitlistPromotedMail extends Mailable
{
    use Queueable, RendersInlinedMail, SerializesModels;

    public function __construct(public AgendaItemRegistration $registration) {}

    public function build(): self
    {
        $data = ['registration' => $this->registration, 'item' => $this->registration->agendaItem];

        return $this->subject(__('mail.activity_waitlist_promoted.subject', ['activity' => $data['item']->title]))
            ->html($this->renderInlined('mail.activity-waitlist-promoted', $data))
            ->text('mail.activity-waitlist-promoted-text', $data);
    }
}
