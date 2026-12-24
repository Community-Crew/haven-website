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
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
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

    public static function getNavigationLabel(): string
    {
        return __('General meetings');
    }

    public static function getModelLabel(): string
    {
        return __('general meeting');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general meetings');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->label(__('Title'))
                ->required()
                ->maxLength(120)
                ->default(fn () => 'ALV '.now()->translatedFormat('F Y')),
            DateTimePicker::make('starts_at')
                ->label(__('Starts at'))
                ->seconds(false)
                ->required(),
            TextInput::make('location')->label(__('Location'))
                ->maxLength(120),
            TextInput::make('max_proxies_per_member')
                ->label(__('Most proxies per member'))
                ->helperText(__('Two per art. 15.4 of the statutes. Empty means no limit.'))
                ->default(GeneralMeeting::DEFAULT_MAX_PROXIES)
                ->integer()
                ->minValue(0)
                ->maxValue(100),
            Toggle::make('advance_voting_open')
                ->label(__('Voting in advance by mail'))
                ->helperText(__('Art. 15.6: only when the board opened it in writing with the invitation. Votes count from 30 days before the meeting.'))
                ->live(),
            TextInput::make('advance_voting_email')
                ->label(__('Mail address for votes'))
                ->email()
                ->visible(fn (Get $get) => (bool) $get('advance_voting_open'))
                ->required(fn (Get $get) => (bool) $get('advance_voting_open')),
            Toggle::make('electronic_voting_open')
                ->label(__('Voting in the app (art. 15.5)'))
                ->helperText(__('Members in the room vote in the app on the items you open for it. Only when it\'s in the invitation with its conditions, so it\'s locked once the agenda is published.'))
                ->disabled(fn (?GeneralMeeting $record) => $record?->agenda_published_at !== null)
                ->live(),
            Textarea::make('electronic_voting_conditions')
                ->label(__('Conditions (for the invitation)'))
                ->rows(4)
                ->default(GeneralMeeting::DEFAULT_ELECTRONIC_CONDITIONS)
                ->helperText(__('Art. 15.5 (i): what members need to know to take part this way. Shown in the app.'))
                ->visible(fn (Get $get) => (bool) $get('electronic_voting_open'))
                ->required(fn (Get $get) => (bool) $get('electronic_voting_open'))
                ->disabled(fn (?GeneralMeeting $record) => $record?->agenda_published_at !== null)
                ->columnSpanFull(),
            Toggle::make('remote_attendance_open')
                ->label(__('Taking part online too (art. 15.5)'))
                ->helperText(__('Members can follow the meeting on a video link, speak there and vote in the app from home - say when not everyone can be in one room. Also only when it\'s in the invitation, so locked once the agenda is published.'))
                ->visible(fn (Get $get) => (bool) $get('electronic_voting_open'))
                ->disabled(fn (?GeneralMeeting $record) => $record?->agenda_published_at !== null)
                ->afterStateUpdated(function (bool $state, Get $get, Set $set) {
                    $conditions = (string) $get('electronic_voting_conditions');

                    if ($state && ! str_contains($conditions, GeneralMeeting::DEFAULT_REMOTE_CONDITIONS)) {
                        $set('electronic_voting_conditions', trim($conditions."\n\n".GeneralMeeting::DEFAULT_REMOTE_CONDITIONS));
                    } elseif (! $state) {
                        $set('electronic_voting_conditions', trim(str_replace(GeneralMeeting::DEFAULT_REMOTE_CONDITIONS, '', $conditions)));
                    }
                })
                ->live(),
            TextInput::make('electronic_stream_url')
                ->label(__('Stream to follow and speak (art. 15.5 (iii), (iv))'))
                ->url()
                ->maxLength(255)
                ->helperText(__('For members online: the link to the video call. Shown in the app once the meeting is about to start.'))
                ->visible(fn (Get $get) => $get('electronic_voting_open') && $get('remote_attendance_open'))
                ->required(fn (Get $get) => $get('electronic_voting_open') && $get('remote_attendance_open')),
            Select::make('appeals')
                ->label(__('Appeals on the agenda'))
                ->helperText(__('Art. 6.8: these suspended members may come in to defend themselves, without a vote.'))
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
                ->label(__('Minutes'))
                ->helperText(__('PDF. Every member can download it in the app.'))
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
        $big = fn (TextEntry $entry) => $entry->size(TextSize::Large)->weight(FontWeight::Bold);

        return $schema->components([
            // Right now: what the chair asks for during the meeting.
            Section::make(__('Now'))
                ->icon(Heroicon::Signal)
                ->columns(['default' => 2, 'lg' => 4])
                ->columnSpanFull()
                ->schema([
                    $big(TextEntry::make('present')
                        ->label(__('Members in the room now'))
                        ->state(fn (GeneralMeeting $record) => $record->tally()['present'])
                        ->helperText(fn (GeneralMeeting $record) => __(':voters with a vote, :others without', ['voters' => $record->tally()['voters'], 'others' => $record->tally()['others']]))),
                    $big(TextEntry::make('votes')
                        ->label(__('Votes now'))
                        ->state(fn (GeneralMeeting $record) => $record->tally()['votes'])
                        ->helperText(fn (GeneralMeeting $record) => __(':proxies by proxy, :mail in advance by mail', ['proxies' => $record->tally()['proxy_votes'], 'mail' => $record->tally()['advance_votes']])
                            .($record->tally()['advance_present'] ? ' '.__('(:count of them also here)', ['count' => $record->tally()['advance_present']]) : ''))),
                    $big(TextEntry::make('quorum')
                        ->label(__('Present or represented'))
                        ->state(fn (GeneralMeeting $record) => ($record->tally()['present'] + $record->tally()['proxy_votes']).' / '.GeneralMeeting::votingMembersCount())
                        ->color(fn (GeneralMeeting $record) => ($record->tally()['present'] + $record->tally()['proxy_votes']) * 3 >= GeneralMeeting::votingMembersCount() * 2 ? 'success' : null)
                        ->helperText(fn () => __('A statute change needs :count (2/3, art. 19.3)', ['count' => (int) ceil(GeneralMeeting::votingMembersCount() * 2 / 3)]))),
                    $big(TextEntry::make('attended')
                        ->label(__('Members attended at all'))
                        ->state(fn (GeneralMeeting $record) => $record->attendances()->where('capacity', AttendanceCapacity::MEMBER)->distinct()->count('user_id'))),
                ]),
            Grid::make(['default' => 1, 'lg' => 2])
                ->columnSpanFull()
                ->schema([
                    Section::make(__('Meeting'))
                        ->icon(Heroicon::CalendarDays)
                        ->columns(2)
                        ->schema([
                            TextEntry::make('starts_at')->label(__('Starts at'))->dateTime('l j F Y, H:i')->columnSpanFull(),
                            TextEntry::make('location')->label(__('Location'))->placeholder('-'),
                            TextEntry::make('agenda_published_at')
                                ->label(__('Agenda for members'))
                                ->badge()
                                ->color(fn (GeneralMeeting $record) => $record->agenda_published_at ? 'success' : 'gray')
                                ->state(fn (GeneralMeeting $record) => $record->agenda_published_at
                                    ? __('In the app since :date', ['date' => $record->agenda_published_at->translatedFormat('j M Y')])
                                    : __('Not published')),
                            TextEntry::make('minutes_name')->label(__('Minutes'))->placeholder(__('Not uploaded yet')),
                            TextEntry::make('appeals.name')->label(__('Appeals on the agenda'))->placeholder(__('None'))->listWithLineBreaks(),
                        ]),
                    Section::make(__('Voting'))
                        ->icon(Heroicon::HandRaised)
                        ->columns(2)
                        ->schema([
                            TextEntry::make('electronic_voting_open')
                                ->label(__('Voting in the app'))
                                ->badge()
                                ->color(fn (GeneralMeeting $record) => $record->electronic_voting_open ? 'info' : 'gray')
                                ->state(fn (GeneralMeeting $record) => match (true) {
                                    ! $record->electronic_voting_open => __('No'),
                                    $record->remote_attendance_open => __('In the room and online'),
                                    default => __('In the room'),
                                }),
                            TextEntry::make('advance_voting_email')
                                ->label(__('Voting in advance'))
                                ->badge(fn (GeneralMeeting $record) => ! $record->advance_voting_open)
                                ->color('gray')
                                ->state(fn (GeneralMeeting $record) => $record->advance_voting_open
                                    ? __('By mail to :email, from :date', ['email' => $record->advance_voting_email, 'date' => $record->advanceVotingOpensAt()->translatedFormat('j M Y')])
                                    : __('Not opened')),
                            TextEntry::make('max_proxies_per_member')->label(__('Most proxies per member'))->placeholder(__('No limit')),
                            TextEntry::make('members')
                                ->label(__('Members with voting rights'))
                                ->state(fn () => GeneralMeeting::votingMembersCount()),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->label(__('Title'))->searchable(),
                TextColumn::make('starts_at')->label(__('Date'))->dateTime('j M Y, H:i')->sortable(),
                TextColumn::make('attendances_count')
                    ->label(__('Attended'))
                    ->state(fn (GeneralMeeting $record) => $record->attendances()->where('capacity', AttendanceCapacity::MEMBER)->distinct()->count('user_id')),
                TextColumn::make('proxies_count')->label(__('Proxies'))->counts('proxies'),
                IconColumn::make('minutes_path')->label(__('Minutes'))->boolean(),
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
