<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Zatvorena grupa zadrzava uplacene udele (novac je potrosen), ali vise ne prima uplate ni clanove.
        Schema::table('grupne_transakcije', function (Blueprint $table) {
            $table->timestamp('zatvorena_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('grupne_transakcije', function (Blueprint $table) {
            $table->dropColumn('zatvorena_at');
        });
    }
};
