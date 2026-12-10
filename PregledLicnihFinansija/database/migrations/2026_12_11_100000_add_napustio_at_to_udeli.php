<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Clan koji izadje iz grupe: uplate ostaju (novac je potrosen), ali vise nije clan.
        Schema::table('udeli_u_grupnoj_transakciji', function (Blueprint $table) {
            $table->timestamp('napustio_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('udeli_u_grupnoj_transakciji', function (Blueprint $table) {
            $table->dropColumn('napustio_at');
        });
    }
};
