<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('requirement_types')) {
            Schema::create('requirement_types', function (Blueprint $table) {
                $table->id('req_type_id');
                $table->string('requirement', 150)->unique();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('requirement_types');
    }
};
