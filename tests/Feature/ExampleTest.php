<?php
namespace Tests\Feature;
use Tests\TestCase;
class ExampleTest extends TestCase
{
    public function test_root_is_json_and_has_no_login_view(): void
    {
        $this->getJson('/')->assertOk()->assertJsonPath('service','Runia Control');
        $this->getJson('/api')->assertOk()->assertJsonPath('version','v1');
        $this->get('/login')->assertNotFound();
    }
    public function test_health_endpoint(): void
    {
        $this->get('/up')->assertOk();
    }
    public function test_documentation_is_available_locally_without_login(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        config(['runia.docs_enabled'=>true]);
        $this->withServerVariables(['REMOTE_ADDR'=>'127.0.0.1'])->get('/docs')->assertOk();
        $this->get('/docs/openapi.json')->assertOk();
        config(['runia.docs_enabled'=>false]);
        $this->get('/docs')->assertNotFound();
    }
    public function test_documentation_is_disabled_outside_local(): void
    {
        config(['runia.docs_enabled'=>true]);
        $this->get('/docs')->assertNotFound();
        $this->get('/docs/openapi.json')->assertNotFound();
    }
}
