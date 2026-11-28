<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REQUEST_ID_TABLES = ['transakcije', 'subskripcije', 'ponavljajuce_transakcije'];

    public function up(): void
    {
        Schema::table('transakcije', function (Blueprint $table) {
            // Odakle je automatska transakcija nastala i za koji datum dospeca.
            $table->foreignId('subskripcija_id')->nullable()->constrained('subskripcije')->nullOnDelete();
            $table->foreignId('ponavljajuca_transakcija_id')->nullable()
                ->constrained('ponavljajuce_transakcije')->nullOnDelete();
            $table->date('datum_dospeca')->nullable();

            $table->unique(['subskripcija_id', 'datum_dospeca'], 'transakcije_subskripcija_dospece_unique');
            $table->unique(['ponavljajuca_transakcija_id', 'datum_dospeca'], 'transakcije_ponavljajuca_dospece_unique');
        });

        foreach (self::REQUEST_ID_TABLES as $name) {
            // Ako vec postoje duplikati, nista se ne brise: request_id ostaje samo na prvom redu,
            // inace bi unique ogranicenje oborilo migraciju.
            DB::table($name)
                ->whereNotNull('request_id')
                ->whereNotIn('id', fn ($query) => $query->selectRaw('min(id)')->from($name)
                    ->whereNotNull('request_id')->groupBy('klijent_id', 'request_id'))
                ->update(['request_id' => null]);

            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['klijent_id', 'request_id']);
                $table->unique(['klijent_id', 'request_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (self::REQUEST_ID_TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropUnique(['klijent_id', 'request_id']);
                $table->index(['klijent_id', 'request_id']);
            });
        }

        Schema::table('transakcije', function (Blueprint $table) {
            $table->dropUnique('transakcije_subskripcija_dospece_unique');
            $table->dropUnique('transakcije_ponavljajuca_dospece_unique');
            $table->dropConstrainedForeignId('subskripcija_id');
            $table->dropConstrainedForeignId('ponavljajuca_transakcija_id');
            $table->dropColumn('datum_dospeca');
        });
    }
};
