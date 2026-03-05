<?php

namespace Database\Seeders;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPriceGroup;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Inventory\Models\Stock;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // ── Admin kullanıcı ───────────────────────────────────────────────────
        $admin = User::firstOrCreate(['email' => 'admin@b2b.test'], [
            'name'     => 'Admin User',
            'password' => Hash::make('password'),
            'role'     => 'super_admin',
        ]);

        // ── Dealer ────────────────────────────────────────────────────────────
        $dealer = Dealer::firstOrCreate(['tax_number' => '1234567890'], [
            'name'         => 'Demo Bayi A.Ş.',
            'credit_limit' => 999999.00,
            'used_credit'  => 0,
            'price_group'  => 'premium',
            'status'       => 'active',
        ]);
        // Her seed çalışmasında used_credit'i sıfırla (yük testleri tüketebilir)
        $dealer->update(['used_credit' => 0, 'credit_limit' => 999999.00]);

        $vipDealer = Dealer::firstOrCreate(['tax_number' => '9876543210'], [
            'name'         => 'VIP Bayi Ltd.',
            'credit_limit' => 100000.00,
            'used_credit'  => 0,
            'price_group'  => 'vip',
            'status'       => 'active',
        ]);

        // ── Dealer kullanıcıları ──────────────────────────────────────────────
        $dealerUser = User::firstOrCreate(['email' => 'dealer@b2b.test'], [
            'name'      => 'Demo Bayi Kullanıcısı',
            'password'  => Hash::make('password'),
            'role'      => 'dealer',
            'dealer_id' => $dealer->id,
        ]);

        User::firstOrCreate(['email' => 'warehouse@b2b.test'], [
            'name'     => 'Depo Görevlisi',
            'password' => Hash::make('password'),
            'role'     => 'warehouse',
        ]);

        // ── Kategoriler ───────────────────────────────────────────────────────
        $categories = [
            ['name' => 'Elektronik',    'slug' => 'elektronik'],
            ['name' => 'Yazılım',       'slug' => 'yazilim'],
            ['name' => 'Donanım',       'slug' => 'donanim'],
            ['name' => 'Aksesuar',      'slug' => 'aksesuar'],
            ['name' => 'Ofis Ürünleri', 'slug' => 'ofis-urunleri'],
        ];

        foreach ($categories as $cat) {
            Category::firstOrCreate(['slug' => $cat['slug']], $cat);
        }

        $electronics = Category::where('slug', 'elektronik')->first();
        $software    = Category::where('slug', 'yazilim')->first();

        // ── Supplier kullanıcısı ──────────────────────────────────────────────
        $supplier = User::firstOrCreate(['email' => 'supplier@b2b.test'], [
            'name'     => 'Demo Tedarikçi',
            'password' => Hash::make('password'),
            'role'     => 'supplier',
        ]);

        // ── Ürünler ───────────────────────────────────────────────────────────
        $products = [
            ['sku' => 'LAPTOP-001', 'name' => 'ProBook Laptop 15"',   'base_price' => 15000, 'category_id' => $electronics->id, 'quantity' => 50],
            ['sku' => 'LAPTOP-002', 'name' => 'UltraBook Slim 13"',   'base_price' => 22000, 'category_id' => $electronics->id, 'quantity' => 30],
            ['sku' => 'MONITOR-001','name' => '27" 4K Monitor',        'base_price' => 8500,  'category_id' => $electronics->id, 'quantity' => 40],
            ['sku' => 'MONITOR-002','name' => '24" FHD Monitor',       'base_price' => 4500,  'category_id' => $electronics->id, 'quantity' => 60],
            ['sku' => 'SW-001',     'name' => 'Office Suite Lisansı',  'base_price' => 2500,  'category_id' => $software->id,    'quantity' => 200],
            ['sku' => 'SW-002',     'name' => 'Antivirus Pro (1 Yıl)', 'base_price' => 800,   'category_id' => $software->id,    'quantity' => 500],
            ['sku' => 'KB-001',     'name' => 'Mekanik Klavye',        'base_price' => 1200,  'category_id' => $electronics->id, 'quantity' => 80],
            ['sku' => 'MOUSE-001',  'name' => 'Kablosuz Mouse',        'base_price' => 450,   'category_id' => $electronics->id, 'quantity' => 120],
        ];

        foreach ($products as $pd) {
            $qty = $pd['quantity'];
            unset($pd['quantity']);
            $pd['supplier_id'] = $supplier->id;
            $pd['status']      = 'active';
            $pd['currency']    = 'TRY';

            $product = Product::firstOrCreate(['sku' => $pd['sku']], $pd);

            // Her seed çalışmasında stoku sıfırla (yük testleri reserved biriktirebilir)
            Stock::updateOrCreate(
                ['product_id' => $product->id],
                ['quantity' => $qty, 'reserved' => 0]
            );

            // Premium ve VIP fiyat grupları
            ProductPriceGroup::firstOrCreate(
                ['product_id' => $product->id, 'price_group' => 'premium'],
                ['price' => round($pd['base_price'] * 0.95, 2)]
            );
            ProductPriceGroup::firstOrCreate(
                ['product_id' => $product->id, 'price_group' => 'vip'],
                ['price' => round($pd['base_price'] * 0.90, 2)]
            );
        }

        $this->command->info('✅ Demo verisi oluşturuldu:');
        $this->command->info('   Admin    → admin@b2b.test      / password');
        $this->command->info('   Dealer   → dealer@b2b.test     / password');
        $this->command->info('   Supplier → supplier@b2b.test   / password');
        $this->command->info('   Warehouse→ warehouse@b2b.test  / password');
    }
}
