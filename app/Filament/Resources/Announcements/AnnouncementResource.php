<?php

namespace App\Filament\Resources\Announcements;

use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Resources\Announcements\Pages\ListAnnouncements;
use App\Models\Announcement;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * General announcements from the board: a banner above the agenda in the
 * app and a block at the top of the agenda exports, for the days they run.
 */
class AnnouncementResource extends Resource
{
    protected static ?string $model = Announcement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Megaphone;

    protected static string|null|UnitEnum $navigationGroup = 'Agenda';

    protected static ?string $navigationLabel = 'Announcements';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')
                ->label('Title (Dutch)')
                ->required()
                ->maxLength(Announcement::TITLE_MAX),
            Textarea::make('body')
                ->label('Text (Dutch)')
                ->rows(3)
                ->maxLength(Announcement::BODY_MAX),
            Section::make('English')
                ->description('Optional: for the English app and English exports. Without it, the Dutch text is shown.')
                ->collapsible()
                ->collapsed()
                ->schema([
                    TextInput::make('title_en')->label('Title')->maxLength(Announcement::TITLE_MAX),
                    Textarea::make('body_en')->label('Text')->rows(3)->maxLength(Announcement::BODY_MAX),
                ])
                ->columnSpanFull(),
            DatePicker::make('starts_on')
                ->label('From')
                ->native(false)
                ->default(now())
                ->required(),
            DatePicker::make('ends_on')
                ->label('Until')
                ->native(false)
                ->afterOrEqual('starts_on')
                ->default(now()->addWeek())
                ->required(),
            Toggle::make('in_app')
                ->label('In the app')
                ->helperText('A banner above the agenda, which residents can close.')
                ->default(true),
            Toggle::make('in_exports')
                ->label('In the agenda exports')
                ->helperText('At the top of the poster, the image and the WhatsApp text of every week or month it falls in.')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->wrap(),
                TextColumn::make('starts_on')->label('From')->date('j M Y')->sortable(),
                TextColumn::make('ends_on')->label('Until')->date('j M Y')->sortable(),
                IconColumn::make('in_app')->label('App')->boolean(),
                IconColumn::make('in_exports')->label('Exports')->boolean(),
            ])
            ->defaultSort('starts_on', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }
}
