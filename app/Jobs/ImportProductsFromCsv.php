<?php

namespace App\Jobs;

use App\Services\Csv\ProductCsvImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ImportProductsFromCsv implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $csvPath)
    {
        $this->onQueue('imports');
    }

    public function handle(ProductCsvImportService $importService): void
    {
        Log::info('Import CSV: job iniciado', [
            'csvPath' => $this->csvPath,
            'queue' => $this->queue ?? 'imports',
        ]);

        try {
            $importService->run($this->csvPath);

            Log::info('Import CSV: job finalizado OK (TMP)', [
                'csvPath' => $this->csvPath,
            ]);
        } catch (Throwable $e) {
            Log::error('Import CSV: job KO', [
                'csvPath' => $this->csvPath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
