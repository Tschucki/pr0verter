<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Technical cause of a failure (yt-dlp or FFmpeg output, exception);
        // error_message keeps the short text the user sees.
        Schema::table('conversions', static function (Blueprint $table) {
            $table->text('error_details')->nullable()->after('error_message');
        });

        Schema::table('statistics', static function (Blueprint $table) {
            $table->text('error_details')->nullable()->after('error_message');
        });
    }

    public function down(): void
    {
        Schema::table('conversions', static function (Blueprint $table) {
            $table->dropColumn('error_details');
        });

        Schema::table('statistics', static function (Blueprint $table) {
            $table->dropColumn('error_details');
        });
    }
};
