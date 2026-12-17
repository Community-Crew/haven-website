<?php

namespace App\Enums;

/**
 * What holding a commission position lets someone do in the commission's
 * shared drive. Values are Google Drive's own role names.
 */
enum DriveRole: string
{
    case Viewer = 'reader';
    case Commenter = 'commenter';
    case Contributor = 'writer';
    case ContentManager = 'fileOrganizer';
    case Manager = 'organizer';

    public function getLabel(): string
    {
        return match ($this) {
            self::Viewer => 'Viewer - can only look',
            self::Commenter => 'Commenter - can look and comment',
            self::Contributor => 'Contributor - can add and edit files',
            self::ContentManager => 'Content manager - can also move and delete files',
            self::Manager => 'Manager - can also manage the drive and who has access',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $role): array => [$role->value => $role->getLabel()])->all();
    }
}
