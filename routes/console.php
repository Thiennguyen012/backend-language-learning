<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dọn refresh token đã hết hạn và access token Sanctum đã hết hạn (giữ lại 24h để truy vết).
Schedule::command('tokens:cleanup-refresh')->daily()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily()->withoutOverlapping();

// Xóa file ghi âm đã hết thời hạn lưu (SPEAKING_AUDIO_RETENTION_DAYS).
Schedule::command('speaking-audio:prune')->dailyAt('02:00')->withoutOverlapping();
