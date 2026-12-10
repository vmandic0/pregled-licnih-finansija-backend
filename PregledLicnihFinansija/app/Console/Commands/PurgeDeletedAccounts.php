<?php

namespace App\Console\Commands;

use App\Services\NalogService;
use Illuminate\Console\Command;

class PurgeDeletedAccounts extends Command
{
    protected $signature = 'accounts:purge';

    protected $description = 'Trajno brise naloge kojima je istekao rok od 30 dana';

    public function handle(NalogService $nalozi): int
    {
        $this->info('Obrisano naloga: '.$nalozi->obrisiDospele());

        return self::SUCCESS;
    }
}
