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
        Schema::table('university_views', function (Blueprint $table) {
            $table->unsignedBigInteger('program_views')->default(0);
            $table->unsignedBigInteger('location_views')->default(0);
            $table->unsignedBigInteger('directory_views')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('university_views', function (Blueprint $table) {
            $table->dropColumn(['program_views', 'location_views', 'directory_views']);
        });
    }
};

