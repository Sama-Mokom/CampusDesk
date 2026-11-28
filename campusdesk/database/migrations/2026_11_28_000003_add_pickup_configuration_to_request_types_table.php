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
        Schema::table('request_types', function (Blueprint $table) {
            $table->foreignId('pickup_department_id')
                ->nullable()
                ->constrained('departments')
                ->nullOnDelete();
            $table->text('collection_instructions')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('request_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pickup_department_id');
            $table->dropColumn('collection_instructions');
        });
    }
};
