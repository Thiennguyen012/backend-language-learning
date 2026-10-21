<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pronunciation_sentences', function (Blueprint $table) {
            $table->id();
            $table->string('text', 500);
            $table->string('level', 2);
            $table->string('dialect', 10)->default('en-us');
            $table->string('topic', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'dialect', 'level']);
            $table->unique(['text', 'dialect']);
        });

        Schema::table('speaking_assessments', function (Blueprint $table) {
            $table->foreignId('pronunciation_sentence_id')
                ->nullable()
                ->after('user_id')
                ->constrained('pronunciation_sentences')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('speaking_assessments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pronunciation_sentence_id');
        });

        Schema::dropIfExists('pronunciation_sentences');
    }
};
