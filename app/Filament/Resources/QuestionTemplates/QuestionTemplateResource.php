<?php

namespace App\Filament\Resources\QuestionTemplates;

use App\Filament\Resources\AgendaItems\Schemas\AgendaItemForm;
use App\Filament\Resources\QuestionTemplates\Pages\CreateQuestionTemplate;
use App\Filament\Resources\QuestionTemplates\Pages\EditQuestionTemplate;
use App\Filament\Resources\QuestionTemplates\Pages\ListQuestionTemplates;
use App\Models\QuestionTemplate;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Standard sign-up questions, loaded into an activity with one click.
 */
class QuestionTemplateResource extends Resource
{
    protected static ?string $model = QuestionTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::ClipboardDocumentList;

    protected static string|null|UnitEnum $navigationGroup = 'Agenda';

    protected static ?string $navigationLabel = 'Question templates';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(255)
                ->columnSpanFull(),
            AgendaItemForm::questionsRepeater('questions')
                ->helperText('Loaded into an activity as a copy: changing a template later does not change activities that already use it.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('questions')
                    ->label('Questions')
                    ->state(fn (QuestionTemplate $record) => collect($record->questions)->pluck('label')->all())
                    ->listWithLineBreaks(),
            ])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuestionTemplates::route('/'),
            'create' => CreateQuestionTemplate::route('/create'),
            'edit' => EditQuestionTemplate::route('/{record}/edit'),
        ];
    }
}
