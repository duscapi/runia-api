<?php

namespace Database\Seeders;

use App\Services\Audit;
use App\Services\LicenseIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RuniaDemoSeeder extends Seeder
{
    // Datos ficticios aislados. Conserva registros existentes y prepara el propietario si falta.
    private function id(string $name): string
    {
        $h = hash('sha256', 'runia-demo-commercial-v1:' . $name);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3)
            . '-8' . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    private function insertOnce(string $table, string $id, array $data): void
    {
        if (!DB::table($table)->where('id', $id)->exists()) {
            DB::table($table)->insert(['id' => $id, ...$data]);
        }
    }

    public function run(): void
    {
        if (!app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Seeder de demostración: solo local o testing.');
        }
        if (DB::getDriverName() !== 'pgsql' || !DB::getSchemaBuilder()->hasTable('billing.sales')) {
            throw new RuntimeException('Ejecuta las migraciones de Runia Control comercial en PostgreSQL.');
        }
        $this->call(OwnerSeeder::class);
        $owner = DB::table('public.users')->where('is_owner', true)->first();
        if (!$owner) {
            throw new RuntimeException('Crea primero tu propietario con php artisan runia:owner TU_CORREO.');
        }

        DB::transaction(function () use ($owner) {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 0))', ['runia-demo-commercial-v1']);
            $product = $this->id('product');
            $this->insertOnce('catalog.products', $product, [
                'code' => 'demo_restaurant', 'name' => 'Tavo [DEMO]',
                'description' => 'Producto ficticio para probar el flujo comercial.', 'status' => 'active',
            ]);

            $features = [
                'pos' => ['Punto de venta', 'boolean'],
                'orders' => ['Pedidos', 'boolean'],
                'tables' => ['Mesas', 'boolean'],
                'kds' => ['Pantalla de cocina', 'boolean'],
                'inventory' => ['Inventario', 'boolean'],
                'reports' => ['Reportes', 'boolean'],
                'advanced_reports' => ['Reportes avanzados', 'boolean'],
                'branches' => ['Sucursales', 'limit'],
                'terminals' => ['Terminales', 'limit'],
                'users' => ['Usuarios', 'limit'],
            ];
            foreach ($features as $code => [$name, $kind]) {
                $this->insertOnce('catalog.features', $this->id('feature:' . $code), [
                    'product_id' => $product, 'code' => $code, 'name' => $name, 'kind' => $kind,
                ]);
            }
            // Importes en céntimos de sol, tal como exige la API.
            $plans = [
                'local_basic' => ['Local Básico', 'local', 79900, 'once', false],
                'local_pro' => ['Local Pro', 'local', 149900, 'once', true],
                'cloud_basic' => ['Cloud Básico', 'cloud', 6900, 'monthly', false],
                'cloud_pro' => ['Cloud Pro', 'cloud', 12900, 'monthly', true],
            ];
            foreach ($plans as $code => [$name, $deployment, $price, $cycle, $pro]) {
                $plan = $this->id('plan:' . $code);
                $this->insertOnce('catalog.plans', $plan, [
                    'product_id' => $product, 'code' => $code, 'name' => $name,
                    'deployment' => $deployment, 'status' => 'active',
                ]);
                $this->insertOnce('catalog.plan_versions', $this->id('version:' . $code), [
                    'plan_id' => $plan, 'version' => 1, 'price_minor' => $price,
                    'currency' => 'PEN', 'billing_cycle' => $cycle, 'max_installations' => 1,
                    'entitlements' => json_encode([
                        'pos' => true, 'orders' => true, 'tables' => true, 'kds' => $pro,
                        'inventory' => $pro, 'reports' => true, 'advanced_reports' => $pro,
                        'branches' => $pro ? 3 : 1, 'terminals' => $pro ? 10 : 3, 'users' => $pro ? 20 : 5,
                    ], JSON_THROW_ON_ERROR),
                ]);
            }

            $customers = [
                'jardin' => 'Restaurante El Jardín [DEMO]',
                'sabor' => 'Sabor Andino [DEMO]',
                'luna' => 'Café Luna [DEMO]',
                'valle' => 'Pizzería del Valle [DEMO]',
            ];
            foreach ($customers as $code => $name) {
                $this->insertOnce('core.customers', $this->id('customer:' . $code), [
                    'name' => $name, 'email' => $code . '@example.test', 'status' => 'active',
                ]);
            }

            $sales = [
                // cliente, plan, descuento en céntimos, motivo, estado inicial
                '001' => ['jardin', 'local_basic', 7990, 'Promoción de lanzamiento: 10%', 'paid'],
                '002' => ['sabor', 'local_pro', 10000, 'Descuento comercial fijo', 'pending'],
                '003' => ['luna', 'cloud_pro', 0, null, 'paid'],
                '004' => ['valle', 'cloud_basic', 0, null, 'cancelled'],
            ];
            foreach ($sales as $code => [$customer, $plan, $discount, $reason, $status]) {
                $sale = $this->id('sale:' . $code);
                if (DB::table('billing.sales')->where('id', $sale)->exists()) {
                    continue; // Conserva los cambios hechos desde el panel.
                }
                $customerId = $this->id('customer:' . $customer);
                $versionId = $this->id('version:' . $plan);
                $version = DB::table('catalog.plan_versions')->where('id', $versionId)->first();
                DB::table('billing.sales')->insert([
                    'id' => $sale, 'customer_id' => $customerId, 'plan_version_id' => $versionId,
                    'price_minor' => $version->price_minor, 'discount_minor' => $discount,
                    'discount_reason' => $reason, 'currency' => $version->currency, 'status' => 'pending',
                ]);
                Audit::record('sale.created', $sale, ['demo' => true, 'discount_minor' => $discount], $owner->id);
                if ($status === 'cancelled') {
                    DB::table('billing.sales')->where('id', $sale)->update(['status' => 'cancelled', 'updated_at' => now()]);
                    Audit::record('sale.cancelled', $sale, ['demo' => true], $owner->id);
                } elseif ($status === 'paid') {
                    $start = CarbonImmutable::now('UTC');
                    $end = match ($version->billing_cycle) {
                        'monthly' => $start->addMonthNoOverflow(),
                        'yearly' => $start->addYearNoOverflow(),
                        default => null,
                    };
                    // Reutiliza el emisor real: hash, cifrado, auditoría y suscripción.
                    $issued = app(LicenseIssuer::class)->issue([
                        'customer_id' => $customerId, 'plan_version_id' => $versionId,
                        'starts_at' => $start->toIso8601String(), 'expires_at' => $end?->toIso8601String(),
                    ], $owner->id);
                    $license = $issued['license']->id;
                    $payment = (string) Str::uuid();
                    $total = (int) $version->price_minor - $discount;
                    DB::table('billing.payments')->insert([
                        'id' => $payment, 'license_id' => $license, 'amount_minor' => $total,
                        'currency' => $version->currency, 'reference' => 'DEMO-' . $code, 'paid_at' => $start,
                    ]);
                    DB::table('billing.sales')->where('id', $sale)->update([
                        'status' => 'paid', 'license_id' => $license, 'payment_id' => $payment, 'updated_at' => now(),
                    ]);
                    Audit::record('sale.paid', $sale, ['demo' => true, 'license_id' => $license,
                        'payment_id' => $payment, 'total_minor' => $total], $owner->id);
                }
            }

            $this->insertOnce('distribution.releases', $this->id('release:1.0.0'), [
                'product_id' => $product, 'version' => '1.0.0', 'notes' => 'Versión inicial ficticia; sin instalador publicado.',
            ]);
        });

        $this->command?->info('Datos DEMO disponibles. Consulta las claves en Licencias > Ver clave.');
        $this->command?->info('No se han creado instalaciones ni cobros reales.');
    }
}
