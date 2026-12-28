<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ListQueryTest extends TestCase
{
    use RefreshDatabase;
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test' || DB::selectOne('select current_database() as name')->name !== 'runia_control_test') {
            throw new \RuntimeException('Tests require an isolated PostgreSQL database named runia_control_test.');
        }
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    public function test_list_search_sort_pagination_and_dates(): void
    {
        $owner=User::factory()->create(); $owner->is_owner=true; $owner->save();
        $this->actingAs($owner,'web')->withSession(['runia.owner_session'=>\App\Services\OwnerSecurity::register($owner->id,request()),'runia.authenticated_at'=>time(),'runia.password_fingerprint'=>hash('sha256',$owner->password)]);
        foreach (['Alfa','Beta','Café 100%','Café 1000'] as $name) DB::table('core.customers')->insert(['id'=>(string)Str::uuid(),'name'=>$name,'created_at'=>'2026-01-15 12:00:00+00']);
        $url='/api/v1/admin/customers';
        $this->getJson($url.'?per_page=2&page=2&sort=name&direction=asc')->assertOk()->assertJsonPath('total',4)->assertJsonPath('current_page',2)->assertJsonCount(2,'data');
        $this->getJson($url.'?q='.rawurlencode('100%'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.name','Café 100%');
        $this->getJson($url.'?q=beta&per_page=1')->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.name','Beta');
        $this->getJson($url.'?from='.rawurlencode('2026-01-16T00:00:00Z'))->assertOk()->assertJsonPath('total',0);
        $this->getJson($url.'?until='.rawurlencode('2026-01-16T00:00:00Z'))->assertOk()->assertJsonPath('total',4);
        $this->getJson($url.'?sort=key_hash')->assertUnprocessable();
        $this->getJson($url.'?per_page=101')->assertUnprocessable();
        $this->getJson('/api/v1/admin/sales?sort=total_minor&direction=asc&deployment=local')->assertOk()->assertJsonPath('total',0);
    }
}
