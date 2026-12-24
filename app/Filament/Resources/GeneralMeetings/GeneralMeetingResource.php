<?php

namespace App\Filament\Resources\GeneralMeetings;

use App\Enums\AttendanceCapacity;
use App\Enums\MembershipStatus;
use App\Filament\Resources\GeneralMeetings\Pages\CreateGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\Pages\EditGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\Pages\ListGeneralMeetings;
use App\Filament\Resources\GeneralMeetings\Pages\ViewGeneralMeeting;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AdvanceVotesRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AgendaItemsRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\AttendancesRelationManager;
use App\Filament\Resources\GeneralMeetings\RelationManagers\ProxiesRelationManager;
use App\Models\GeneralMeeting;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * General meetings (ALV): attendance with times, proxies, and the minutes,
 * which members download in the app.
 */
class GeneralMeetingResource extends Resource
{
    protected static ?string $model = GeneralMeeting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::UserGroup;

    protected static string|null|UnitEnum $navigationGroup = 'Members';

    protected static ?string $navigationLabel = 'General meetings';

    protected static ?string $modelLabel = 'general meeting';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')
                ->required()
                ->maxLength(120)
                ->default(fn () => 'ALV '.now()->translatedFormat('F Y')),
            DateTimePicker::make('starts_at')
                ->label('Starts at')
                ->seconds(false)
                ->required(),
            TextInput::make('location')
                ->maxLength(120),
            TextInput::make('max_proxies_per_member')
                ->label('Most proxies per member')
                ->helperText('Two per art. 15.4 of the statutes. Empty means no limit.')
                ->default(GeneralMeeting::DEFAULT_MAX_PROXIES)
                ->integer()
                ->minValue(0)
                ->maxValue(100),
            Toggle::make('advance_voting_open')
                ->label('Voting in advance by mail')
                ->helperText('Art. 15.6: only when the board opened it in writing with the invitation. Votes count from 30 days before the meeting.')
                ->live(),
            TextInput::make('advance_voting_email')
                ->label('Mail address for votes')
                ->email()
                ->visible(fn (Get $get) => (bool) $get('advance_voting_open'))
                ->required(fn (Get $get) => (bool) $get('advance_voting_open')),
            Toggle::make('electronic_voting_open')
                ->label('Voting in the app (art. 15.5)')
                ->helperText('Members vote in the app on the items you open for it, in the room or online. Only when it\'s in the invitation with its conditions, so it\'s locked once the agenda is published.')
                ->disabled(fn (?GeneralMeeting $record) => $record?->agenda_published_at !== null)
                ->live(),
            Textarea::make('electronic_voting_conditions')
                ->label('Conditions (for the invitation)')
                ->rows(4)
                ->default(GeneralMeeting::DEFAULT_ELECTRONIC_CONDITIONS)
                ->helperText('Art. 15.5 (i): what members need to know to take part this way. Shown in the app.')
                ->visible(fn (Get $get) => (bool) $get('electronic_voting_open'))
                ->required(fn (Get $get) => (bool) $get('electronic_voting_open'))
                ->disabled(fn (?GeneralMeeting $record) => $record?->agenda_published_at !== null)
                ->columnSpanFull(),
            TextInput::make('electronic_stream_url')
                ->label('Stream to follow and speak (art. 15.5 (iii), (iv))')
                ->url()
                ->maxLength(255)
                ->helperText('For members online: the link to the video call. Shown in the app once the meeting is about to start.')
                ->visible(fn (Get $get) => (bool) $get('electronic_voting_open')),
            Select::make('appeals')
                ->label('Appeals on the agenda')
                ->helperText('Art. 6.8: these suspended members may come in to defend themselves, without a vote.')
                ->relationship(
                    'appeals',
                    'name',
                    // Only id and name: users has json columns, which Postgres
                    // can't compare for the select distinct Filament does here.
                    fn (Builder $query) => $query
                        ->select(['users.id', 'users.name'])
                        ->whereHas('memberships', fn ($memberships) => $memberships->where('status', MembershipStatus::SUSPENDED)),
                )
                ->multiple()
                ->searchable()
                ->preload()
                ->columnSpanFull(),
            FileUpload::make('minutes_path')
                ->label('Minutes')
                ->helperText('PDF. Every member can download it in the app.')
                ->disk(GeneralMeeting::DOCUMENTS_DISK)
                ->directory(GeneralMeeting::MINUTES_DIRECTORY)
                ->visibility('private')
                ->acceptedFileTypes(['application/pdf'])
                ->maxSize(20 * 1024)
                ->storeFileNamesIn('minutes_name')
                ->downloadable()
                ->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('starts_at')->label('Starts at')->dateTime('l j F Y, H:i'),
                    TextEntry::make('location')->placeholder('-'),
                    TextEntry::make('present')
                        ->label('Members in the room now')
                        ->state(fn (GeneralMeeting $record) => $record->tally()['present'])
                        ->helperText(fn (GeneralMeeting $record) => $record->tally()['voters'].' with voting rights, '.$record->tally()['others'].' others without a vote'),
                    TextEntry::make('votes')
                        ->label('Votes now')
                        ->state(fn (GeneralMeeting $record) => $record->tally()['votes'])
                        ->helperText(fn (GeneralMeeting $record) => $record->tally()['proxy_votes'].' by proxy, '.$record->tally()['advance_votes'].' in advance by mail'
                            .($record->tally()['advance_present'] ? ' ('.$record->tally()['advance_present'].' of them also here)' : '')),
                    TextEntry::make('attended')
                        ->label('Members attended at all')
                        ->state(fn (GeneralMeeting $record) => $record->attendances()->where('capacity', AttendanceCapacity::MEMBER)->distinct()->count('user_id')),
                    TextEntry::make('members')
                        ->label('Members with voting rights')
                        ->state(fn () => GeneralMeeting::votingMembersCount()),
                    TextEntry::make('max_proxies_per_member')->label('Most proxies per member')->placeholder('No limit'),
                    TextEntry::make('advance_voting_email')
                        ->label('Voting in advance')
                        ->state(fn (GeneralMeeting $record) => $record->advance_voting_open
                            ? 'By mail to '.$record->advance_voting_email.', from '.$record->advanceVotingOpensAt()->format('j M Y')
                            : 'Not opened'),
                    TextEntry::make('electronic_voting_open')
                        ->label('Voting in the app')
                        ->state(fn (GeneralMeeting $record) => $record->electronic_voting_open ? 'Open (art. 15.5)' : 'No'),
                    TextEntry::make('agenda_published_at')
                        ->label('Agenda for members')
                        ->state(fn (GeneralMeeting $record) => $record->agenda_published_at
                            ? 'In the app since '.$record->agenda_published_at->format('j M Y, H:i')
                            : 'Not published'),
                    TextEntry::make('appeals.name')->label('Appeals on the agenda')->placeholder('None')->listWithLineBreaks(),
                    TextEntry::make('minutes_name')->label('Minutes')->placeholder('Not uploaded yet'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable(),
                TextColumn::make('starts_at')->label('Date')->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('attendances_count')
                    ->label('Attended')
                    ->state(fn (GeneralMeeting $record) => $record->attendances()->where('capacity', AttendanceCapacity::MEMBER)->distinct()->count('user_id')),
                TextColumn::make('proxies_count')->label('Proxies')->counts('proxies'),
                IconColumn::make('minutes_path')->label('Minutes')->boolean(),
            ])
            ->defaultSort('starts_at', 'desc')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    /**
     * Active members matching $search, for the check-in and proxy pickers.
     *
     * @return array<int, string>
     */
    public static function memberOptions(string $search = '', bool $votingOnly = false): array
    {
        return User::query()
            ->with(['memberships' => fn ($query) => $query->where('status', MembershipStatus::ACTIVE)->whereNotNull('member_number')])
            ->whereHas('memberships', fn ($query) => $query
                ->where('status', MembershipStatus::ACTIVE)
                ->whereNotNull('member_number')
                ->when($votingOnly, fn ($query) => $query->where('has_voting_rights', true)))
            ->when($search !== '', fn ($query) => $query->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (User $user) => [$user->id => self::memberLabel($user)])
            ->all();
    }

    public static function memberLabel(User $user): string
    {
        $number = $user->relationLoaded('memberships')
            ? $user->memberships->whereNotNull('member_number')->sortByDesc('id')->first()?->member_number
            : $user->memberships()->whereNotNull('member_number')->latest('id')->value('member_number');

        return $number ? "{$user->name} (#{$number})" : $user->name;
    }

    public static function getRelations(): array
    {
        return [
            AgendaItemsRelationManager::class,
            AttendancesRelationManager::class,
            ProxiesRelationManager::class,
            AdvanceVotesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGeneralMeetings::route('/'),
            'create' => CreateGeneralMeeting::route('/create'),
            'view' => ViewGeneralMeeting::route('/{record}'),
            'edit' => EditGeneralMeeting::route('/{record}/edit'),
        ];
    }
}
