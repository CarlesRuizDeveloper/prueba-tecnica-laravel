<?php

namespace App\Console\Commands;

use App\Jobs\ImportProductsFromCsv;
use Illuminate\Console\Command;

class ImportCsv extends Command
{
    protected $signature = 'import:csv {path}';

    protected $description = 'Despacha el job de importación de productos desde CSV';

    public function handle(): int
    {
        $path = (string) $this->argument('path'); 

        ImportProductsFromCsv::dispatch($path);

        $this->info("Import en cola imports para: {$path}");

        return self::SUCCESS;
    }
}
