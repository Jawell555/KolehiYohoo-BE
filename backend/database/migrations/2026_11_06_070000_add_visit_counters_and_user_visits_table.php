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
        Schema::table('universities', function (Blueprint $table) {
            $table->unsignedInteger('visits')->default(0)->after('cover_image_url');
            $table->unsignedInteger('unique_visits')->default(0)->after('visits');
        });

        Schema::create('university_user_visits', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('university_id');
            $table->string('source', 50)->default('directory');
            $table->timestamp('created_at')->useCurrent();

            $table->primary(['user_id', 'university_id']);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('university_id')->references('university_id')->on('universities')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('university_user_visits');

        Schema::table('universities', function (Blueprint $table) {
            $table->dropColumn(['visits', 'unique_visits']);
        });
    }
};
