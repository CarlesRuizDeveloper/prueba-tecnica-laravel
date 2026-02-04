<?php

namespace App\Console\Commands;

use App\Jobs\ImportProductsFromCsv;
use App\Jobs\MergeTmpToFinalTables;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

class ImportCsv extends Command
{
    protected $signature = 'import:csv {path}';
    protected $description = 'Despacha import (TMP) y encadena merge a tablas finales en la cola imports';

    public function handle(): int
    {
        $path = (string) $this->argument('path');

        Bus::chain([
            new ImportProductsFromCsv($path),
            new MergeTmpToFinalTables(),
        ])
        ->onQueue('imports')
        ->dispatch();

        $this->info("Import+Merge en cola imports para: {$path}");

        return self::SUCCESS;
    }
}
