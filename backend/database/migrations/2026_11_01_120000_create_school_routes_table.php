<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_routes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('university_id')->index();
            $table->string('title', 150);
            $table->text('notes')->nullable();
            $table->string('total_fare', 60)->nullable();
            $table->unsignedSmallInteger('total_minutes')->nullable();
            $table->json('legs');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('school_routes');
    }
};
