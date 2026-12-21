<?php

namespace App\Filament\Resources\AgendaExports;

use App\Filament\Resources\AgendaExports\Pages\CreateAgendaExport;
use App\Filament\Resources\AgendaExports\Pages\EditAgendaExport;
use App\Filament\Resources\AgendaExports\Pages\ListAgendaExports;
use App\Filament\Resources\AgendaExports\RelationManagers\RunsRelationManager;
use App\Models\Agenda;
use App\Models\AgendaExport;
use App\Models\Organisation;
use App\Services\AgendaExport\AgendaExportService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Weekly and monthly agenda exports: a poster to print, and an image and a
 * text for the residents' WhatsApp group. Made automatically ahead of each
 * week/month (app:generate-agenda-exports) or by hand with "Make now".
 */
class AgendaExportResource extends Resource
{
    protected static ?string $model = AgendaExport::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::ArrowDownTray;

    protected static string|null|UnitEnum $navigationGroup = 'Agenda';

    protected static ?string $navigationLabel = 'Exports';

    protected static ?string $modelLabel = 'agenda export';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->placeholder('Haven week, Meteor month...')
                ->required()
                ->maxLength(255),
            Radio::make('period')
                ->options([AgendaExport::WEEK => 'Weekly', AgendaExport::MONTH => 'Monthly'])
                ->descriptions([
                    AgendaExport::WEEK => 'Made on Sunday morning for the coming Monday to Sunday.',
                    AgendaExport::MONTH => 'Made on the 25th for the whole next month.',
                ])
                ->default(AgendaExport::WEEK)
                ->required(),
            Radio::make('locale')
                ->label('Language')
                ->options(['nl' => 'Nederlands', 'en' => 'English'])
                ->default('nl')
                ->inline()
                ->required(),
            Select::make('agenda_ids')
                ->label('Agendas')
                ->helperText('Leave empty for every public agenda.')
                ->multiple()
                ->options(fn () => Agenda::query()->orderBy('name')->pluck('name', 'id')->all()),
            Select::make('organisation_ids')
                ->label('Only from these organisations')
                ->helperText('For example only Meteor, for the café\'s own poster. Leave empty for everyone.')
                ->multiple()
                ->options(fn () => Organisation::query()->orderBy('name')->pluck('name', 'id')->all()),
            TagsInput::make('recipients')
                ->label('Mail to')
                ->helperText('The poster and the image are mailed here each time, with the WhatsApp text. Leave empty to only keep them here.')
                ->placeholder('crew@havencommunity.nl')
                ->nestedRecursiveRules(['email:rfc'])
                ->columnSpanFull(),
            Toggle::make('include_announcements')
                ->label('Include announcements')
                ->helperText('The board\'s announcements running that week or month, at the top. Off for, say, a Meteor-only poster.')
                ->default(true),
            Toggle::make('is_active')
                ->label('Make automatically')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('period')
                    ->formatStateUsing(fn (string $state) => $state === AgendaExport::MONTH ? 'Monthly' : 'Weekly')
                    ->badge(),
                TextColumn::make('agenda_ids')
                    ->label('Agendas')
                    ->state(fn (AgendaExport $record) => filled($record->agenda_ids)
                        ? Agenda::query()->whereKey($record->agenda_ids)->orderBy('name')->pluck('name')->all()
                        : ['All public agendas'])
                    ->badge(),
                TextColumn::make('recipients')
                    ->label('Mail to')
                    ->state(fn (AgendaExport $record) => count($record->recipients ?? []) ?: null)
                    ->placeholder('-')
                    ->suffix(' address(es)'),
                IconColumn::make('is_active')->label('Automatic')->boolean(),
            ])
            ->defaultSort('name')
            ->recordActions([
                self::makeNowAction(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Makes this or the next period right away (replacing it if it was
     * already made); mailing is a separate step on the run.
     */
    public static function makeNowAction(): Action
    {
        return Action::make('makeNow')
            ->label('Make now')
            ->icon(Heroicon::Sparkles)
            ->visible(fn (AgendaExport $record) => static::canEdit($record))
            ->schema(fn (AgendaExport $record) => [
                Radio::make('which')
                    ->label('For')
                    ->options(fn () => [
                        'current' => $record->period === AgendaExport::MONTH ? 'This month' : 'This week',
                        'next' => $record->period === AgendaExport::MONTH ? 'Next month' : 'Next week',
                    ])
                    ->default('next')
                    ->required(),
            ])
            ->action(function (AgendaExport $record, array $data, AgendaExportService $exports) {
                [$start] = $data['which'] === 'current' ? $record->periodStarting(Carbon::now()) : $record->nextPeriod();
                $run = $exports->generate($record, $start);

                Notification::make()
                    ->success()
                    ->title("Made: {$run->item_count} ".str('activity')->plural($run->item_count))
                    ->body('Find it under Exports made, to download, copy the text or mail it.')
                    ->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            RunsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgendaExports::route('/'),
            'create' => CreateAgendaExport::route('/create'),
            'edit' => EditAgendaExport::route('/{record}/edit'),
        ];
    }
}
