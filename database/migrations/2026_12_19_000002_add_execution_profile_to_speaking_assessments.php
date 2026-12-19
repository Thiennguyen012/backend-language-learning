<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('speaking_assessments', function (Blueprint $table) {
            $table->string('execution_profile')->default('legacy');
            $table->string('feedback_schedule')->default('serial');
            $table->string('experiment_id', 64)->nullable();
            $table->json('execution_metrics')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('speaking_assessments', function (Blueprint $table) {
            $table->dropColumn(['execution_profile', 'feedback_schedule', 'experiment_id', 'execution_metrics']);
        });
    }
};
