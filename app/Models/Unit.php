<?php

namespace App\Models;

use App\Traits\Auditable;
use Database\Factories\UnitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    /** @use HasFactory<UnitFactory> */
    use Auditable, HasFactory;

    protected $fillable = [
        'building',
        'floor',
        'unit',
        'subunit',
        'max_residents',
    ];

    protected $appends = ['name'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Residents on the unit's own contract: everyone linked to it except a
     * subletter, who's there in a resident's place. What max_residents is
     * about.
     */
    /**
     * Units with more registered residents than they have room for.
     * Subletters don't count: they're living there in someone's place.
     */
    public function scopeOverRegistered(Builder $query): Builder
    {
        return $query->whereRaw('
            max_residents < (
                SELECT COUNT(*) FROM users
                WHERE users.unit_id = units.id
                AND '.self::NOT_A_SUBLETTER_SQL.'
            )
        ');
    }

    public function tenants(): HasMany
    {
        return $this->users()->whereDoesntHave('subletIn');
    }

    /**
     * For raw occupancy queries on users: leaves subletters out, like tenants().
     */
    public const NOT_A_SUBLETTER_SQL = 'not exists (select 1 from sublets where sublets.subletter_id = users.id and sublets.ended_at is null)';

    public function registrationCodes(): HasMany
    {
        return $this->hasMany(RegistrationCode::class);
    }

    protected function name(): Attribute
    {
        return Attribute::make(
            get: function ($value, $attributes) {
                switch ($attributes['building']) {
                    case 'Terra':
                        $houseNumber = $attributes['floor'];
                        $unitLetter = $attributes['unit'];
                        $subunit = $attributes['subunit'];

                        return "Terra {$houseNumber} {$unitLetter}-{$subunit}";

                    default:
                        $floor = str_pad($attributes['floor'], 2, '0', STR_PAD_LEFT);
                        $unit = str_pad($attributes['unit'], 2, '0', STR_PAD_LEFT);
                        $subunit = $attributes['subunit'] ?? '';

                        return "{$attributes['building']} {$floor}{$unit}{$subunit}";
                }
            }
        );
    }
}
