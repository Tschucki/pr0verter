<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversions', static function (Blueprint $table) {
            $table->string('speed_mode')->default('none')->after('raw_download');
            $table->decimal('playback_speed', 5, 3)->nullable()->after('speed_mode');
            $table->unsignedInteger('target_duration')->nullable()->after('playback_speed');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', static function (Blueprint $table) {
            $table->dropColumn(['speed_mode', 'playback_speed', 'target_duration']);
        });
    }
};
