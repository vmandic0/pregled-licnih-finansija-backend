<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ponavljajuce_transakcije', function (Blueprint $table) {
            $table->unsignedTinyInteger('dan_naplate')->nullable()->after('interval_vrednost');
        });

        // Postojecim stavkama dan se uzima iz sledeceg datuma. Ako se datum ranije vec pomerio,
        // prvobitni dan se odavde ne moze utvrditi.
        DB::table('ponavljajuce_transakcije')->select('id', 'sledeci_datum')->orderBy('id')
            ->each(function (object $row): void {
                DB::table('ponavljajuce_transakcije')->where('id', $row->id)
                    ->update(['dan_naplate' => (int) substr((string) $row->sledeci_datum, 8, 2)]);
            });
    }

    public function down(): void
    {
        Schema::table('ponavljajuce_transakcije', function (Blueprint $table) {
            $table->dropColumn('dan_naplate');
        });
    }
};
