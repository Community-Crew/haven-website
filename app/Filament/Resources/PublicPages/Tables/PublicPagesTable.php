<?php

namespace App\Filament\Resources\PublicPages\Tables;

use App\Models\PublicPage;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PublicPagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->searchable()
                    ->description(fn (PublicPage $record) => $record->title_en),
                TextColumn::make('slug')
                    ->label('Address')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge()
                    ->state(fn (PublicPage $record): string => match (true) {
                        ! $record->is_published => 'Not published',
                        (bool) $record->publish_at?->isFuture() => 'From '.$record->publish_at->format('d-m-Y H:i'),
                        default => 'Published',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Not published' => 'gray',
                        'Published' => 'success',
                        default => 'warning',
                    }),
                IconColumn::make('draft')
                    ->label('Draft')
                    ->state(fn (PublicPage $record): bool => $record->draft !== null)
                    ->icon(fn (bool $state): ?string => $state ? 'heroicon-o-pencil-square' : null),
                IconColumn::make('is_home')
                    ->label('Home page')
                    ->icon(fn (bool $state): ?string => $state ? 'heroicon-o-home' : null),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
