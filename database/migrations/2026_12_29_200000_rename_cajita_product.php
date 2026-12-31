<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
/** The app is called Cajita: its product code follows. Plans, keys and customers hang from the id and stay. */
return new class extends Migration {
    public function up(): void {
        $id = fn (string $code) => DB::table('catalog.products')->where('code', $code)->value('id');
        if (!$old = $id('cajazo')) return;
        if ($other = $id('cajita')) {
            // Another product already uses the code. If it has its own app set up, nobody but the owner decides.
            if (DB::table('catalog.app_settings')->where('product_id', $other)->exists()) return;
            DB::table('catalog.products')->where('id', $other)->update(['code' => 'cajita-'.substr($other, 0, 8), 'name' => 'Cajita (sin usar)']);
        }
        DB::table('catalog.products')->where('id', $old)->update(['code' => 'cajita', 'name' => 'Cajita']);
    }
    public function down(): void {}
};
