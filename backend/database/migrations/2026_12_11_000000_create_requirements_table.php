<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('requirements')) {
            Schema::create('requirements', function (Blueprint $table) {
                $table->id('req_id');
                $table->foreignId('university_id')
                    ->constrained('universities', 'university_id')
                    ->cascadeOnDelete();
                $table->foreignId('req_type_id')
                    ->constrained('requirement_types', 'req_type_id')
                    ->restrictOnDelete();
                $table->unique(['university_id', 'req_type_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requirements');
    }
};
