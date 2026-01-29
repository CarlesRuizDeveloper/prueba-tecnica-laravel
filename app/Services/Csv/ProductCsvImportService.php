<?php

namespace App\Services\Csv;

use Illuminate\Support\Facades\Log;
use RuntimeException;

class ProductCsvImportService
{
    public function run(string $csvPath): void
    {
        $ruta = $this->resolvePath($csvPath);

        Log::info('Import CSV: ejecutado', [
            'csvPath' => $csvPath,
            'rutaResuelta' => $ruta,
        ]);
    }

    private function resolvePath(string $csvPath): string
    {
        //storage/app
        $ruta = storage_path('app/' . ltrim($csvPath, '/'));

        if (! file_exists($ruta)) {
            throw new RuntimeException("CSV no encontrado: {$csvPath}");
        }

        return $ruta;
    }
}
