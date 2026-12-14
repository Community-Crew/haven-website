<?php

namespace App\Filament\Resources\Media\Tables;

use App\Filament\Resources\Media\Actions\RenameMediaAction;
use App\Models\Media;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Number;

class MediaTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('links'))
            ->columns([
                ImageColumn::make('url')
                    ->label('Preview')
                    ->square(),
                TextColumn::make('name')
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('collection')
                    ->badge()
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('mime_type')
                    ->label('Type')
                    ->placeholder('-'),
                TextColumn::make('size')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : Number::fileSize($state))
                    ->sortable(),
                TextColumn::make('used_by')
                    ->label('Used By')
                    ->state(fn (Media $record): array => $record->usageLabels())
                    ->badge()
                    ->placeholder('Unused'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('in_use')
                    ->label('In use')
                    ->queries(
                        true: fn ($query) => $query->whereHas('links'),
                        false: fn ($query) => $query->unused(),
                    ),
                SelectFilter::make('collection')
                    ->options(fn () => Media::query()
                        ->whereNotNull('collection')
                        ->distinct()
                        ->pluck('collection', 'collection')
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
                RenameMediaAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
