<?php

namespace App\Filament\Resources\GeneralMeetings\RelationManagers;

use App\Enums\AttendanceCapacity;
use App\Filament\Resources\GeneralMeetings\GeneralMeetingResource;
use App\Models\GeneralMeetingAttendance;
use App\Models\User;
use App\Services\GeneralMeetingService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Who was there, from when to when: one row per stretch in the room. Mostly
 * filled by scanning passes; here the board checks someone in without a
 * phone, adds people with access who aren't members, checks them out, or
 * corrects a time.
 */
class AttendancesRelationManager extends RelationManager
{
    protected static string $relationship = 'attendances';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Attendance');
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->defaultSort('arrived_at')
            ->poll('10s')
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->state(fn (GeneralMeetingAttendance $record) => $record->displayName())
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (GeneralMeetingAttendance $record) => $record->member_number ? '#'.$record->member_number : null)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($query) => $query
                        ->where('guest_name', 'ilike', "%{$search}%")
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'ilike', "%{$search}%")))),
                TextColumn::make('capacity')
                    ->label(__('As'))
                    ->badge()
                    ->color(fn (AttendanceCapacity $state) => match ($state) {
                        AttendanceCapacity::MEMBER => 'success',
                        AttendanceCapacity::APPEAL => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('is_remote')
                    ->label(__('Where'))
                    ->badge()
                    ->color(fn (GeneralMeetingAttendance $record) => $record->is_remote ? 'info' : 'gray')
                    ->icon(fn (GeneralMeetingAttendance $record) => $record->is_remote ? Heroicon::Signal : null)
                    ->state(fn (GeneralMeetingAttendance $record) => $record->is_remote ? __('Online') : __('In the room'))
                    ->tooltip(fn (GeneralMeetingAttendance $record) => $record->is_remote ? __('Took part online in the app (art. 15.5)') : null),
                IconColumn::make('has_voting_rights')
                    ->label(__('Can vote'))
                    ->boolean()
                    ->falseIcon(Heroicon::Minus)
                    ->falseColor('gray'),
                TextColumn::make('arrived_at')
                    ->label(__('Time'))
                    ->state(fn (GeneralMeetingAttendance $record) => $record->arrived_at->format('H:i').' – '.($record->left_at?->format('H:i') ?? __('still here')))
                    ->description(fn (GeneralMeetingAttendance $record) => self::duration($record))
                    ->color(fn (GeneralMeetingAttendance $record) => $record->left_at ? 'gray' : null),
            ])
            ->filters([
                SelectFilter::make('capacity')->label(__('As'))->options(AttendanceCapacity::class),
                TernaryFilter::make('present')
                    ->label(__('In the room'))
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('left_at'),
                        false: fn (Builder $query) => $query->whereNotNull('left_at'),
                    ),
            ])
            ->headerActions([
                Action::make('checkIn')
                    ->label(__('Check in member'))
                    ->icon(Heroicon::UserPlus)
                    ->modalDescription(__('For a member without their phone. Suspended members whose appeal is on the agenda can be checked in too, without a vote.'))
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->schema([
                        Select::make('user_id')
                            ->label(__('Member'))
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => $this->memberAndAppealOptions($search))
                            ->getOptionLabelUsing(fn ($value) => ($user = User::find($value)) ? GeneralMeetingResource::memberLabel($user) : null)
                            ->required(),
                    ])
                    ->action(fn (array $data) => app(GeneralMeetingService::class)->arriveManually(
                        $this->getOwnerRecord(),
                        User::findOrFail($data['user_id']),
                        auth()->user(),
                    )),
                Action::make('addOther')
                    ->label(__('Add non-member'))
                    ->icon(Heroicon::UserPlus)
                    ->color('gray')
                    ->modalDescription(__('Others with access (art. 15.1) or a guest the board admits (art. 15.2). They never vote. Pick their account if they have one, or just fill in a name.'))
                    ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                    ->schema([
                        Select::make('capacity')
                            ->label(__('As'))
                            ->options(AttendanceCapacity::nonMemberOptions())
                            ->required(),
                        Select::make('user_id')
                            ->label(__('Account'))
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => User::query()
                                ->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                                ->orderBy('name')
                                ->limit(50)
                                ->pluck('name', 'id')
                                ->all())
                            ->getOptionLabelUsing(fn ($value) => User::find($value)?->name)
                            ->requiredWithout('guest_name'),
                        TextInput::make('guest_name')
                            ->label(__('Or name'))
                            ->maxLength(120)
                            ->requiredWithout('user_id'),
                    ])
                    ->action(fn (array $data) => app(GeneralMeetingService::class)->arriveOther(
                        $this->getOwnerRecord(),
                        AttendanceCapacity::from($data['capacity']),
                        filled($data['user_id'] ?? null) ? User::findOrFail($data['user_id']) : null,
                        $data['guest_name'] ?? null,
                        auth()->user(),
                    )),
                Action::make('export')
                    ->label(__('Export CSV'))
                    ->icon(Heroicon::ArrowDownTray)
                    ->color('gray')
                    ->action(fn () => $this->exportCsv()),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('leave')
                        ->label(__('Check out'))
                        ->icon(Heroicon::ArrowRightStartOnRectangle)
                        ->color('gray')
                        ->visible(fn (GeneralMeetingAttendance $record) => $record->left_at === null)
                        ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                        ->action(fn (GeneralMeetingAttendance $record) => $record->update(['left_at' => now()])),
                    EditAction::make()
                        ->label(__('Correct times'))
                        ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord()))
                        ->schema([
                            DateTimePicker::make('arrived_at')->label(__('Arrived'))->seconds(false)->required(),
                            DateTimePicker::make('left_at')->label(__('Left'))->seconds(false)->after('arrived_at'),
                        ]),
                    DeleteAction::make()
                        ->authorize(fn () => auth()->user()->can('update', $this->getOwnerRecord())),
                ]),
            ]);
    }

    /**
     * @return array<int, string>
     */
    private function memberAndAppealOptions(string $search): array
    {
        $appeals = $this->getOwnerRecord()->appeals()
            ->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')
            ->get()
            ->mapWithKeys(fn (User $user) => [$user->id => GeneralMeetingResource::memberLabel($user).' - appeal']);

        return $appeals->union(GeneralMeetingResource::memberOptions($search))->all();
    }

    private static function duration(GeneralMeetingAttendance $record): string
    {
        $minutes = (int) $record->arrived_at->diffInMinutes($record->left_at ?? now());

        return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Every stretch with its times, for the minutes' attendance list.
     */
    private function exportCsv(): StreamedResponse
    {
        $meeting = $this->getOwnerRecord();
        $rows = $meeting->attendances()->with('user')->orderBy('arrived_at')->get();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [__('Name'), __('As'), __('Member number'), __('Voting rights'), __('Arrived'), __('Left')]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row->displayName(),
                    $row->capacity->getLabel(),
                    $row->member_number,
                    $row->has_voting_rights ? 'yes' : 'no',
                    $row->arrived_at->format('Y-m-d H:i'),
                    $row->left_at?->format('Y-m-d H:i'),
                ]);
            }

            fclose($out);
        }, Str::slug($meeting->title).'-attendance.csv', ['Content-Type' => 'text/csv']);
    }
}
