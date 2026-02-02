<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use App\Services\Csv\ProductCsvImportService;
use Throwable;

class ImportProductsFromCsv implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $csvPath)
    {
        $this->onQueue('imports');
    }

    /**
     * Execute the job.
     */
    public function handle(ProductCsvImportService $importService): void
    {
        Log::info('Import CSV: job iniciado', [
            'csvPath' => $this->csvPath,
            'queue' => $this->queue ?? 'imports',
        ]);
        try {
            $importService->run($this->csvPath);

            Log::info('Import CSV: job finalizado', [
                'csvPath' => $this->csvPath,
            ]);
        } catch (Throwable $e) {
            Log::error('Import CSV: job KO', [
                'csvPath' => $this->csvPath,
                'error' => $e->getMessage(),
            ]);

            fwrite(STDERR, "[ERROR] Import KO ({$this->csvPath}): {$e->getMessage()}\n");

            throw $e;
        }
    }
}
