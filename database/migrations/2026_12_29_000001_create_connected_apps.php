<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Other apps (GigWithMe) a band's owner lets create events in it. See
 * docs/connected-apps.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connected_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('band_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // A key of config('services.connect').
            $table->string('app');
            // The other app's own id and name for the band on its side.
            $table->string('external_id');
            $table->string('external_name');
            // Between approving and the app collecting its token.
            $table->string('code_hash', 64)->nullable()->unique();
            $table->string('code_challenge', 64)->nullable();
            $table->timestamp('code_expires_at')->nullable();
            // Null until collected. Only hashes are kept.
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('events', function (Blueprint $table) {
            // The app's own reference ("gigwithme:123"), so asking twice makes one event.
            $table->string('external_ref')->nullable();
            $table->unique(['band_id', 'external_ref']);
        });

        Schema::table('event_invites', function (Blueprint $table) {
            // Set on links an app asked for; disconnecting it leaves them working.
            $table->foreignId('connected_app_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_invites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('connected_app_id');
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique(['band_id', 'external_ref']);
            $table->dropColumn('external_ref');
        });

        Schema::dropIfExists('connected_apps');
    }
};
