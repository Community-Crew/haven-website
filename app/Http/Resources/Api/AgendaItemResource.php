<?php

namespace App\Http\Resources\Api;

use App\Filament\Support\MediaFileAttachmentProvider;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AgendaItemResource extends JsonResource
{
    /**
     * Transform the nested agenda item details into an optimized array.
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => RichContentRenderer::make($this->description)
                ->fileAttachmentProvider(new MediaFileAttachmentProvider)
                ->toHtml(),
            'short_description' => $this->short_description,
            'image_url' => $this->image_url,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'agenda_id' => $this->agenda_id,
            /**
             * Who organises it, like a commission or café Meteor.
             *
             * @var array{id: int, name: string, slug: string}|null
             */
            'organisation' => $this->whenLoaded('organisation', fn () => $this->organisation ? [
                'id' => $this->organisation->id,
                'name' => $this->organisation->name,
                'slug' => $this->organisation->slug,
            ] : null),
            /**
             * Null when people don't sign up for this one. Counts only, no
             * names; whether *you* are signed up is at
             * GET /agenda-items/{id}/registration.
             */
            'registration' => $this->registration_enabled ? [
                'audience' => $this->registration_audience,
                /** Null: no limit. */
                'capacity' => $this->capacity,
                'registered_count' => $registered = $this->registered_count ?? $this->registrations()->registered()->count(),
                /** Null: no limit. */
                'spots_left' => $this->capacity === null ? null : max(0, $this->capacity - $registered),
                'waitlist_count' => $this->waitlist_count ?? $this->registrations()->waitlisted()->count(),
                'deadline' => $this->registration_deadline,
                'is_open' => $this->isRegistrationOpen(),
                /**
                 * Asked on signing up. type: short, long, choice (pick one
                 * of options) or boolean (a tick box; required means it
                 * must be ticked).
                 */
                'questions' => $this->questions(),
            ] : null,
        ];
    }
}
