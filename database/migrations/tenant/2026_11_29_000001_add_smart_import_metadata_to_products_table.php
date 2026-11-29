<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'description')) {
                $table->text('description')->nullable()->after('name');
            }
            if (! Schema::hasColumn('products', 'is_favorite')) {
                $table->boolean('is_favorite')->default(false)->after('show');
            }
            if (! Schema::hasColumn('products', 'min_stock')) {
                $table->double('min_stock')->nullable()->after('stock');
            }
            if (! Schema::hasColumn('products', 'allow_change_price')) {
                $table->boolean('allow_change_price')->default(false)->after('is_favorite');
            }
            if (! Schema::hasColumn('products', 'allow_mark_unsellable')) {
                $table->boolean('allow_mark_unsellable')->default(false)->after('allow_change_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $columns = array_filter([
                'description',
                'is_favorite',
                'min_stock',
                'allow_change_price',
                'allow_mark_unsellable',
            ], fn (string $col) => Schema::hasColumn('products', $col));

            if (! empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
