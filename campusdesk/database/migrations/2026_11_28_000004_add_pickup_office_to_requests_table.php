<?php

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
        Schema::table('requests', function (Blueprint $table) {
            $table->foreignId('pickup_department_id')
                ->nullable()
                ->constrained('departments')
                ->nullOnDelete();
            $table->string('pickup_office_name_snapshot', 150)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pickup_department_id');
            $table->dropColumn('pickup_office_name_snapshot');
        });
    }
};
