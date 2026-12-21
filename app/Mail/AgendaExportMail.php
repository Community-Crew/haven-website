<?php

namespace App\Mail;

use App\Mail\Support\RendersInlinedMail;
use App\Models\AgendaExportRun;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;

/**
 * An agenda export for the people who print and post it: the poster and
 * the image attached, the WhatsApp text in the body. Goes to the export's
 * own few addresses, not to residents.
 */
class AgendaExportMail extends Mailable
{
    use RendersInlinedMail;

    public function __construct(public AgendaExportRun $run, public string $period) {}

    public function build(): self
    {
        $data = ['run' => $this->run, 'period' => $this->period];

        return $this->subject(__('agenda_export.mail.subject', ['name' => $this->run->export->name, 'period' => $this->period]))
            ->html($this->renderInlined('mail.agenda-export', $data))
            ->text('mail.agenda-export-text', $data);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        $stem = $this->run->fileStem();

        return array_values(array_filter([
            $this->run->pdf_path ? Attachment::fromStorageDisk(AgendaExportRun::DISK, $this->run->pdf_path)->as("{$stem}.pdf")->withMime('application/pdf') : null,
            $this->run->image_path ? Attachment::fromStorageDisk(AgendaExportRun::DISK, $this->run->image_path)->as("{$stem}.png")->withMime('image/png') : null,
        ]));
    }
}
