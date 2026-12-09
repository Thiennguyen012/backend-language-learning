<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Hạn mức theo ngày cho từng người dùng
    |--------------------------------------------------------------------------
    |
    | Áp dụng cho các thao tác tốn kém (gọi dịch vụ chấm điểm bên ngoài).
    | Khác rate limit (giới hạn tốc độ), quota giới hạn tổng lượng trong một ngày.
    | Đặt 0 để tắt quota cho loại thao tác đó.
    |
    */

    'daily' => [
        'pronunciation' => (int) env('QUOTA_PRONUNCIATION_DAILY', 50),
        'speaking_level' => (int) env('QUOTA_SPEAKING_LEVEL_DAILY', 10),
    ],
];
