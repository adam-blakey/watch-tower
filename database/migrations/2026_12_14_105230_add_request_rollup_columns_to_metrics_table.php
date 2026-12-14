<?php

use App\Watch\Databases;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = Databases::TELEMETRY;

    /**
     * The columns an hourly request rollup needs on top of the original `metrics` table: the requests with a status
     * under 400 and the 5xx share of the errors,
     * what it takes to combine averages and extremes across hours, and a histogram to combine percentiles.
     */
    public function up(): void
    {
        $schema = Schema::connection(Databases::TELEMETRY);

        if ($schema->getConnection()->pretending() || $schema->hasColumn('metrics', 'server_errors_count')) {
            return;
        }

        $schema->table('metrics', function (Blueprint $table): void {
            $table->unsignedBigInteger('success_count')->default(0);
            $table->unsignedBigInteger('server_errors_count')->default(0);
            $table->unsignedBigInteger('duration_count')->default(0);
            $table->unsignedBigInteger('duration_sum_ms')->default(0);
            $table->unsignedInteger('min_response_time_ms')->nullable();
            $table->unsignedInteger('max_response_time_ms')->nullable();
            $table->json('response_time_histogram')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection(Databases::TELEMETRY)->table('metrics', function (Blueprint $table): void {
            $table->dropColumn([
                'success_count',
                'server_errors_count',
                'duration_count',
                'duration_sum_ms',
                'min_response_time_ms',
                'max_response_time_ms',
                'response_time_histogram',
            ]);
        });
    }
};
