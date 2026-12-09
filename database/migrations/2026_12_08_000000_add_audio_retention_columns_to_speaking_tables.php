<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quản lý thời hạn lưu file ghi âm:
     * - audio_expires_at: sau thời điểm này file audio bị lệnh speaking-audio:prune xóa.
     * - audio_deleted_at: thời điểm file đã bị xóa; điểm số và nhận xét vẫn được giữ lại.
     */
    public function up(): void
    {
        foreach (['speaking_assessments', 'speaking_level_assessments'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->timestamp('audio_expires_at')->nullable()->after('audio_path');
                $table->timestamp('audio_deleted_at')->nullable()->after('audio_expires_at');

                $table->index('audio_expires_at');
            });

            // Dữ liệu có sẵn được tính thời hạn từ lúc chạy migration.
            DB::table($table)
                ->whereNotNull('audio_path')
                ->whereNull('audio_expires_at')
                ->update(['audio_expires_at' => now()->addDays((int) config('services.speaking_audio.retention_days', 30))]);
        }
    }

    public function down(): void
    {
        foreach (['speaking_assessments', 'speaking_level_assessments'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropIndex(['audio_expires_at']);
                $table->dropColumn(['audio_expires_at', 'audio_deleted_at']);
            });
        }
    }
};
