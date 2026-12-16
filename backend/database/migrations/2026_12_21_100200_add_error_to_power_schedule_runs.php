<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('power_schedule_runs', function (Blueprint $table) {
            $table->string('error', 300)->nullable(); // short reason when the run could not be carried out
        });
    }

    public function down(): void
    {
        Schema::table('power_schedule_runs', function (Blueprint $table) {
            $table->dropColumn('error');
        });
    }
};
