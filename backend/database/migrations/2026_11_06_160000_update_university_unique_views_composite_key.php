<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('university_unique_views')) {
            return;
        }

        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();

        // In PostgreSQL / SQLite, check if the primary key already includes 'date'
        if ($driver === 'pgsql') {
            $pkCols = $connection->select("
                SELECT kcu.column_name 
                FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu 
                  ON tc.constraint_name = kcu.constraint_name 
                  AND tc.table_schema = kcu.table_schema
                WHERE tc.constraint_type = 'PRIMARY KEY' 
                  AND tc.table_name = 'university_unique_views'
            ");
            $colNames = array_map(fn($row) => $row->column_name, $pkCols);
            if (in_array('date', $colNames, true) && count($colNames) === 3) {
                return; // Already has the desired 3-column primary key
            }

            Schema::table('university_unique_views', function (Blueprint $table) {
                $table->dropPrimary();
                $table->primary(['user_id', 'university_id', 'date']);
            });
        } elseif ($driver === 'sqlite') {
            // In SQLite, schema alterations on primary keys are handled during table recreation
            return;
        } else {
            Schema::table('university_unique_views', function (Blueprint $table) {
                $table->dropPrimary();
                $table->primary(['user_id', 'university_id', 'date']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('university_unique_views')) {
            try {
                Schema::table('university_unique_views', function (Blueprint $table) {
                    $table->dropPrimary();
                    $table->primary(['user_id', 'university_id']);
                });
            } catch (\Throwable) {
                // fallback
            }
        }
    }
};

