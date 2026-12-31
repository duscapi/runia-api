<?php
namespace App\Services;
use App\Exceptions\AppRejected;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
/** Licensing for phone apps. Protocol: docs/INTEGRACION-APPS.md. The caller owns the transaction. */
final class AppLicenses
{
    public const WINDOW = 300;
    /** Phones that an account can replace by itself in 30 days. */
    public const REPLACEMENTS = 4;
    public function __construct(private LeaseSigner $signer, private LicenseIssuer $issuer) {}

    public static function message(string $path, array $d, string $subject): string
    {
        return implode("\n", ['runia-app-v1', 'POST', $path, $d['product'], strtolower($d['client_id']), $d['public_key'], $d['device'], $subject, (string) $d['timestamp']]);
    }
    /** Proves that the caller owns the installation key and that the request is recent. */
    public static function prove(string $path, array $d, string $subject): void
    {
        if (abs(time() - (int) $d['timestamp']) > self::WINDOW) throw new AppRejected('clock', 'La hora del celular no es correcta.', 401);
        if (!InstallationProof::verify($d['public_key'], $d['signature'], self::message($path, $d, $subject))) throw new AppRejected('signature', 'Solicitud no válida.', 401);
    }
    public function settings(string $product): object
    {
        $row = DB::table('catalog.app_settings as a')->join('catalog.products as p', 'p.id', '=', 'a.product_id')
            ->where('p.code', $product)->where('p.status', 'active')->select('a.*', 'p.code')->first();
        return $row ?? throw new AppRejected('product', 'Esta aplicación no está disponible.', 404);
    }
    /** Active paid plans in their latest version, cheapest first. Archiving a plan takes it off the list. */
    public function plans(string $product): array
    {
        $app = $this->settings($product);
        $names = DB::table('catalog.features')->where('product_id', $app->product_id)->orderBy('created_at')->orderBy('code')->get();
        return DB::table('catalog.plans as p')->join('catalog.plan_versions as v', 'v.plan_id', '=', 'p.id')
            ->where('p.product_id', $app->product_id)->where('p.status', 'active')->where('p.deployment', 'local')->where('v.billing_cycle', '<>', 'trial')
            ->whereRaw('v.version = (SELECT max(x.version) FROM catalog.plan_versions x WHERE x.plan_id = p.id)')
            ->orderBy('v.price_minor')->orderBy('p.name')->select('p.code', 'p.name', 'v.price_minor', 'v.currency', 'v.billing_cycle', 'v.max_installations', 'v.entitlements')->get()
            ->map(function ($p) use ($names) {
                $has = json_decode($p->entitlements, true); $features = [];
                foreach ($names as $f) {
                    $value = $has[$f->code] ?? null;
                    if ($value === true) $features[] = $f->name; elseif (is_int($value)) $features[] = "{$f->name}: {$value}";
                }
                return ['code' => $p->code, 'name' => $p->name, 'price_minor' => (int) $p->price_minor, 'currency' => $p->currency,
                    'cycle' => $p->billing_cycle, 'devices' => (int) $p->max_installations, 'features' => $features];
            })->all();
    }
    /** @return array<string,string> kind => hash */
    private function marks(object $app, array $d): array
    {
        $claims = ['device' => $d['device'], 'email' => strtolower(trim($d['email'] ?? '')), 'business' => strtolower($d['business'] ?? '')];
        $marks = [];
        foreach (array_filter($claims, fn ($v) => $v !== '') as $kind => $value) $marks[$kind] = hash_hmac('sha256', $kind."\0".$value, $app->marks_key);
        return $marks;
    }
    private function remember(string $product, string $license, array $marks): void
    {
        foreach ($marks as $kind => $hash) DB::table('licensing.app_marks')->upsert(
            [['product_id' => $product, 'kind' => $kind, 'hash' => $hash, 'license_id' => $license, 'updated_at' => now()]],
            ['product_id', 'kind', 'hash'], ['license_id', 'updated_at']);
    }
    private function license(string $id): object
    {
        DB::table('licensing.licenses')->where('id', $id)->lockForUpdate()->first();
        return DB::table('licensing.license_summary')->where('id', $id)->first();
    }

    /** Starts the trial, or returns to the one this phone, email or business already began. */
    public function trial(array $d): array
    {
        $app = $this->settings($d['product']);
        $marks = $this->marks($app, $d);
        // Two requests of the same person must not start two trials.
        $locks = array_values($marks); sort($locks);
        foreach ($locks as $hash) DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 0))', ['app:'.$hash]);
        $known = DB::table('licensing.app_marks')->where('product_id', $app->product_id)
            ->where(function ($q) use ($marks) { foreach ($marks as $kind => $hash) $q->orWhere(fn ($w) => $w->where('kind', $kind)->where('hash', $hash)); })
            ->get()->keyBy('kind');
        if ($known->isEmpty()) {
            // The trial may have begun on the phone without Internet: those days count. It can only shorten it.
            $ends = now()->addSeconds(max(60, $app->trial_days * 86400 - (int) ($d['used_seconds'] ?? 0)));
            $customer = (string) Str::uuid();
            DB::table('core.customers')->insert(['id' => $customer, 'name' => $d['name'], 'email' => $d['email'] ?? null]);
            $issued = $this->issuer->issue(['customer_id' => $customer, 'plan_version_id' => $app->trial_version_id, 'expires_at' => $ends->toIso8601String()], null);
            $license = $this->license($issued['license']->id);
            Audit::record('trial.started', $license->id, ['product' => $app->code]);
        } else {
            // The phone knows best; then the business that travels in the backup; then the email.
            $found = $known->get('device') ?? $known->get('business') ?? $known->get('email');
            $license = $this->license($found->license_id);
            $same = DB::table('licensing.installations')->where('license_id', $license->id)->where('hardware_digest', $d['device'])->exists();
            // Email and business are only claims. They never open a paid licence on another phone.
            if ($license->billing_cycle !== 'trial' && !$same) throw new AppRejected('needs_key', 'Este negocio ya tiene una licencia. Escribe tu clave.', 409);
            if ($this->withdrawn($license->id, $d['device'])) throw new AppRejected('needs_key', 'Este equipo fue retirado de la licencia. Escribe tu clave.', 409);
            $marks = array_diff_key($marks, $known->all());
        }
        $this->remember($app->product_id, $license->id, $marks);
        return $this->attach($app, $license, $d);
    }

    /** The owner removed this phone. Being replaced by its own reinstallation does not count. */
    private function withdrawn(string $license, string $device): bool
    {
        // The audit log keeps the exact order of what happened to this phone's installations.
        $last = DB::table('security.audit_logs')->whereIn('action', ['installation.activated', 'installation.revoked', 'installation.transferred'])
            ->whereIn('target_id', DB::table('licensing.installations')->select('id')->where('license_id', $license)->where('hardware_digest', $device))
            ->orderByDesc('id')->value('action');
        return $last !== null && $last !== 'installation.activated';
    }

    /** @param ?string $account the proved email of whoever types the key: from now on it is enough. */
    public function activate(array $d, ?string $account = null): array
    {
        $app = $this->settings($d['product']);
        $key = ActivationKey::normalize($d['key'], $app->key_prefix);
        $id = $key ? DB::table('licensing.licenses')->where('key_hash', hash('sha256', $key))->value('id') : null;
        $license = $id ? $this->license($id) : null;
        if (!$license || $license->product_code !== $app->code) throw new AppRejected('key', 'La clave no es correcta. Revísala y vuelve a intentarlo.', 404);
        $status = $this->status($license);
        if ($status !== 'active') throw new AppRejected($status, $status === 'expired' ? 'Esta clave ya venció.' : 'Esta clave está desactivada.', 403);
        $this->remember($app->product_id, $license->id, $this->marks($app, $d));
        $lease = $this->attach($app, $license, $d);
        if ($account !== null) $this->link($app, $license->id, $account);
        return $lease;
    }

    private function accountMark(object $app, string $email): string { return hash_hmac('sha256', "account\0".$email, $app->marks_key); }
    /** One account per licence: the last key typed decides. */
    private function link(object $app, string $license, string $email): void
    {
        $hash = $this->accountMark($app, $email);
        DB::table('licensing.app_marks')->where('product_id', $app->product_id)->where('kind', 'account')->where('license_id', $license)->where('hash', '<>', $hash)->delete();
        $this->remember($app->product_id, $license, ['account' => $hash]);
    }

    /**
     * The paid licence of a proved email, or null. `replace`: phone that gives up its place.
     * `asked`: the person pressed the button, it is not the daily check.
     */
    public function account(array $d, string $email): ?array
    {
        $app = $this->settings($d['product']);
        $mark = $this->accountMark($app, $email);
        $client = strtolower($d['client_id']);
        $current = DB::table('licensing.installations as i')->join('licensing.license_summary as l', 'l.id', '=', 'i.license_id')->join('core.customers as c', 'c.id', '=', 'l.customer_id')
            ->where('l.product_id', $app->product_id)->where('i.status', 'active')->where('i.client_id', $client)->where('i.public_key', $d['public_key'])->where('i.hardware_digest', $d['device'])
            ->select('l.id', 'l.customer_id', 'l.billing_cycle', 'c.email')->first();
        // Who began as a guest had no email: with it the owner finds them in the panel.
        if ($current && $current->billing_cycle === 'trial' && !trim((string) $current->email))
            DB::table('core.customers')->where('id', $current->customer_id)->update(['email' => $email, 'updated_at' => now()]);
        $linked = DB::table('licensing.app_marks')->where('product_id', $app->product_id)->where('kind', 'account')->where('hash', $mark)->value('license_id');

        if ($current && $current->billing_cycle !== 'trial' && $this->status($license = $this->license($current->id)) === 'active') {
            // This phone already has its plan. An employee's account neither changes it nor keeps it.
            $owner = strtolower(trim((string) $current->email));
            $taken = DB::table('licensing.app_marks')->where('product_id', $app->product_id)->where('kind', 'account')->where('license_id', $license->id)->exists();
            if (!$taken && !$linked && ($owner === '' || $owner === $email)) { $this->link($app, $license->id, $email); $linked = $license->id; }
            DB::table('licensing.installations')->where('license_id', $license->id)->where('client_id', $client)->where('status', 'active')->update(['last_seen_at' => now()]);
            return $this->attach($app, $license, $d) + ['linked' => $linked === $license->id || $owner === $email];
        }

        $mine = DB::table('licensing.license_summary as l')->join('core.customers as c', 'c.id', '=', 'l.customer_id')
            ->where('l.product_id', $app->product_id)->where('l.billing_cycle', '<>', 'trial')
            ->where(fn ($q) => $q->whereRaw('lower(c.email) = ?', [$email])->when($linked, fn ($w) => $w->orWhere('l.id', $linked)))
            ->orderByRaw('l.expires_at DESC NULLS FIRST')->orderByDesc('l.created_at')->select('l.*')->get();
        $found = $mine->first(fn ($l) => $this->status($l) === 'active');
        if (!$found) {
            if ($mine->contains(fn ($l) => $this->status($l) === 'expired')) throw new AppRejected('expired', 'El plan de tu cuenta venció. Renuévalo para seguir sin límites.', 403);
            if ($mine->isNotEmpty()) throw new AppRejected('suspended', 'El plan de tu cuenta está desactivado. Escríbenos.', 403);
            return null;
        }
        $license = $this->license($found->id);
        $asked = (bool) ($d['asked'] ?? false);
        // A phone that was taken out does not come back by itself, but its owner can bring it back.
        if (!$asked && $this->withdrawn($license->id, $d['device'])) throw new AppRejected('installation', 'Este equipo fue retirado de tu plan.', 403);
        $active = DB::table('licensing.installations')->where('license_id', $license->id)->where('status', 'active');
        $mineHere = (clone $active)->where('hardware_digest', $d['device'])->exists();
        if (!$mineHere && (clone $active)->count() >= $license->max_installations) {
            $replace = strtolower($d['replace'] ?? '');
            $devices = fn () => ['devices' => (clone $active)->orderByDesc('last_seen_at')->get(['id', 'label', 'last_seen_at'])
                ->map(fn ($i) => ['id' => $i->id, 'label' => $i->label ?: 'Equipo sin nombre', 'last_seen' => $i->last_seen_at ? CarbonImmutable::parse($i->last_seen_at)->getTimestamp() : null])->all()];
            if ($replace === '' || !(clone $active)->where('id', $replace)->exists())
                throw new AppRejected('seats', $license->max_installations === 1 ? 'Tu plan ya se usa en otro equipo.' : "Tu plan ya se usa en {$license->max_installations} equipos.", 409, $devices());
            // Changing phones is normal; passing one plan around several shops is not.
            $recent = DB::table('security.audit_logs')->where('action', 'account.device_replaced')->where('target_id', $license->id)->where('created_at', '>', now()->subDays(30))->count();
            if ($recent >= self::REPLACEMENTS) throw new AppRejected('changes', 'Cambiaste de equipo muchas veces este mes. Escríbenos y te ayudamos.', 409);
            DB::table('licensing.installations')->where('id', $replace)->update(['status' => 'revoked']);
            Audit::record('installation.revoked', $replace, ['license_id' => $license->id, 'by' => 'account']);
            Audit::record('account.device_replaced', $license->id, ['installation_id' => $replace]);
        }
        $this->remember($app->product_id, $license->id, $this->marks($app, ['device' => $d['device'], 'business' => $d['business'] ?? '']));
        return $this->attach($app, $license, $d) + ['linked' => true];
    }

    public function check(array $d): array
    {
        $app = $this->settings($d['product']);
        $i = DB::table('licensing.installations')->where('id', strtolower($d['installation_id']))->where('client_id', strtolower($d['client_id']))->where('public_key', $d['public_key'])->first();
        $license = $i ? DB::table('licensing.license_summary')->where('id', $i->license_id)->first() : null;
        if (!$license || $license->product_code !== $app->code || $i->hardware_digest !== $d['device']) throw new AppRejected('installation', 'Este equipo no está registrado.', 403);
        if ($i->status !== 'active') throw new AppRejected('installation', 'Este equipo fue retirado de tu licencia.', 403);
        DB::table('licensing.installations')->where('id', $i->id)->update(['last_seen_at' => now()]);
        return $this->lease($app, $license, $i);
    }

    private function attach(object $app, object $license, array $d): array
    {
        $client = strtolower($d['client_id']);
        $active = DB::table('licensing.installations')->where('license_id', $license->id)->where('status', 'active');
        $current = (clone $active)->where('client_id', $client)->where('public_key', $d['public_key'])->where('hardware_digest', $d['device'])->first();
        if (!$current) {
            // Reinstalled on the same phone, or moved from the trial: the old installation gives up its place.
            DB::table('licensing.installations')->where('status', 'active')->where(fn ($q) => $q->where('hardware_digest', $d['device'])->orWhere('client_id', $client))
                ->whereIn('license_id', DB::table('licensing.license_summary')->select('id')->where('product_id', $app->product_id))->update(['status' => 'revoked']);
            // A trial follows the person to the new phone and keeps its end date; a paid licence never moves by itself.
            $over = (clone $active)->count() - $license->max_installations + 1;
            if ($over > 0 && $license->billing_cycle === 'trial') DB::table('licensing.installations')
                ->whereIn('id', (clone $active)->orderBy('last_seen_at')->orderBy('created_at')->limit($over)->pluck('id'))->update(['status' => 'revoked']);
            elseif ($over > 0) throw new AppRejected('seats', $license->max_installations === 1
                ? 'Esta licencia ya se usa en otro equipo.' : "Esta licencia ya se usa en {$license->max_installations} equipos.", 409);
            $id = (string) Str::uuid();
            DB::table('licensing.installations')->insert(['id' => $id, 'license_id' => $license->id, 'client_id' => $client, 'label' => $d['label'] ?? null,
                // Apps prove themselves with their key; no reusable credential is ever issued.
                'credential_hash' => hash('sha256', random_bytes(32)), 'public_key' => $d['public_key'], 'hardware_digest' => $d['device'], 'last_seen_at' => now()]);
            Audit::record('installation.activated', $id, ['license_id' => $license->id]);
            $current = DB::table('licensing.installations')->where('id', $id)->first();
        }
        return $this->lease($app, $license, $current);
    }

    private function status(object $l): string
    {
        if ($l->status !== 'active' || $l->customer_status !== 'active' || $l->product_status !== 'active') return 'suspended';
        return $l->expires_at && CarbonImmutable::parse($l->expires_at)->lte(now()) ? 'expired' : 'active';
    }
    private function lease(object $app, object $l, object $i): array
    {
        $now = time();
        return ['lease' => $this->signer->sign(['iss' => 'runia-control', 'aud' => $l->product_code, 'sub' => $l->id, 'jti' => (string) Str::uuid(), 'purpose' => 'app',
            'iat' => $now, 'nbf' => $now, 'exp' => $now + $app->offline_days * 86400,
            'installation_id' => $i->id, 'client_id' => $i->client_id, 'installation_public_key' => $i->public_key, 'device' => $i->hardware_digest,
            'status' => $this->status($l), 'trial' => $l->billing_cycle === 'trial', 'plan' => $l->plan_code,
            'license_expires_at' => $l->expires_at ? CarbonImmutable::parse($l->expires_at)->getTimestamp() : null,
            'max_installations' => (int) $l->max_installations, 'entitlements' => json_decode($l->entitlements)])];
    }
}
