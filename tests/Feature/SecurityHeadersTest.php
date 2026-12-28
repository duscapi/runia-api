<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
class SecurityHeadersTest extends TestCase
{
    public function test_debug_mode_does_not_disclose_unexpected_api_errors(): void
    {
        config(['app.debug'=>true]);
        Route::get('/api/security-test-error', function () { throw new \RuntimeException('sensitive-internal-test-value'); });
        $response=$this->getJson('/api/security-test-error')->assertStatus(500)->assertExactJson(['message'=>'Error interno del servidor. Revisa el registro de Laravel.']);
        $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options','nosniff');
    }
    public function test_production_admin_network_is_fail_closed_without_restricting_public_routes(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['runia.admin_cidrs'=>[]]);
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.10'])->getJson('/api/v1/admin/me')->assertForbidden();
        $this->getJson('/sanctum/csrf-cookie')->assertForbidden();
        $this->getJson('/api')->assertOk();
        config(['runia.admin_cidrs'=>['0.0.0.0/0']]);
        $this->getJson('/api/v1/admin/me')->assertForbidden();
        config(['runia.admin_cidrs'=>['192.0.2.10/32']]);
        // Use a route without DB dependencies to verify the network middleware itself.
        Route::get('/api/v1/admin/network-test',fn()=>response()->json(['ok'=>true]));
        $this->getJson('/api/v1/admin/network-test')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.11'])->getJson('/api/v1/admin/network-test')->assertForbidden();
    }
    public function test_security_headers_are_present_on_api_and_404(): void
    {
        $this->getJson('/api')->assertOk()->assertHeader('X-Frame-Options','DENY')->assertHeader('Referrer-Policy','no-referrer');
        $response=$this->getJson('/api/nonexistent')->assertNotFound()->assertJsonMissingPath('trace');
        $this->assertStringContainsString('no-store',(string)$response->headers->get('Cache-Control'));
    }
}
