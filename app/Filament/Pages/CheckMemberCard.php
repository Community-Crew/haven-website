<?php

namespace App\Filament\Pages;

use App\Services\MemberCardService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Scans member cards at the door: the phone's camera where the browser can
 * read QR codes (BarcodeDetector), otherwise a field a handheld scanner or
 * a person can type into. The result is big enough to read at arm's length.
 */
class CheckMemberCard extends Page
{
    use HasPageShield;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::QrCode;

    protected static string|null|UnitEnum $navigationGroup = 'Members';

    protected static ?string $navigationLabel = 'Check member card';

    protected static ?string $title = 'Check member card';

    protected static ?string $slug = 'check-member-card';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.check-member-card';

    public string $code = '';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $result = null;

    public int $checkedCount = 0;

    public function check(MemberCardService $cards): void
    {
        if (blank($this->code)) {
            return;
        }

        $this->result = $cards->check(mb_substr($this->code, 0, 64));
        $this->checkedCount++;
        $this->code = '';
    }

    public function clear(): void
    {
        $this->result = null;
    }
}
