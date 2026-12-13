<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            // What customers see of the products when the category was deactivated: hide_all, available_only or show_all.
            $table->string('inactive_client_visibility', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('inactive_client_visibility');
        });
    }
};
