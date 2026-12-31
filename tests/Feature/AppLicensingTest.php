<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{ActivationKey, AppLicenses, LeaseSigner, LicenseIssuer};
use Illuminate\Foundation\Testing\{RefreshDatabase, RefreshDatabaseState};
use Illuminate\Support\Facades\{Artisan, Cache, DB, Http};
use Illuminate\Support\Str;
use Tests\TestCase;
class AppLicensingTest extends TestCase
{
    use RefreshDatabase;
    private string $keyFile;
    private bool $autoconfirm = false;
    protected function beforeRefreshingDatabase(): void
    {
        if (!app()->environment('testing') || DB::connection()->getDatabaseName() !== 'runia_control_test') throw new \RuntimeException('Tests require runia_control_test.');
        if (!RefreshDatabaseState::$migrated) DB::unprepared('DROP SCHEMA IF EXISTS security, distribution, billing, licensing, catalog, core CASCADE');
    }
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->keyFile = tempnam(sys_get_temp_dir(), 'runia'); chmod($this->keyFile, 0600);
        file_put_contents($this->keyFile, base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
        config(['runia.signing_key_path' => $this->keyFile]);
        $this->assertSame(0, Artisan::call('runia:app', ['code' => 'cajita', 'name' => 'Cajita', '--prefix' => 'CAJA']));
    }
    protected function tearDown(): void { @unlink($this->keyFile); parent::tearDown(); }
    /** A phone: its installation key and hardware. */
    private function phone(string $hardware): array
    {
        $pair = sodium_crypto_sign_keypair();
        return ['id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair), 'public' => LeaseSigner::base64url(sodium_crypto_sign_publickey($pair)), 'device' => hash('sha256', $hardware)];
    }
    private function ask(array $phone, string $action, array $extra, int $shift = 0)
    {
        $d = $extra + ['product' => 'cajita', 'client_id' => $phone['id'], 'public_key' => $phone['public'], 'device' => $phone['device'], 'timestamp' => time() + $shift];
        $subject = $action === 'account' ? hash('sha256', implode("\n", [$d['business'] ?? '', $d['replace'] ?? '', ($d['asked'] ?? false) ? '1' : '0', $d['session']]))
            : ($action === 'check' ? $d['installation_id'] : hash('sha256', implode("\n", [$d['email'] ?? '', $d['business'] ?? '', $action === 'trial' ? $d['name'] : $d['key'], ...(isset($d['session']) ? [$d['session']] : [])])));
        $d['signature'] = LeaseSigner::base64url(sodium_crypto_sign_detached(AppLicenses::message('/api/v1/app/'.$action, $d, $subject), $phone['secret']));
        return $this->postJson('/api/v1/app/'.$action, $d);
    }
    private function claims($response): array
    {
        [$h, $p, $s] = explode('.', $response->assertOk()->json('lease'));
        $public = sodium_crypto_sign_publickey_from_secretkey(base64_decode(file_get_contents($this->keyFile)));
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode(strtr($s, '-_', '+/')), "$h.$p", $public));
        return json_decode(base64_decode(strtr($p, '-_', '+/')), true);
    }
    private function sell(string $customer, int $phones = 2): array
    {
        $product = DB::table('catalog.products')->where('code', 'cajita')->value('id');
        DB::table('catalog.plans')->insertOrIgnore(['id' => (string) Str::uuid(), 'product_id' => $product, 'code' => 'mensual', 'name' => 'Mensual', 'deployment' => 'local']);
        $plan = DB::table('catalog.plans')->where('code', 'mensual')->value('id');
        $number = (int) DB::table('catalog.plan_versions')->where('plan_id', $plan)->max('version') + 1;
        DB::table('catalog.plan_versions')->insert(['id' => $version = (string) Str::uuid(), 'plan_id' => $plan, 'version' => $number, 'price_minor' => 2000, 'currency' => 'PEN', 'billing_cycle' => 'monthly', 'max_installations' => $phones]);
        return app(LicenseIssuer::class)->issue(['customer_id' => $customer, 'plan_version_id' => $version, 'expires_at' => now()->addMonth()->toIso8601String()], null);
    }

    public function test_trial_starts_alone_and_is_not_repeated(): void
    {
        $rosa = ['name' => 'Bodega Rosa', 'email' => 'rosa@example.test', 'business' => (string) Str::uuid()];
        $phone = $this->phone('samsung-1');
        $first = $this->claims($this->ask($phone, 'trial', $rosa));
        $this->assertSame(['active', true, 'app', 'cajita'], [$first['status'], $first['trial'], $first['purpose'], $first['aud']]);
        $this->assertEqualsWithDelta(time() + 15 * 86400, $first['license_expires_at'], 5);
        $this->assertEqualsWithDelta(time() + 15 * 86400, $first['exp'], 5);
        $this->assertDatabaseHas('core.customers', ['name' => 'Bodega Rosa', 'email' => 'rosa@example.test']);
        // Reinstalled with another email and business: the phone remembers.
        $again = $this->claims($this->ask($this->phone('samsung-1'), 'trial', ['name' => 'Otra', 'email' => 'otra@example.test', 'business' => (string) Str::uuid()]));
        $this->assertSame([$first['sub'], $first['license_expires_at']], [$again['sub'], $again['license_expires_at']]);
        // Another phone with the restored business, and another with the same email.
        $this->assertSame($first['sub'], $this->claims($this->ask($this->phone('samsung-2'), 'trial', ['name' => 'X', 'business' => $rosa['business']]))['sub']);
        // The trial moves to a third phone with the same end; the oldest one gives up its place.
        $third = $this->claims($this->ask($this->phone('samsung-3'), 'trial', ['name' => 'X', 'email' => 'ROSA@example.test']));
        $this->assertSame([$first['sub'], $first['license_expires_at']], [$third['sub'], $third['license_expires_at']]);
        $this->assertSame(2, DB::table('licensing.installations')->where('status', 'active')->count());
        $this->assertSame(1, DB::table('licensing.licenses')->count());
        // Somebody new does get a trial.
        $this->assertNotSame($first['sub'], $this->claims($this->ask($this->phone('motorola'), 'trial', ['name' => 'Luis', 'email' => 'luis@example.test']))['sub']);
        // No plain email is stored among the marks.
        $this->assertStringNotContainsString('rosa', json_encode(DB::table('licensing.app_marks')->get()));
    }
    public function test_expired_and_suspended_are_signed_answers(): void
    {
        $phone = $this->phone('a'); $c = $this->claims($this->ask($phone, 'trial', ['name' => 'Rosa']));
        DB::table('licensing.licenses')->where('id', $c['sub'])->update(['starts_at' => now()->subDays(20), 'expires_at' => now()->subDay()]);
        $this->assertSame('expired', $this->claims($this->ask($phone, 'check', ['installation_id' => $c['installation_id']]))['status']);
        $this->assertSame('expired', $this->claims($this->ask($this->phone('a'), 'trial', ['name' => 'Rosa']))['status']);
        DB::table('licensing.licenses')->update(['status' => 'suspended', 'expires_at' => now()->addYear()]);
        $this->assertSame('suspended', $this->claims($this->ask($this->phone('a'), 'trial', ['name' => 'Rosa']))['status']);
    }
    public function test_short_key_moves_the_phone_from_trial_to_paid(): void
    {
        $email = 'rosa@example.test'; $phone = $this->phone('a');
        $trial = $this->claims($this->ask($phone, 'trial', ['name' => 'Rosa', 'email' => $email]));
        $sold = $this->sell(DB::table('core.customers')->value('id'));
        $key = $sold['activation_key'];
        $this->assertMatchesRegularExpression('/^CAJA(-[2-9A-HJKMNP-TV-Z]{4}){3}$/D', $key);
        $typed = strtolower(str_replace('-', ' ', $key));
        $paid = $this->claims($this->ask($phone, 'activate', ['key' => $typed, 'email' => $email]));
        $this->assertSame([$sold['license']->id, false, 'mensual'], [$paid['sub'], $paid['trial'], $paid['plan']]);
        $this->assertSame('revoked', DB::table('licensing.installations')->where('id', $trial['installation_id'])->value('status'));
        // Reinstalling on the same phone recovers the paid licence without typing anything.
        $this->assertSame($paid['sub'], $this->claims($this->ask($this->phone('a'), 'trial', ['name' => 'Rosa']))['sub']);
        // Knowing the email is not enough on another phone; the key is.
        $other = $this->phone('b');
        $this->ask($other, 'trial', ['name' => 'Rosa', 'email' => $email])->assertStatus(409)->assertJsonPath('code', 'needs_key');
        $this->claims($this->ask($other, 'activate', ['key' => $key]));
        $this->ask($this->phone('c'), 'activate', ['key' => $key])->assertStatus(409)->assertJsonPath('code', 'seats');
        // The owner withdraws a phone and its place is free.
        DB::table('licensing.installations')->where('hardware_digest', $other['device'])->update(['status' => 'revoked']);
        $this->claims($this->ask($this->phone('c'), 'activate', ['key' => $key]));
        $revoked = DB::table('licensing.installations')->where('client_id', $other['id'])->value('id');
        $this->ask($other, 'check', ['installation_id' => $revoked])->assertStatus(403)->assertJsonPath('code', 'installation');
        // A phone withdrawn in the panel does not come back by itself, even with a free place.
        $gone = DB::table('licensing.installations')->where('hardware_digest', hash('sha256', 'a'))->where('status', 'active')->value('id');
        $owner = User::factory()->create(['email' => 'owner@example.test']); $owner->is_owner = true; $owner->save();
        $this->actingAs($owner, 'web')->withSession(['runia.owner_session' => \App\Services\OwnerSecurity::register($owner->id, request()), 'runia.authenticated_at' => time(), 'runia.password_fingerprint' => hash('sha256', $owner->password)]);
        $this->postJson("/api/v1/admin/installations/{$gone}/revoke")->assertNoContent();
        $this->ask($this->phone('a'), 'trial', ['name' => 'Rosa'])->assertStatus(409)->assertJsonPath('code', 'needs_key');
        $this->claims($this->ask($this->phone('a'), 'activate', ['key' => $key]));
        // A renewal reaches the phone by itself.
        DB::table('licensing.licenses')->where('id', $paid['sub'])->update(['expires_at' => now()->addMonths(2)]);
        $now = DB::table('licensing.installations')->where('hardware_digest', hash('sha256', 'a'))->where('status', 'active')->first();
        $this->assertNotNull($now);
    }
    public function test_days_used_without_internet_are_discounted(): void
    {
        $left = fn (string $phone, int $used) => $this->claims($this->ask($this->phone($phone), 'trial', ['name' => $phone, 'business' => (string) Str::uuid(), 'used_seconds' => $used]))['license_expires_at'] - time();
        $this->assertEqualsWithDelta(11 * 86400, $left('uno', 4 * 86400), 5);
        $this->assertEqualsWithDelta(60, $left('dos', 40 * 86400), 5);
        $this->ask($this->phone('tres'), 'trial', ['name' => 'tres', 'used_seconds' => -5])->assertStatus(422);
    }
    public function test_on_demand_mode_needs_no_scheduler(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/health')->assertStatus(503);
        config(['runia.on_demand' => true]);
        $this->getJson('/api/v1/health')->assertOk();
        $synced = fn () => DB::table('security.notification_preferences')->where('id', 1)->value('synced_at');
        $before = $synced();
        $this->ask($this->phone('uno'), 'trial', ['name' => 'Rosa']);
        $this->assertNotSame($before, $first = $synced());
        $this->assertSame(1, DB::table('security.notifications')->where('type', 'installation_activated')->count());
        $this->getJson('/api/v1/app/plans?product=cajita')->assertOk();
        $this->assertSame($first, $synced()); // At most once a minute.
        config(['runia.on_demand' => false]); \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/app/plans?product=cajita')->assertOk();
        $this->assertSame($first, $synced());
    }
    public function test_plans_come_from_the_panel(): void
    {
        $ask = fn (string $product = 'cajita') => $this->getJson('/api/v1/app/plans?product='.$product);
        $ask()->assertOk()->assertExactJson(['plans' => []]); // The trial is not for sale.
        $product = DB::table('catalog.products')->where('code', 'cajita')->value('id');
        foreach ([['copia', 'Copia en la nube', 'boolean'], ['fotos', 'Fotos en la nube', 'boolean'], ['productos', 'Productos', 'limit']] as [$code, $name, $kind]) {
            DB::table('catalog.features')->insert(['id' => (string) Str::uuid(), 'product_id' => $product, 'code' => $code, 'name' => $name, 'kind' => $kind]);
        }
        $publish = function (string $code, string $name, int $price, string $cycle, array $has, int $version = 1) use ($product) {
            DB::table('catalog.plans')->insertOrIgnore(['id' => (string) Str::uuid(), 'product_id' => $product, 'code' => $code, 'name' => $name, 'deployment' => 'local']);
            DB::table('catalog.plan_versions')->insert(['id' => (string) Str::uuid(), 'plan_id' => DB::table('catalog.plans')->where('code', $code)->value('id'), 'version' => $version,
                'price_minor' => $price, 'currency' => 'PEN', 'billing_cycle' => $cycle, 'max_installations' => 2, 'entitlements' => json_encode((object) $has)]);
        };
        $publish('anual', 'Anual', 20000, 'yearly', ['copia' => true]);
        $publish('mensual', 'Mensual', 1500, 'monthly', []);
        $publish('mensual', 'Mensual', 2000, 'monthly', ['copia' => true, 'fotos' => false, 'productos' => 500], 2);
        $plans = $ask()->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json('plans');
        $this->assertSame(['mensual', 'anual'], array_column($plans, 'code'));
        $this->assertSame(['code' => 'mensual', 'name' => 'Mensual', 'price_minor' => 2000, 'currency' => 'PEN', 'cycle' => 'monthly', 'devices' => 2, 'features' => ['Copia en la nube', 'Productos: 500']], $plans[0]);
        DB::table('catalog.plans')->where('code', 'anual')->update(['status' => 'archived']);
        $this->assertCount(1, $ask()->json('plans'));
        $ask('otro')->assertStatus(404)->assertJsonPath('code', 'product');
    }
    public function test_bad_keys_signatures_and_clocks(): void
    {
        $phone = $this->phone('a');
        foreach (['', 'CAJA-0000-0000-0000', 'CAJA-2222-2222-2222', 'runia_lic_'.str_repeat('a', 30)] as $key) {
            $r = $this->ask($phone, 'activate', ['key' => $key]);
            $this->assertContains($r->status(), [404, 422]);
        }
        $this->ask($phone, 'trial', ['name' => 'Rosa'], -3600)->assertStatus(401)->assertJsonPath('code', 'clock')->assertJsonStructure(['server_time']);
        $thief = $this->phone('b'); $thief['public'] = $phone['public'];
        $this->ask($thief, 'trial', ['name' => 'Rosa'])->assertStatus(401)->assertJsonPath('code', 'signature');
        $c = $this->claims($this->ask($phone, 'trial', ['name' => 'Rosa']));
        $this->ask($this->phone('a'), 'check', ['installation_id' => $c['installation_id']])->assertStatus(403);
        $this->ask($phone, 'trial', ['name' => 'Rosa', 'product' => 'otro'])->assertStatus(404)->assertJsonPath('code', 'product');
        $this->assertSame('CAJA-2345-6789-ABCD', ActivationKey::normalize(' caja 2345-6789 abcd', 'CAJA'));
        $this->assertSame('CAJA-2345-6789-ABCD', ActivationKey::normalize('23456789abcd', 'CAJA'));
    }
    public function test_servers_keep_their_protocol_and_browser_access_is_limited(): void
    {
        // A product without app settings still receives long keys and has no trial.
        DB::table('catalog.products')->insert(['id' => $p = (string) Str::uuid(), 'code' => 'tavo', 'name' => 'TAVO']);
        DB::table('catalog.plans')->insert(['id' => $plan = (string) Str::uuid(), 'product_id' => $p, 'code' => 'unico', 'name' => 'Único', 'deployment' => 'local']);
        DB::table('catalog.plan_versions')->insert(['id' => $v = (string) Str::uuid(), 'plan_id' => $plan, 'version' => 1, 'price_minor' => 1, 'currency' => 'PEN', 'billing_cycle' => 'once', 'max_installations' => 1]);
        $this->assertStringStartsWith('runia_lic_', ActivationKey::forVersion($v));
        $this->call('OPTIONS', '/api/v1/app/check')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->call('OPTIONS', '/api/v1/admin/login', server: ['HTTP_ORIGIN' => 'https://x.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])->assertHeaderMissing('Access-Control-Allow-Origin');
        // Repeating the command changes the settings without duplicating anything or losing who already had a trial.
        $key = DB::table('catalog.app_settings')->value('marks_key');
        $this->assertSame(0, Artisan::call('runia:app', ['code' => 'cajita', 'name' => 'Cajita', '--prefix' => 'CAJA', '--trial-days' => 30, '--devices' => 3]));
        $this->assertSame([1, 30, $key], [DB::table('catalog.app_settings')->count(), DB::table('catalog.app_settings')->value('trial_days'), DB::table('catalog.app_settings')->value('marks_key')]);
        // A phone that spent days offline is not an alert.
        $phone = $this->phone('z'); $this->claims($this->ask($phone, 'trial', ['name' => 'Rosa']));
        DB::table('licensing.installations')->update(['last_seen_at' => now()->subDays(3)]);
        app(\App\Services\NotificationCenter::class)->sync();
        $this->assertSame(0, DB::table('security.notifications')->where('type', 'installation_stale')->count());
    }

    /** Supabase answers: the session "s:rosa@…" belongs to that email. */
    private function accounts(bool $autoconfirm = false): void
    {
        Cache::flush();
        $this->autoconfirm = $autoconfirm;
        config(['runia.accounts' => ['url' => 'https://accounts.test', 'key' => 'public']]);
        Http::fake(['accounts.test/auth/v1/settings' => fn () => Http::response(['mailer_autoconfirm' => $this->autoconfirm]),
            'accounts.test/auth/v1/user' => function ($request) {
                [$kind, $email] = explode(':', substr($request->header('Authorization')[0], 7).':', 3);
                return match ($kind) {
                    's' => Http::response(['email' => $email, 'email_confirmed_at' => '2026-12-01T00:00:00Z', 'identities' => [['provider' => 'email', 'identity_data' => ['email' => $email]]]]),
                    'g' => Http::response(['email' => $email, 'email_confirmed_at' => '2026-12-01T00:00:00Z', 'identities' => [['provider' => 'google', 'identity_data' => ['email' => $email, 'email_verified' => true]]]]),
                    'new' => Http::response(['email' => $email, 'email_confirmed_at' => null, 'identities' => []]),
                    'down' => Http::response('x', 500),
                    default => Http::response(['msg' => 'bad'], 401),
                };
            }]);
    }
    public function test_the_plan_follows_the_email_without_a_key(): void
    {
        $this->accounts();
        $phone = $this->phone('a'); $session = ['session' => 's:Rosa@example.test'];
        // Began as a guest: signing in tells the panel who they are.
        $trial = $this->claims($this->ask($phone, 'trial', ['name' => 'Bodega Rosa']));
        $this->ask($phone, 'account', $session)->assertStatus(404)->assertJsonPath('code', 'no_plan');
        $customer = DB::table('core.customers')->where('email', 'rosa@example.test')->value('id');
        $this->assertNotNull($customer);
        // The owner sells to that customer and the phone finds it alone.
        $sold = $this->sell($customer, 1);
        $answer = $this->ask($phone, 'account', $session)->assertJsonPath('linked', true);
        $paid = $this->claims($answer);
        $this->assertSame([$sold['license']->id, false, 'active'], [$paid['sub'], $paid['trial'], $paid['status']]);
        $this->assertSame('revoked', DB::table('licensing.installations')->where('id', $trial['installation_id'])->value('status'));
        $this->assertSame($paid['installation_id'], $this->claims($this->ask($phone, 'account', $session))['installation_id']);
        // New phone: the plan has one place. The person chooses which phone leaves.
        $new = $this->phone('b');
        $full = $this->ask($new, 'account', $session)->assertStatus(409)->assertJsonPath('code', 'seats');
        $this->assertSame([$paid['installation_id']], array_column($full->json('devices'), 'id'));
        $this->ask($new, 'account', $session + ['replace' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('code', 'seats');
        $this->assertSame($paid['sub'], $this->claims($this->ask($new, 'account', $session + ['replace' => $paid['installation_id'], 'asked' => true]))['sub']);
        // The old phone finds out and does not return by itself.
        $this->ask($phone, 'check', ['installation_id' => $paid['installation_id']])->assertStatus(403)->assertJsonPath('code', 'installation');
        $this->ask($phone, 'account', $session)->assertStatus(403)->assertJsonPath('code', 'installation');
        $this->ask($phone, 'account', $session + ['asked' => true])->assertStatus(409)->assertJsonPath('code', 'seats');
        // Not a plan to pass around.
        for ($i = 1; $i < AppLicenses::REPLACEMENTS; $i++) {
            $place = DB::table('licensing.installations')->where('license_id', $paid['sub'])->where('status', 'active')->value('id');
            $this->claims($this->ask($this->phone("n$i"), 'account', $session + ['replace' => $place, 'asked' => true]));
        }
        $place = DB::table('licensing.installations')->where('license_id', $paid['sub'])->where('status', 'active')->value('id');
        $this->ask($this->phone('z'), 'account', $session + ['replace' => $place, 'asked' => true])->assertStatus(409)->assertJsonPath('code', 'changes');
    }
    public function test_only_a_proved_email_opens_a_plan(): void
    {
        $this->accounts();
        DB::table('core.customers')->insert(['id' => $id = (string) Str::uuid(), 'name' => 'Rosa', 'email' => 'Rosa@Example.test']);
        $sold = $this->sell($id);
        foreach (['bad' => [401, 'session'], 'new:rosa@example.test' => [403, 'unverified'], 'down' => [424, 'accounts'], 's:luis@example.test' => [404, 'no_plan']] as $session => [$status, $code])
            $this->ask($this->phone('x'), 'account', ['session' => $session])->assertStatus($status)->assertJsonPath('code', $code);
        // Somebody else's trial that merely claims the email gets nothing.
        $this->assertTrue($this->claims($this->ask($this->phone('x'), 'trial', ['name' => 'Falso', 'email' => 'rosa@example.test']))['trial']);
        // Without email confirmation in Supabase, only Google proves it.
        $this->accounts(true);
        $this->ask($this->phone('y'), 'account', ['session' => 's:rosa@example.test'])->assertStatus(403)->assertJsonPath('code', 'unverified');
        $this->assertSame($sold['license']->id, $this->claims($this->ask($this->phone('y'), 'account', ['session' => 'g:rosa@example.test']))['sub']);
        // Expired and withdrawn plans are explained.
        DB::table('licensing.licenses')->where('id', $sold['license']->id)->update(['starts_at' => now()->subYear(), 'expires_at' => now()->subDay()]);
        $this->ask($this->phone('w'), 'account', ['session' => 'g:rosa@example.test'])->assertStatus(403)->assertJsonPath('code', 'expired');
        config(['runia.accounts' => ['url' => '', 'key' => '']]);
        $this->ask($this->phone('w'), 'account', ['session' => 'g:rosa@example.test'])->assertStatus(424)->assertJsonPath('code', 'accounts');
        // The session leaves no trace.
        $this->assertStringNotContainsString('g:rosa', json_encode(DB::table('security.audit_logs')->get()));
    }
    public function test_a_key_joins_the_account_that_types_it(): void
    {
        $this->accounts();
        DB::table('core.customers')->insert(['id' => $id = (string) Str::uuid(), 'name' => 'Sin correo']);
        $sold = $this->sell($id, 3); $key = $sold['activation_key']; $rosa = ['session' => 's:rosa@example.test'];
        $this->ask($a = $this->phone('a'), 'activate', ['key' => $key] + $rosa)->assertOk()->assertJsonPath('linked', true);
        $this->assertSame($sold['license']->id, $this->claims($this->ask($this->phone('b'), 'account', $rosa))['sub']);
        // An employee signing in on the shop's phone keeps working but does not take the plan home.
        $this->ask($a, 'account', ['session' => 's:luis@example.test'])->assertOk()->assertJsonPath('linked', false);
        $this->ask($this->phone('casa'), 'account', ['session' => 's:luis@example.test'])->assertStatus(404);
        // The key still works when the accounts service is down.
        $this->ask($this->phone('c'), 'activate', ['key' => $key, 'session' => 'down'])->assertOk()->assertJsonPath('linked', false);
        // A new key closes what was joined with the old one.
        $owner = User::factory()->create(['email' => 'owner@example.test']); $owner->is_owner = true; $owner->save();
        $this->actingAs($owner, 'web')->withSession(['runia.owner_session' => \App\Services\OwnerSecurity::register($owner->id, request()), 'runia.authenticated_at' => time(), 'runia.password_fingerprint' => hash('sha256', $owner->password)]);
        $place = DB::table('licensing.installations')->where('client_id', $a['id'])->value('id');
        $this->postJson("/api/v1/admin/installations/{$place}/transfer", ['password' => 'password', 'reason' => 'x'])->assertOk();
        $this->ask($this->phone('d'), 'account', $rosa)->assertStatus(404)->assertJsonPath('code', 'no_plan');
    }
    public function test_a_trial_upgraded_in_the_panel_also_follows_the_email(): void
    {
        $this->accounts(); $rosa = ['session' => 's:rosa@example.test']; $phone = $this->phone('a');
        $trial = $this->claims($this->ask($phone, 'trial', ['name' => 'Rosa', 'email' => 'rosa@example.test']));
        $customer = DB::table('core.customers')->where('email', 'rosa@example.test')->value('id');
        $version = DB::table('catalog.plan_versions')->where('id', DB::table('licensing.licenses')->where('id', $this->sell($customer, 1)['license']->id)->value('plan_version_id'))->first();
        DB::table('licensing.licenses')->where('plan_version_id', $version->id)->update(['status' => 'revoked']);
        $owner = User::factory()->create();
        DB::transaction(fn () => \App\Services\PlanUpgrade::apply($trial['sub'], $version, $customer, $owner->id));
        // Same licence and same phone, now paid; another phone enters with the email alone.
        $paid = $this->claims($this->ask($phone, 'account', $rosa));
        $this->assertSame([$trial['sub'], $trial['installation_id'], false], [$paid['sub'], $paid['installation_id'], $paid['trial']]);
        $this->ask($this->phone('b'), 'account', $rosa)->assertStatus(409)->assertJsonPath('code', 'seats');
        $this->assertSame($trial['sub'], $this->claims($this->ask($this->phone('b'), 'account', $rosa + ['replace' => $paid['installation_id'], 'asked' => true]))['sub']);
    }
}
