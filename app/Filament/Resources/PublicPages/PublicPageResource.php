<?php

namespace App\Filament\Resources\PublicPages;

use App\Filament\Resources\PublicPages\Pages\CreatePublicPage;
use App\Filament\Resources\PublicPages\Pages\EditPublicPage;
use App\Filament\Resources\PublicPages\Pages\ListPublicPages;
use App\Filament\Resources\PublicPages\Schemas\PublicPageForm;
use App\Filament\Resources\PublicPages\Tables\PublicPagesTable;
use App\Models\PublicPage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The pages of the public website.
 */
class PublicPageResource extends Resource
{
    protected static ?string $model = PublicPage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::DocumentText;

    protected static string|null|UnitEnum $navigationGroup = 'Content';

    protected static ?string $navigationLabel = 'Public pages';

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return PublicPageForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PublicPagesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPublicPages::route('/'),
            'create' => CreatePublicPage::route('/create'),
            'edit' => EditPublicPage::route('/{record}/edit'),
        ];
    }
}
