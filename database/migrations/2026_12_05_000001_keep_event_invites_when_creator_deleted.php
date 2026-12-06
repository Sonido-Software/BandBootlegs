<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A contribution link belongs to its event, not to the bandmate who minted it:
 * deleting that account must not kill links the band is still handing out.
 * Matches how content `user_id` columns were relaxed when bands arrived.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_invites', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('event_invites', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->change();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // Links whose creator is gone can't satisfy NOT NULL again.
        DB::table('event_invites')->whereNull('created_by')->delete();

        Schema::table('event_invites', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
        });

        Schema::table('event_invites', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable(false)->change();
            $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
