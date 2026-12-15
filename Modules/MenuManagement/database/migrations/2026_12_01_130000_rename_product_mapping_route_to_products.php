<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Products page moved from /product-mapping to /products. The menu key
 * ('product-mapping') is unchanged so role permissions keep working; only the
 * stored route changes. /product-mapping still redirects to /products.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu_items')->where('menu_key', 'product-mapping')->where('route', '/product-mapping')->update(['route' => '/products']);
    }

    public function down(): void
    {
        DB::table('menu_items')->where('menu_key', 'product-mapping')->where('route', '/products')->update(['route' => '/product-mapping']);
    }
};
