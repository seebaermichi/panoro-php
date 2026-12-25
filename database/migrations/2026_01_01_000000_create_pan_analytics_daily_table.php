<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Pan\PanConfiguration;

return new class extends Migration
{
    /**
     * Use Pan's connection: the archive moves counters between both tables in one transaction.
     */
    public function getConnection(): ?string
    {
        return PanConfiguration::instance()->getDatabaseConnection();
    }

    public function up(): void
    {
        // An app that archived its Pan counters before installing this package keeps its table.
        if (Schema::connection($this->getConnection())->hasTable('pan_analytics_daily')) {
            return;
        }

        Schema::connection($this->getConnection())->create('pan_analytics_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('name');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('hovers')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->timestamp('created_at')->nullable();

            // The snapshot upserts on this key, so it must be a unique index on every driver.
            $table->unique(['date', 'name']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('pan_analytics_daily');
    }
};
