<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('klijenti', function (Blueprint $table) {
            $table->decimal('pocetno_stanje_stednja', 14, 2)->default(0);
        });

        // Devizna transakcija: kolicina ostaje dinarska vrednost (statistika i limiti),
        // a u originalnoj valuti se pamti ono sto je stvarno potroseno ili primljeno.
        Schema::table('transakcije', function (Blueprint $table) {
            $table->string('valuta_original', 3)->nullable();
            $table->decimal('kolicina_original', 14, 2)->nullable();
        });

        Schema::table('prenosi', function (Blueprint $table) {
            $table->string('valuta', 3)->default('RSD');
        });

        Schema::create('menjacnice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('klijent_id')->constrained('klijenti')->onDelete('cascade');
            $table->string('iz_valuta', 3);
            $table->string('iz_izvor', 10);
            $table->decimal('iz_iznos', 14, 2);
            $table->string('u_valuta', 3);
            $table->string('u_izvor', 10);
            $table->decimal('u_iznos', 14, 2);
            $table->date('datum');
            $table->string('request_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['klijent_id', 'request_id']);
        });

        Schema::create('devizna_pocetna_stanja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('klijent_id')->constrained('klijenti')->onDelete('cascade');
            $table->string('valuta', 3);
            $table->string('izvor', 10);
            $table->decimal('iznos', 14, 2);
            $table->timestamps();

            $table->unique(['klijent_id', 'valuta', 'izvor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devizna_pocetna_stanja');
        Schema::dropIfExists('menjacnice');
        Schema::table('prenosi', fn (Blueprint $table) => $table->dropColumn('valuta'));
        Schema::table('transakcije', fn (Blueprint $table) => $table->dropColumn(['valuta_original', 'kolicina_original']));
        Schema::table('klijenti', fn (Blueprint $table) => $table->dropColumn('pocetno_stanje_stednja'));
    }
};
