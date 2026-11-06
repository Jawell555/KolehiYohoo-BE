<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Drop old table structures if they exist
        Schema::dropIfExists('viewed_universities');
        Schema::dropIfExists('university_views');
        Schema::dropIfExists('university_unique_views');

        // 2. Daily views aggregation table: 1 row per university per date
        Schema::create('university_views', function (Blueprint $table) {
            $table->unsignedBigInteger('university_id');
            $table->date('date');
            $table->unsignedBigInteger('views')->default(1);

            $table->primary(['university_id', 'date']);
            $table->foreign('university_id')->references('university_id')->on('universities')->cascadeOnDelete();
        });

        // 3. Unique user views table: (user_id, university_id) composite key, date updates on repeat visits
        Schema::create('university_unique_views', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('university_id');
            $table->date('date');

            $table->primary(['user_id', 'university_id', 'date']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('university_id')->references('university_id')->on('universities')->cascadeOnDelete();
            $table->index(['university_id', 'date']);
        });

        // 4. Clean up unnecessary legacy counter columns from universities table if present
        Schema::table('universities', function (Blueprint $table) {
            if (Schema::hasColumn('universities', 'visits')) {
                $table->dropColumn('visits');
            }
            if (Schema::hasColumn('universities', 'unique_visits')) {
                $table->dropColumn('unique_visits');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('university_unique_views');
        Schema::dropIfExists('university_views');

        Schema::table('universities', function (Blueprint $table) {
            if (! Schema::hasColumn('universities', 'visits')) {
                $table->unsignedBigInteger('visits')->default(0);
            }
            if (! Schema::hasColumn('universities', 'unique_visits')) {
                $table->unsignedBigInteger('unique_visits')->default(0);
            }
        });
    }
};

