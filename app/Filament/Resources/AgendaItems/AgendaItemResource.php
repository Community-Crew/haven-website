<?php

namespace App\Filament\Resources\AgendaItems;

use App\Filament\Resources\AgendaItems\Pages\ActivityCalendar;
use App\Filament\Resources\AgendaItems\Pages\CreateAgendaItem;
use App\Filament\Resources\AgendaItems\Pages\EditAgendaItem;
use App\Filament\Resources\AgendaItems\Pages\ListAgendaItems;
use App\Filament\Resources\AgendaItems\Pages\ViewAgendaItem;
use App\Filament\Resources\AgendaItems\RelationManagers\RegistrationsRelationManager;
use App\Filament\Resources\AgendaItems\Schemas\AgendaItemForm;
use App\Filament\Resources\AgendaItems\Schemas\AgendaItemInfolist;
use App\Filament\Resources\AgendaItems\Tables\AgendaItemsTable;
use App\Models\AgendaItem;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class AgendaItemResource extends Resource
{
    protected static ?string $model = AgendaItem::class;

    protected static ?string $navigationLabel = 'Activities';

    protected static ?string $modelLabel = 'activity';

    protected static ?string $pluralModelLabel = 'activities';

    protected static string|null|\UnitEnum $navigationGroup = 'Agenda';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Ticket;

    public static function form(Schema $schema): Schema
    {
        return AgendaItemForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AgendaItemInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AgendaItemsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RegistrationsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ActivityCalendar::route('/'),
            'list' => ListAgendaItems::route('/list'),
            'create' => CreateAgendaItem::route('/create'),
            'view' => ViewAgendaItem::route('/{record}'),
            'edit' => EditAgendaItem::route('/{record}/edit'),
        ];
    }

    /**
     * A start time handed over in the URL (the calendar's ?start=), or null
     * when missing or unreadable.
     */
    public static function startFromRequest(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d H:i', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A planner without the manage-all permission only sees their own
     * organisations' activities - café Meteor's committee sees Meteor's.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        return $user instanceof User ? $query->manageableBy($user) : $query->whereRaw('1 = 0');
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
