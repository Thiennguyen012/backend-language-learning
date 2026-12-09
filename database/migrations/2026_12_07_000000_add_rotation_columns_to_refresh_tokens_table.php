<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hỗ trợ refresh token rotation:
     * - family_id: mọi token sinh ra từ cùng một lần đăng nhập dùng chung family.
     * - replaced_by_id: token mới đã thay thế token này (phục vụ truy vết reuse).
     * - access_token_id: access token Sanctum đi kèm, để thu hồi cùng lúc.
     */
    public function up(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->uuid('family_id')->nullable()->after('user_id');
            $table->unsignedBigInteger('replaced_by_id')->nullable()->after('is_revoked');
            $table->unsignedBigInteger('access_token_id')->nullable()->after('replaced_by_id');
            $table->timestamp('revoked_at')->nullable()->after('access_token_id');

            $table->index('family_id');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_tokens', function (Blueprint $table) {
            $table->dropIndex(['family_id']);
            $table->dropColumn(['family_id', 'replaced_by_id', 'access_token_id', 'revoked_at']);
        });
    }
};
