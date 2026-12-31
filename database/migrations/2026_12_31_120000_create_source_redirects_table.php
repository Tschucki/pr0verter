<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_redirects', static function (Blueprint $table) {
            $table->comment('Source URLs that users allowed to publish once the file is deleted');

            // The conversion ID from the shared link. No foreign key: the row
            // has to outlive the conversion.
            $table->uuid('conversion_id')->primary();
            $table->text('url');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_redirects');
    }
};
