<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

/**
 * Chương 4: ở production mọi URL do Laravel sinh ra phải là HTTPS,
 * vì bản Android release chặn cleartext HTTP.
 */
class HttpsEnforcementTest extends TestCase
{
    private function bootProviderIn(string $environment): void
    {
        $this->app->detectEnvironment(fn () => $environment);
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_production_generates_https_urls(): void
    {
        $this->bootProviderIn('production');

        $this->assertStringStartsWith('https://', url('/api/admin/auth/login'));
    }

    public function test_production_audio_download_link_is_https(): void
    {
        $this->bootProviderIn('production');

        $this->assertStringStartsWith(
            'https://',
            route('speaking-assessments.audio', '7b0f3c9e-1d2a-4c55-9f61-2f7a8e0d4b11')
        );
    }

    public function test_local_environment_keeps_http_for_development(): void
    {
        config(['app.url' => 'http://localhost']);
        url()->forceRootUrl('http://localhost');
        $this->bootProviderIn('local');

        $this->assertStringStartsWith('http://', url('/api/admin/auth/login'));
    }
}
