<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Da se prozor za raspodelu novca korisniku automatski ponudi samo jednom, na svim uredjajima.
        Schema::table('klijenti', function (Blueprint $table) {
            $table->boolean('raspodela_ponudjena')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('klijenti', function (Blueprint $table) {
            $table->dropColumn('raspodela_ponudjena');
        });
    }
};
