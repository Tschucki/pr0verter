<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['conversions', 'statistics'] as $name) {
            Schema::table($name, static function (Blueprint $table) {
                $table->string('encoding_mode')->default('fast')->after('raw_download');
            });
        }
    }

    public function down(): void
    {
        foreach (['conversions', 'statistics'] as $name) {
            Schema::table($name, static function (Blueprint $table) {
                $table->dropColumn('encoding_mode');
            });
        }
    }
};
