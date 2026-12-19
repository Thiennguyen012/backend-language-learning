<?php

namespace Tests\Feature\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Một số migration cũ dùng cú pháp MySQL nên test SQLite tự dựng các bảng cần thiết.
 */
trait CreatesSpeakingTables
{
    protected function createSpeakingTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('avatar')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('remember_token', 100)->nullable();
            $table->boolean('is_super_admin')->default(false);
            $table->unsignedTinyInteger('status')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('speaking_assessments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->foreignId('pronunciation_sentence_id')->nullable();
            $table->uuid('idempotency_key');
            $table->string('request_hash', 64);
            $table->text('reference_text');
            $table->string('dialect', 10);
            $table->string('status', 20)->default('queued');
            $table->string('audio_path');
            $table->timestamp('audio_expires_at')->nullable();
            $table->timestamp('audio_deleted_at')->nullable();
            $table->text('transcript')->nullable();
            $table->json('result')->nullable();
            $table->string('error_code', 80)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'idempotency_key']);
        });
        (require database_path('migrations/2026_12_19_000002_add_execution_profile_to_speaking_assessments.php'))->up();
        Schema::create('speaking_level_assessments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id');
            $table->string('topic');
            $table->text('question');
            $table->string('dialect')->default('en-us');
            $table->unsignedSmallInteger('preparation_seconds')->default(15);
            $table->unsignedSmallInteger('response_seconds')->default(90);
            $table->string('status')->default('awaiting_answer');
            $table->string('audio_path')->nullable();
            $table->timestamp('audio_expires_at')->nullable();
            $table->timestamp('audio_deleted_at')->nullable();
            $table->text('transcript')->nullable();
            $table->json('result')->nullable();
            $table->string('error_code')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    protected function dropSpeakingTables(): void
    {
        Schema::dropIfExists('speaking_level_assessments');
        Schema::dropIfExists('speaking_assessments');
        Schema::dropIfExists('users');
    }
}
