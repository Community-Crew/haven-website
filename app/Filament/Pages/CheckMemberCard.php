<?php

namespace App\Filament\Pages;

use App\Models\AgendaItem;
use App\Services\ActivityRegistrationService;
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

    public function check(MemberCardService $cards, ActivityRegistrationService $registrations): void
    {
        if (blank($this->code)) {
            return;
        }

        $code = mb_substr($this->code, 0, 64);
        $this->result = $cards->check($code);
        $activity = $this->activityId ? AgendaItem::query()->where('registration_enabled', true)->find($this->activityId) : null;
        $this->checkIn = $activity ? $registrations->checkIn($activity, $code) : null;
        $this->checkedCount++;
        $this->code = '';
    }

    public function clear(): void
    {
        $this->result = null;
        $this->checkIn = null;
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
