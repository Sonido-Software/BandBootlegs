<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A song's place in its event's set. Songs already in an event start in upload order. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->unsignedInteger('position')->nullable();
        });

        $tracks = DB::table('tracks')
            ->whereNotNull('event_id')
            ->orderBy('event_id')->orderBy('created_at')->orderBy('id')
            ->get(['id', 'event_id']);

        foreach ($tracks->groupBy('event_id') as $set) {
            foreach ($set->values() as $i => $track) {
                DB::table('tracks')->where('id', $track->id)->update(['position' => $i + 1]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
