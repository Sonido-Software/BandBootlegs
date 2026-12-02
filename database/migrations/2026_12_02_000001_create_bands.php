<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Content moves from belonging to a user to belonging to a band. Every existing
 * user gets one band holding everything they own, carrying over their public
 * profile token so live /u/{token} links keep working. `user_id` stays on the
 * content tables as "created by" (nullable, so leaving a band or deleting an
 * account never takes band content with it).
 */
return new class extends Migration
{
    private const CONTENT = ['events', 'tracks', 'media', 'collections', 'channel_templates'];

    public function up(): void
    {
        Schema::create('bands', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('share_token')->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('band_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('band_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('member');
            $table->timestamps();

            $table->unique(['band_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('current_band_id')->nullable()->after('remember_token')->constrained('bands')->nullOnDelete();
        });

        foreach (self::CONTENT as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('band_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
        }

        foreach (DB::table('users')->orderBy('id')->get(['id', 'name', 'share_token']) as $user) {
            $now = now();
            $bandId = DB::table('bands')->insertGetId([
                'name' => $user->name,
                'share_token' => $user->share_token,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('band_user')->insert([
                'band_id' => $bandId,
                'user_id' => $user->id,
                'role' => 'owner',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('users')->where('id', $user->id)->update(['current_band_id' => $bandId]);

            foreach (self::CONTENT as $name) {
                DB::table($name)->where('user_id', $user->id)->update(['band_id' => $bandId]);
            }
        }

        foreach (self::CONTENT as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('band_id')->nullable(false)->change();
                $table->dropForeign(['user_id']);
            });

            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('user_id')->nullable()->change();
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        Schema::table('events', fn (Blueprint $t) => $t->index(['band_id', 'event_date']));
        Schema::table('tracks', fn (Blueprint $t) => $t->index(['band_id', 'created_at']));
        Schema::table('media', fn (Blueprint $t) => $t->index(['band_id', 'created_at']));
        Schema::table('collections', fn (Blueprint $t) => $t->index(['band_id', 'created_at']));
        Schema::table('channel_templates', fn (Blueprint $t) => $t->index(['band_id', 'name']));

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropColumn('share_token');
        });
    }

    /**
     * Best effort: hands each band's content back to its owner. Members' own
     * uploads to someone else's band go to that band's owner.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('share_token')->nullable()->unique()->after('remember_token');
        });

        foreach (DB::table('band_user')->where('role', 'owner')->orderBy('id')->get() as $owner) {
            $band = DB::table('bands')->find($owner->band_id);

            DB::table('users')->where('id', $owner->user_id)->whereNull('share_token')
                ->update(['share_token' => $band->share_token]);

            foreach (self::CONTENT as $name) {
                DB::table($name)->where('band_id', $owner->band_id)->update(['user_id' => $owner->user_id]);
            }
        }

        foreach (self::CONTENT as $name) {
            DB::table($name)->whereNull('user_id')->delete();

            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['user_id']);
                $table->dropConstrainedForeignId('band_id');
            });

            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('user_id')->nullable(false)->change();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        Schema::table('users', fn (Blueprint $t) => $t->dropConstrainedForeignId('current_band_id'));
        Schema::dropIfExists('band_user');
        Schema::dropIfExists('bands');
    }
};
