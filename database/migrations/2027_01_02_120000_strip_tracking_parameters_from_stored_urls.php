<?php

declare(strict_types=1);

use App\Support\TrackingParameters;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Conversions come first: a running one copies its URL to the statistics
     * with every status change.
     *
     * @var array<string, string>
     */
    private const TABLES_WITH_KEY = [
        'conversions' => 'id',
        'source_redirects' => 'conversion_id',
        'statistics' => 'id',
    ];

    public function up(): void
    {
        foreach (self::TABLES_WITH_KEY as $table => $key) {
            DB::table($table)
                ->select([$key, 'url'])
                ->where('url', 'like', '%?%')
                ->chunkById(1000, static function (Collection $rows) use ($table, $key): void {
                    foreach ($rows as $row) {
                        $url = TrackingParameters::strip($row->url);

                        // The timestamps stay: they record the consent and feed the reports.
                        if ($url !== $row->url) {
                            DB::table($table)->where($key, $row->{$key})->update(['url' => $url]);
                        }
                    }
                }, $key);
        }
    }

    /**
     * The removed parameters are gone for good.
     */
    public function down(): void {}
};
