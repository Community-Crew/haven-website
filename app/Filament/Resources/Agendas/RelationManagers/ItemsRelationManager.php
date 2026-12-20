<?php

namespace App\Filament\Resources\Agendas\RelationManagers;

use App\Filament\Resources\AgendaItems\AgendaItemResource;
use App\Models\AgendaItem;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $recordTitleAttribute = 'title';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => ($user = Auth::user()) instanceof User ? $query->manageableBy($user) : $query->whereRaw('1 = 0'))
            ->columns([
                TextColumn::make('title')
                    ->searchable(),
                TextColumn::make('start_date')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('end_date')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('user.name')
                    ->label('Organiser')
                    ->searchable(),
                TextColumn::make('organisation.name')
                    ->label('Organisation')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('start_date')
            ->filters([
                TrashedFilter::make(),
            ])
            // Adding and editing go through the activity's own pages, so
            // there's one form (with sign-up, repeat and image) to keep up.
            ->headerActions([
                CreateAction::make()
                    ->url(fn (): string => AgendaItemResource::getUrl('create', ['agenda' => $this->getOwnerRecord()->getKey()])),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (AgendaItem $record): string => AgendaItemResource::getUrl('view', ['record' => $record])),
                EditAction::make()
                    ->url(fn (AgendaItem $record): string => AgendaItemResource::getUrl('edit', ['record' => $record])),
                DeleteAction::make(),
                RestoreAction::make(),
                ForceDeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                ]),
            ]);
    }
}
