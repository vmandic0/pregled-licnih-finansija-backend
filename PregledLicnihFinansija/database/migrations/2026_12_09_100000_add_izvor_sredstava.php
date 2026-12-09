<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = [
        'transakcije',
        'ponavljajuce_transakcije',
        'subskripcije',
        'udeli_u_grupnoj_transakciji',
    ];

    public function up(): void
    {
        // Postojeci redovi dobijaju 'banka' preko default vrednosti.
        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('izvor', 10)->default('banka');
            });
        }

        Schema::table('transakcije', function (Blueprint $table) {
            $table->index(['klijent_id', 'izvor']);
        });

        Schema::table('klijenti', function (Blueprint $table) {
            $table->decimal('pocetno_stanje_banka', 14, 2)->default(0);
            $table->decimal('pocetno_stanje_kes', 14, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('klijenti', function (Blueprint $table) {
            $table->dropColumn(['pocetno_stanje_banka', 'pocetno_stanje_kes']);
        });

        Schema::table('transakcije', function (Blueprint $table) {
            $table->dropIndex(['klijent_id', 'izvor']);
        });

        foreach ($this->tables as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('izvor');
            });
        }
    }
};
