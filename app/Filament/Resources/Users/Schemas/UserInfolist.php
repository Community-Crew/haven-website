<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Support\AccountLifecycleActions;
use App\Models\User;
use App\Support\PostalAddress;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class UserInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Personal details')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('email')
                            ->label('Email address'),
                        TextEntry::make('phone')
                            ->label('Phone number')
                            ->placeholder(fn ($record) => self::emptyOrUnreadable($record, 'phone'))
                            ->helperText(fn ($record) => $record->phone_verified_at
                                ? 'Verified over WhatsApp on '.$record->phone_verified_at->format('d-m-Y').'.'
                                : 'Not verified.'),
                        TextEntry::make('birth_date')
                            ->date('d-m-Y')
                            ->placeholder(fn ($record) => self::emptyOrUnreadable($record, 'birth_date')),
                        TextEntry::make('unit')
                            ->label('Unit')
                            ->placeholder('No unit assigned')
                            ->formatStateUsing(fn ($state) => $state?->name),
                        TextEntry::make('previousUnit.name')
                            ->label('Previous unit')
                            ->helperText('Kept until the move-out is undone or their data is anonymized.')
                            ->visible(fn ($record) => $record?->previous_unit_id !== null),
                        TextEntry::make('postal_address')
                            ->label('Postal address')
                            ->state(fn ($record) => PostalAddress::format($record?->postal_address))
                            ->visible(fn ($record) => $record?->moved_out_at !== null)
                            ->placeholder(fn ($record) => self::emptyOrUnreadable($record, 'postal_address')),
                        TextEntry::make('access_tag')
                            ->label('Tag / key')
                            ->state(fn ($record) => $record?->access_tag_hash ? 'Linked' : 'Not linked')
                            ->badge()
                            ->color(fn ($record) => $record?->access_tag_hash ? 'success' : 'gray'),
                    ]),
                Section::make('Membership')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('membership_status')
                            ->label('Status')
                            ->state(fn ($record) => $record?->currentMembership?->status->getLabel() ?? 'No membership')
                            ->badge()
                            ->color(fn ($record) => $record?->currentMembership?->status->getColor() ?? 'gray'),
                        TextEntry::make('currentMembership.memberType.name')
                            ->label('Member type')
                            ->placeholder('-'),
                        TextEntry::make('currentMembership.member_number')
                            ->label('Member number')
                            ->prefix('#')
                            ->placeholder('-'),
                        TextEntry::make('currentMembership.documents_accepted_at')
                            ->label('Accepted statutes & house rules')
                            ->dateTime()
                            ->placeholder('Not yet'),
                        TextEntry::make('currentMembership.identity_verified_at')
                            ->label('ID checked at')
                            ->dateTime()
                            ->placeholder('Not checked yet'),
                        TextEntry::make('currentMembership.identityVerifiedBy.name')
                            ->label('ID checked by')
                            ->placeholder('-'),
                    ]),
                Section::make('Account')
                    ->columns(2)
                    ->collapsed()
                    ->schema([
                        TextEntry::make('keycloak_id'),
                        TextEntry::make('created_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('updated_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('activation_status')
                            ->label('Account Status')
                            ->state(fn ($record) => $record?->activated_at ? 'Activated' : 'Not Activated yet')
                            ->badge()
                            ->color(fn ($record) => $record?->activated_at ? 'success' : 'danger')
                            // Same actions as the page's Account menu (own names,
                            // so the two don't collide), so the registration
                            // code is released/claimed here too.
                            ->hintAction(fn ($record) => $record?->activated_at === null
                                ? AccountLifecycleActions::activate('activateFromStatus')
                                : AccountLifecycleActions::deactivate('deactivateFromStatus')),
                    ]),
            ]);
    }

    /**
     * '-' for an empty field; a warning for one that's stored but can't be
     * decrypted (see ToleratesUnreadableEncryption), so it isn't mistaken
     * for empty.
     */
    private static function emptyOrUnreadable(?User $record, string $attribute): string
    {
        return $record?->hasUnreadable($attribute)
            ? 'Unreadable - clear it, or ask them to enter it again'
            : '-';
    }
}
