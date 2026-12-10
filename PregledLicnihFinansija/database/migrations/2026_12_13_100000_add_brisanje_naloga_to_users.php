<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('zakazano_brisanje_at')->nullable();
            // Anonimizovan nalog: ostaje samo zbog uplata u grupama sa drugim ljudima.
            $table->timestamp('obrisan_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['zakazano_brisanje_at', 'obrisan_at']));
    }
};
