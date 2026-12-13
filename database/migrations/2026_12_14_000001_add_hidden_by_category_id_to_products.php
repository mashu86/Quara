<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Set when a category is deactivated with "hide products": the product stays active
            // but is not listed on the client side until that category is activated again.
            $table->unsignedBigInteger('hidden_by_category_id')->nullable()->after('collection_visible');
            $table->index('hidden_by_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['hidden_by_category_id']);
            $table->dropColumn('hidden_by_category_id');
        });
    }
};
