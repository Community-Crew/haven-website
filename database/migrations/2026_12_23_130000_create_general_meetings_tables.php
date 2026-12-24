<?php

use App\Models\BoardPosition;
use App\Models\GeneralMeeting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * General meetings (ALV): who was there from when to when (members, and
 * others with access), who voted for whom, votes sent in advance by mail,
 * and the minutes. Each stretch someone is in the room is its own
 * attendance row, so leaving and coming back shows up as such.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'ViewAny:GeneralMeeting', 'View:GeneralMeeting', 'Create:GeneralMeeting',
        'Update:GeneralMeeting', 'Delete:GeneralMeeting', 'DeleteAny:GeneralMeeting',
    ];

    public function up(): void
    {
        Schema::create('general_meetings', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->dateTime('starts_at');
            $table->string('location')->nullable();
            // Most proxies one member may hold: two, per art. 15.4 of the
            // statutes (so three votes at most). Null is no limit.
            $table->unsignedSmallInteger('max_proxies_per_member')->nullable()->default(GeneralMeeting::DEFAULT_MAX_PROXIES);
            // Art. 15.6: voting in advance by mail, only once the board opened it.
            $table->boolean('advance_voting_open')->default(false);
            $table->string('advance_voting_email')->nullable();
            $table->string('minutes_path')->nullable();
            $table->string('minutes_name')->nullable();
            $table->timestamps();
        });

        Schema::create('general_meeting_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('general_meeting_id')->constrained()->cascadeOnDelete();
            // Null for a guest without an account; then guest_name says who.
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('guest_name')->nullable();
            $table->string('capacity');
            $table->dateTime('arrived_at');
            $table->dateTime('left_at')->nullable();
            // As it was at the door: later changes to the membership don't rewrite the meeting.
            $table->unsignedInteger('member_number')->nullable();
            $table->boolean('has_voting_rights')->default(false);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['general_meeting_id', 'user_id']);
        });

        Schema::create('general_meeting_proxies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('general_meeting_id')->constrained()->cascadeOnDelete();
            // The member who can't come, and the one who votes for them.
            $table->foreignId('grantor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('proxy_id')->constrained('users')->cascadeOnDelete();
            // The written proxy (art. 15.4): a letter, a photo of it, or the mail.
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->timestamps();

            $table->unique(['general_meeting_id', 'grantor_id']);
        });

        Schema::create('general_meeting_advance_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('general_meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('received_at');
            // The mail with their votes, as received.
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['general_meeting_id', 'user_id']);
        });

        // Art. 6.8: a suspended member may come to defend themselves at the
        // meeting that handles their appeal.
        Schema::create('general_meeting_appeals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('general_meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['general_meeting_id', 'user_id']);
        });

        // The board runs the meeting: the global positions' roles get it all.
        $roles = Role::query()
            ->whereIn('id', BoardPosition::query()->whereNull('organisation_id')->whereNotNull('shield_role_id')->select('shield_role_id'))
            ->get();

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            $roles->each(fn (Role $role) => $role->givePermissionTo($permission));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('general_meeting_appeals');
        Schema::dropIfExists('general_meeting_advance_votes');
        Schema::dropIfExists('general_meeting_proxies');
        Schema::dropIfExists('general_meeting_attendances');
        Schema::dropIfExists('general_meetings');

        Permission::query()->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
