<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->text('zoho_error')->nullable()->after('zoho_payment_id');
            $table->timestamp('zoho_error_at')->nullable()->after('zoho_error');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['zoho_error', 'zoho_error_at']);
        });
    }
};
