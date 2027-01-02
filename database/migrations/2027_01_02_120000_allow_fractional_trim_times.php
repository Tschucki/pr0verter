<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['conversions', 'statistics'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->decimal('trim_start', 10, 2)->unsigned()->nullable()->change();
                $table->decimal('trim_end', 10, 2)->unsigned()->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        foreach (['conversions', 'statistics'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedInteger('trim_start')->nullable()->change();
                $table->unsignedInteger('trim_end')->nullable()->change();
            });
        }
    }
};
