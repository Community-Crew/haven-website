<?php

use App\Models\Permission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

beforeEach(function () {
    Http::fake();
    $this->user = User::factory()->create(['email' => Str::random(8).'@example.com', 'keycloak_id' => 'kc-'.Str::random(8)]);
});

it('finds permissions by name, also ones added or removed after the first lookup', function () {
    $first = Permission::create(['name' => 'lookup-first-'.Str::random(6)]);
    $this->user->givePermissionTo($first);

    expect($this->user->can($first->name))->toBeTrue()
        ->and($this->user->can('lookup-missing'))->toBeFalse();

    $later = Permission::create(['name' => 'lookup-later-'.Str::random(6)]);
    $this->user->givePermissionTo($later);
    expect($this->user->can($later->name))->toBeTrue();

    $first->delete();
    expect(fn () => Permission::findByName($first->name))->toThrow(PermissionDoesNotExist::class);
});

it('keeps guards apart', function () {
    $name = 'lookup-guard-'.Str::random(6);
    $web = Permission::create(['name' => $name, 'guard_name' => 'web']);

    expect(Permission::findByName($name, 'web')->getKey())->toBe($web->getKey())
        ->and(fn () => Permission::findByName($name, 'api'))->toThrow(PermissionDoesNotExist::class);
});

it('looks a permission up without walking every permission', function () {
    $permissions = collect(range(1, 50))->map(fn (int $i) => Permission::create(['name' => "lookup-many-{$i}-".Str::random(6)]));
    $this->user->givePermissionTo($permissions->last());
    $this->user->can($permissions->first()->name);

    DB::enableQueryLog();
    expect($this->user->can($permissions->last()->name))->toBeTrue()
        ->and($this->user->can($permissions->first()->name))->toBeFalse()
        ->and(DB::getQueryLog())->toHaveCount(0);
});
