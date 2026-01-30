<?php

namespace App\Services\Csv;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use SplFileObject;

class ProductCsvImportService
{
    private const CABECERA_ESPERADA = 'categoría,nombre,descripción,precio,stock,fecha_ultima_venta';
    private const PROGRESO_CADA_LINEAS = 50000;

    public function run(string $csvPath): void
    {
        $ruta = $this->resolvePath($csvPath);

        Log::info('Import CSV: ejecutado', [
            'csvPath' => $csvPath,
            'rutaResuelta' => $ruta,
        ]);

        $maxErrores = (int) env('CSV_IMPORT_MAX_ERRORS', 50);
        $maxSegundos = (int) env('CSV_IMPORT_TIMEOUT_SECONDS', 7200);

        $inicio = microtime(true);

        $lineasLeidas = 0;
        $lineasOk = 0;
        $lineasKo = 0;

        $erroresDetectados = 0;
        $erroresGuardados = [];
        $cortePorMaxErrores = false;
        $cortePorTimeout = false;

        Log::info('Import CSV: validación iniciada', [
            'csvPath' => $csvPath,
            'rutaResuelta' => $ruta,
            'maxErrores' => $maxErrores,
            'maxSegundos' => $maxSegundos,
        ]);

        $file = new SplFileObject($ruta, 'r');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $file->setCsvControl(',', '"');

        $numeroLinea = 0;

        // Leer cabecera (obligatoria y exacta)
        if (! $file->eof()) {
            $filaCabecera = $file->fgetcsv();
            $numeroLinea++;

            if (! is_array($filaCabecera)) {
                throw new RuntimeException('CSV inválido: no se pudo leer la cabecera.');
            }

            $filaCabecera = $this->normalizarFilaCsv($filaCabecera);

            if (! $this->esCabeceraExacta($filaCabecera)) {
                $cabeceraLeida = implode(',', $filaCabecera);

                Log::error('Import CSV: cabecera inválida', [
                    'cabeceraEsperada' => self::CABECERA_ESPERADA,
                    'cabeceraLeida' => $cabeceraLeida,
                ]);

                fwrite(STDERR, "[ERROR] Cabecera inválida\n");
                fwrite(STDERR, "Esperada: " . self::CABECERA_ESPERADA . "\n");
                fwrite(STDERR, "Leída:    " . implode(',', $filaCabecera) . "\n");

                throw new RuntimeException('Cabecera CSV inválida: debe ser exactamente la del PDF.');
            }
        } else {
            throw new RuntimeException('CSV vacío: no se encontró cabecera.');
        }

        // Leer y validar filas de datos
        while (! $file->eof()) {
            $elapsed = microtime(true) - $inicio;
            if ($elapsed > $maxSegundos) {
                $cortePorTimeout = true;

                $this->printErrorConsola(
                    $numeroLinea,
                    "Timeout: se superó {$maxSegundos}s. Última línea leída del fichero CSV"
                );

                $this->registrarError(
                    $erroresDetectados,
                    $erroresGuardados,
                    $maxErrores,
                    $numeroLinea,
                    'timeout',
                    "Se superó el tiempo máximo de {$maxSegundos}s",
                    (string) round($elapsed, 2)

                );
                break;
            }

            $fila = $file->fgetcsv();
            $numeroLinea++;

            if (! is_array($fila)) {
                continue;
            }

            $fila = $this->normalizarFilaCsv($fila);

            //Ignorar líneas completamente vacías
            if ($this->filaTotalmenteVacia($fila)) {
                continue;
            }

            $lineasLeidas++;
            $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);

            // Validar número de columnas
            if (count($fila) !== 6) {

                $lineasKo++;
                $this->printErrorConsola($numeroLinea, 'Número de columnas inválido (se esperaban 6)');

                $this->registrarError(
                    $erroresDetectados,
                    $erroresGuardados,
                    $maxErrores,
                    $numeroLinea,
                    'formato',
                    'Número de columnas inválido (se esperaban 6)',
                    'columnas=' . count($fila)
                );

                if ($erroresDetectados >= $maxErrores) {
                    $cortePorMaxErrores = true;
                    break;
                }

                continue;
            }

            // Mapear columnas por posición
            $categoria = trim((string) ($fila[0] ?? ''));
            $nombre = trim((string) ($fila[1] ?? ''));
            $descripcion = trim((string) ($fila[2] ?? ''));
            $precio = trim((string) ($fila[3] ?? ''));
            $stock = trim((string) ($fila[4] ?? ''));
            $fechaUltimaVenta = trim((string) ($fila[5] ?? ''));

            // Fila "solo categoría" (válida)
            if ($this->esFilaSoloCategoria($categoria, $nombre, $descripcion, $precio, $stock, $fechaUltimaVenta)) {
                $lineasOk++;
                continue;
            }

            // Fila "producto" 
            if ($this->esFilaProducto($categoria, $nombre)) {
                $motivo = $this->validarFilaProducto($descripcion, $precio, $stock, $fechaUltimaVenta);

                if ($motivo === null) {
                    $lineasOk++;
                    continue;
                }

                $lineasKo++;
                $this->printErrorConsola($numeroLinea, $motivo);

                $this->registrarError(
                    $erroresDetectados,
                    $erroresGuardados,
                    $maxErrores,
                    $numeroLinea,
                    'producto',
                    $motivo,
                    "categoria={$categoria} | nombre={$nombre}"
                );

                if ($erroresDetectados >= $maxErrores) {
                    $cortePorMaxErrores = true;
                    break;
                }

                continue;
            }

            // Cualquier otra combinación rara -> KO
            $lineasKo++;
            $this->printErrorConsola($numeroLinea, 'Fila inválida: no es categoría ni producto');

            $this->registrarError(
                $erroresDetectados,
                $erroresGuardados,
                $maxErrores,
                $numeroLinea,
                'formato',
                'Fila inválida: no es categoría ni producto',
                "categoria={$categoria} | nombre={$nombre}"
            );

            if ($erroresDetectados >= $maxErrores) {
                $cortePorMaxErrores = true;
                break;
            }
        }

        $resumen = [
            'csvPath' => $csvPath,
            'rutaResuelta' => $ruta,
            'lineasLeidas' => $lineasLeidas,
            'lineasOk' => $lineasOk,
            'lineasKo' => $lineasKo,
            'erroresDetectados' => $erroresDetectados,
            'erroresGuardados' => count($erroresGuardados),
            'cortePorMaxErrores' => $cortePorMaxErrores,
            'cortePorTimeout' => $cortePorTimeout,
        ];

        if ($erroresDetectados > 0) {
            Log::error('Import CSV: validación KO', array_merge($resumen, [
                'erroresEjemplo' => $erroresGuardados,
            ]));

            $motivoFinal = 'CSV inválido';
            if ($cortePorTimeout) {
                $motivoFinal = 'CSV inválido: timeout';
            } elseif ($cortePorMaxErrores) {
                $motivoFinal = 'CSV inválido: demasiados errores';
            }

            $this->printErrorConsola(
                $numeroLinea,
                "Import abortado: {$motivoFinal}. Errores={$erroresDetectados}"
            );

            throw new RuntimeException($motivoFinal);
        }

        Log::info('Import CSV: validación OK', $resumen);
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

    private function normalizarFilaCsv(array $fila): array
    {
        $fila = array_map(static function ($v) {
            return $v === null ? '' : (string) $v;
        }, $fila);

        if (isset($fila[0])) {
            $fila[0] = preg_replace('/^\xEF\xBB\xBF/', '', $fila[0]) ?? $fila[0];
        }

        return $fila;
    }

    private function esCabeceraExacta(array $filaCabecera): bool
    {
        if (count($filaCabecera) !== 6) {
            return false;
        }

        $cabeceraLeida = implode(',', $filaCabecera);

        return $cabeceraLeida === self::CABECERA_ESPERADA;
    }

    private function filaTotalmenteVacia(array $fila): bool
    {
        foreach ($fila as $v) {
            if (trim((string) $v) !== '') {
                return false;
            }
        }
        return true;
    }

    private function esFilaSoloCategoria(
        string $categoria,
        string $nombre,
        string $descripcion,
        string $precio,
        string $stock,
        string $fechaUltimaVenta
    ): bool {
        // A vacío, B con valor, resto vacío
        return $categoria === ''
            && $nombre !== ''
            && $descripcion === ''
            && $precio === ''
            && $stock === ''
            && $fechaUltimaVenta === '';
    }

    private function esFilaProducto(string $categoria, string $nombre): bool
    {
        return $categoria !== '' && $nombre !== '';
    }

    private function validarFilaProducto(
        string $descripcion,
        string $precio,
        string $stock,
        string $fechaUltimaVenta
    ): ?string {

        if ($descripcion === '') {
            return 'Descripción vacía';
        }

        if ($precio === '') {
            return 'Precio vacío';
        }

        if ($stock === '') {
            return 'Stock vacío';
        }

        if ($fechaUltimaVenta === '') {
            return 'Fecha última venta obligatoria vacía';
        }

        // Precio: solo punto decimal. Si contiene coma -> KO
        if (str_contains($precio, ',')) {
            return 'Precio inválido: no se permite coma decimal';
        }

        if (! is_numeric($precio)) {
            return 'Precio inválido: no es numérico';
        }

        // Stock: entero (sin decimales)
        if (! ctype_digit($stock)) {
            return 'Stock inválido: debe ser entero';
        }

        // Fecha: YYYY-MM-DD HH:MM:SS
        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $fechaUltimaVenta)) {
            return 'Fecha inválida: formato esperado YYYY-MM-DD HH:MM:SS';
        }

        return null;
    }

    private function registrarError(
        int &$erroresDetectados,
        array &$erroresGuardados,
        int $maxErrores,
        int $numeroLinea,
        string $campo,
        string $motivo,
        string $valor
    ): void {
        $erroresDetectados++;

        if (count($erroresGuardados) < $maxErrores) {
            $erroresGuardados[] = [
                'linea' => $numeroLinea,
                'campo' => $campo,
                'motivo' => $motivo,
                'valor' => $valor,
            ];
        }
    }

    private function printProgreso(int $numeroLinea, int $lineasLeidas, int $lineasOk, int $lineasKo): void
    {
        if ($lineasLeidas % self::PROGRESO_CADA_LINEAS !== 0) {
            return;
        }
        // Progreso por consola
        fwrite(STDOUT, "Línea {$numeroLinea} | Leídas={$lineasLeidas} OK={$lineasOk} KO={$lineasKo}\n");
    }

    private function printErrorConsola(int $numeroLinea, string $motivo): void
    {
        // Error por consola
        fwrite(STDERR, "[ERROR] Línea {$numeroLinea}: {$motivo}\n");
    }
}
