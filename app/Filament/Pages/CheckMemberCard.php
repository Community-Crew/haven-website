<?php

namespace App\Filament\Pages;

use App\Models\AgendaItem;
use App\Models\GeneralMeeting;
use App\Services\ActivityRegistrationService;
use App\Services\GeneralMeetingService;
use App\Services\MemberCardService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Scans Haven passes at the door: the phone's camera where the browser can
 * read QR codes (BarcodeDetector), otherwise a field a handheld scanner or
 * a person can type into. The result is big enough to read at arm's length.
 */
class CheckMemberCard extends Page
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::QrCode;

    protected static string|null|UnitEnum $navigationGroup = 'Members';

    protected static ?string $navigationLabel = 'Check Haven pass';

    protected static ?string $title = 'Check Haven pass';

    protected static ?string $slug = 'check-member-card';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.check-member-card';

    public string $code = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $result = null;

    public int $checkedCount = 0;

    /**
     * With an activity picked, each scan also checks the person in there.
     */
    public ?int $activityId = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $checkIn = null;

    /**
     * With a general meeting picked, each scan checks the member in or out
     * there (for whoever may run the meeting).
     */
    public ?int $meetingId = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $meetingScan = null;

    /**
     * What the dropdown points at: '', 'activity:<id>' or 'meeting:<id>'.
     */
    public string $target = '';

    public function mount(): void
    {
        $meeting = request()->integer('meeting');

        if ($meeting && $this->meetingFor($meeting)) {
            $this->meetingId = $meeting;
            $this->target = "meeting:{$meeting}";
        }
    }

    public function updatedTarget(string $value): void
    {
        [$type, $id] = array_pad(explode(':', $value, 2), 2, null);

        $this->activityId = $type === 'activity' ? (int) $id : null;
        $this->meetingId = $type === 'meeting' ? (int) $id : null;
        $this->clear();
    }

    public function check(MemberCardService $cards, ActivityRegistrationService $registrations, GeneralMeetingService $meetings): void
    {
        if (blank($this->code)) {
            return;
        }

        $code = mb_substr($this->code, 0, 64);
        $this->result = $cards->check($code, viewer: auth()->user());
        $activity = $this->activityId ? AgendaItem::query()->where('registration_enabled', true)->find($this->activityId) : null;
        $this->checkIn = $activity ? $registrations->checkIn($activity, $code, auth()->user()) : null;
        $meeting = $this->meetingId ? $this->meetingFor($this->meetingId) : null;
        $this->meetingScan = $meeting ? $meetings->scan($meeting, $code, auth()->user()) : null;
        $this->checkedCount++;
        $this->code = '';
    }

    public function clear(): void
    {
        $this->result = null;
        $this->checkIn = null;
        $this->meetingScan = null;
    }

    private function meetingFor(int $id): ?GeneralMeeting
    {
        $meeting = GeneralMeeting::find($id);

        return $meeting && auth()->user()->can('update', $meeting) ? $meeting : null;
    }

    /**
     * General meetings from yesterday on, for whoever may run them.
     *
     * @return array<int, string>
     */
    public function meetingOptions(): array
    {
        if (! auth()->user()->can('Update:GeneralMeeting')) {
            return [];
        }

        return GeneralMeeting::query()
            ->scannable()
            ->limit(10)
            ->get()
            ->mapWithKeys(fn (GeneralMeeting $meeting) => [$meeting->id => $meeting->starts_at->format('d/m H:i').' · '.$meeting->title])
            ->all();
    }

    /**
     * Activities with sign-ups from this morning on, soonest first.
     *
     * @return array<int, string>
     */
    public function activityOptions(): array
    {
        return AgendaItem::query()
            ->where('registration_enabled', true)
            ->where('end_date', '>=', now()->subHours(6))
            ->orderBy('start_date')
            ->limit(30)
            ->get()
            ->mapWithKeys(fn (AgendaItem $item) => [$item->id => $item->startsAt()->format('d/m H:i').' · '.$item->title])
            ->all();
    }
}
