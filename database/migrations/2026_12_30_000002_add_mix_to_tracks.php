<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The stereo version App\Jobs\RenderMix makes, and the waveform the player draws for it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->string('mix_key')->nullable();
            $table->json('mix_peaks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn(['mix_key', 'mix_peaks']);
        });
    }
};
