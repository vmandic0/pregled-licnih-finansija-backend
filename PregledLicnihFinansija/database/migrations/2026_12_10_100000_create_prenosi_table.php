<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prenosi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('klijent_id')->constrained('klijenti')->onDelete('cascade');
            $table->decimal('iznos', 14, 2);
            $table->string('iz', 10);
            $table->string('u', 10);
            $table->date('datum');
            $table->string('request_id', 64)->nullable();
            $table->timestamps();

            $table->index(['klijent_id', 'datum']);
            $table->unique(['klijent_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prenosi');
    }
};
