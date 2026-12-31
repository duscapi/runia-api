<?php
namespace Tests\Feature;
use App\Services\PrivateBundle;
use Illuminate\Foundation\Testing\{RefreshDatabase, RefreshDatabaseState};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;
class AppReleaseTest extends TestCase
{
    use RefreshDatabase;
    private array $files = [];
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test') throw new \RuntimeException('Tests require runia_control_test.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config(['runia.public_downloads' => ['cajita'], 'app.url' => 'https://runia.test']);
        foreach (['cajita' => 'Cajita', 'otro' => 'Otro'] as $code => $name) DB::table('catalog.products')->insert(['id' => (string) Str::uuid(), 'code' => $code, 'name' => $name]);
    }
    protected function tearDown(): void { foreach ($this->files as $f) @unlink($f); parent::tearDown(); }
    private function publish(string $product, string $version, array $inside, string $at, ?string $notes = null): string
    {
        $path = PrivateBundle::path($id = (string) Str::uuid());
        if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        $zip = new ZipArchive; $zip->open($path, ZipArchive::CREATE); foreach ($inside as $name) $zip->addFromString($name, $version.$id); $zip->close();
        $this->files[] = $path; $sha = hash_file('sha256', $path);
        DB::table('distribution.releases')->insert(['id' => $id, 'product_id' => DB::table('catalog.products')->where('code', $product)->value('id'), 'version' => $version, 'notes' => $notes, 'sha256' => $sha]);
        DB::table('distribution.artifacts')->insert(['release_id' => $id, 'sha256' => $sha, 'size_bytes' => filesize($path), 'created_at' => $at]);
        return $id;
    }
    private const APK = ['AndroidManifest.xml', 'classes.dex'];

    public function test_offers_the_latest_app_of_each_platform(): void
    {
        $this->publish('cajita', '1.45.1', self::APK, '2026-12-01');
        $android = $this->publish('cajita', '1.45.2', self::APK, '2026-12-02', 'Ícono nuevo');
        $this->publish('cajita', '1.45.2-windows', ['Cajita/Cajita.exe', 'Cajita/data/app.so'], '2026-12-03');
        $r = $this->getJson('/api/v1/app/releases?product=cajita')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame(['1.45.2', 'Ícono nuevo', 'https://runia.test/api/v1/app/download?product=cajita&platform=android'], [$r['latest']['android']['version'], $r['latest']['android']['notes'], $r['latest']['android']['url']]);
        $this->assertSame(['1.45.2', 3], [$r['latest']['windows']['version'], count($r['history'])]);
        $this->assertArrayNotHasKey('path', $r['latest']['android']);
        $file = $this->get('/api/v1/app/download?product=cajita&platform=android')->assertOk()->assertHeader('Content-Type', 'application/vnd.android.package-archive')->assertDownload('cajita-1.45.2.apk');
        $this->assertSame(PrivateBundle::path($android), $file->baseResponse->getFile()->getPathname());
        $this->get('/api/v1/app/download?product=cajita&platform=windows')->assertDownload('cajita-1.45.2.zip');
        // Withdrawn in the panel: the previous one comes back.
        DB::table('distribution.artifacts')->where('release_id', $android)->update(['withdrawn_at' => now()]);
        $this->assertSame('1.45.1', $this->getJson('/api/v1/app/releases?product=cajita')['latest']['android']['version']);
    }
    public function test_private_software_is_never_offered(): void
    {
        $this->publish('cajita', '9.0', ['app/index.php', 'README.md', 'a/b/tool.exe'], '2026-12-05');
        $this->publish('otro', '1.0', self::APK, '2026-12-05');
        $lost = $this->publish('cajita', '9.1', self::APK, '2026-12-06'); unlink(PrivateBundle::path($lost));
        foreach (['cajita', 'otro'] as $product) {
            $this->getJson('/api/v1/app/releases?product='.$product)->assertOk()->assertExactJson(['latest' => [], 'history' => []]);
            $this->getJson('/api/v1/app/download?platform=android&product='.$product)->assertNotFound();
        }
        $this->getJson('/api/v1/app/download?product=cajita&platform=../x')->assertUnprocessable();
    }
    public function test_rename_keeps_the_product_and_frees_the_code(): void
    {
        $id = DB::table('catalog.products')->where('code', 'cajita')->value('id');
        DB::table('catalog.products')->where('id', $id)->update(['code' => 'cajazo', 'name' => 'Cajazo']);
        DB::table('catalog.products')->insert(['id' => $empty = (string) Str::uuid(), 'code' => 'cajita', 'name' => 'Cajita']);
        $migration = require database_path('migrations/2026_12_29_200000_rename_cajita_product.php');
        $migration->up(); $migration->up();
        $this->assertSame($id, DB::table('catalog.products')->where('code', 'cajita')->value('id'));
        $this->assertStringStartsWith('cajita-', DB::table('catalog.products')->where('id', $empty)->value('code'));
        $this->assertFalse(DB::table('catalog.products')->where('code', 'cajazo')->exists());
    }
}
