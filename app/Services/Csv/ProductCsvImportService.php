<?php

namespace App\Services\Csv;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use SplFileObject;
use Illuminate\Support\Facades\DB;

class ProductCsvImportService
{
    private const CABECERA_ESPERADA = 'categoría,nombre,descripción,precio,stock,fecha_ultima_venta';
    private const PROGRESO_CADA_LINEAS = 50000;
    private const CHUNK_SIZE = 1000;

    private int $productosInsertadosTmp = 0;
    private int $traduccionesInsertadasTmp = 0;

    private array $languageIds = [];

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

        fwrite(STDOUT, "Vaciando tablas temporales...\n");

        fwrite(STDOUT, " - tmp_product_translations\n");
        DB::table('tmp_product_translations')->delete();

        fwrite(STDOUT, " - tmp_products\n");
        DB::table('tmp_products')->delete();

        fwrite(STDOUT, " - tmp_categories\n");
        DB::table('tmp_categories')->delete();

        fwrite(STDOUT, "Tablas temporales vaciadas.\n");

        $this->productosInsertadosTmp = 0;
        $this->traduccionesInsertadasTmp = 0;

        fwrite(STDOUT, "Cargando idiomas (es/en/fr)...\n");

        $this->languageIds = DB::table('languages')
            ->whereIn('code', ['es', 'en', 'fr'])
            ->pluck('id', 'code')
            ->all();

        foreach (['es', 'en', 'fr'] as $code) {
            if (! isset($this->languageIds[$code])) {
                throw new RuntimeException("Falta el idioma '{$code}' en la tabla languages.");
            }
        }

        fwrite(STDOUT, "Procesando CSV (validación + inserción por chunks)...\n");

        Log::info('Import CSV: proceso iniciado', [
            'csvPath' => $csvPath,
            'rutaResuelta' => $ruta,
            'maxErrores' => $maxErrores,
            'maxSegundos' => $maxSegundos,
        ]);

        $file = new SplFileObject($ruta, 'r');
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY);
        $file->setCsvControl(',', '"');

        // Leer cabecera (obligatoria y exacta)
        $numeroLinea = 0;
        if (! $file->eof()) {
            $filaCabecera = $file->fgetcsv();
            $numeroLinea++;

            if (! is_array($filaCabecera)) {
                throw new RuntimeException('CSV inválido: no se pudo leer la cabecera.');
            }

            $filaCabecera = $this->normalizarFilaCsv($filaCabecera);

            if (! $this->esCabeceraExacta($filaCabecera)) {
                Log::error('Import CSV: cabecera inválida', [
                    'cabeceraEsperada' => self::CABECERA_ESPERADA,
                    'cabeceraLeida' => implode(',', $filaCabecera),
                ]);

                fwrite(STDERR, "[ERROR] Cabecera inválida\n");
                fwrite(STDERR, "Esperada: " . self::CABECERA_ESPERADA . "\n");
                fwrite(STDERR, "Leída:    " . implode(',', $filaCabecera) . "\n");

                throw new RuntimeException('Cabecera CSV inválida: debe ser exactamente la del PDF.');
            }
        } else {
            throw new RuntimeException('CSV vacío: no se encontró cabecera.');
        }

        $categoriasBuffer = [];
        $productosBuffer = [];
        $categoriasMap = [];

        $categoriasVistas = [];

        $categoriaActual = null;
        $tmpCategoryNameActual = null;

        $proximoHitoInsercion = self::PROGRESO_CADA_LINEAS;

        while (! $file->eof()) {
            $elapsed = microtime(true) - $inicio;
            if ($elapsed > $maxSegundos) {
                $cortePorTimeout = true;

                $this->registrarError(
                    $erroresDetectados,
                    $erroresGuardados,
                    $maxErrores,
                    $numeroLinea,
                    'timeout',
                    "Se superó el tiempo máximo de {$maxSegundos}s",
                    (string) round($elapsed, 2)
                );

                $this->printErrorConsola($numeroLinea, "Timeout: se superó {$maxSegundos}s");
                break;
            }

            $fila = $file->fgetcsv();
            $numeroLinea++;

            if (! is_array($fila)) {
                continue;
            }

            $fila = $this->normalizarFilaCsv($fila);

            if ($this->filaTotalmenteVacia($fila)) {
                continue;
            }

            $lineasLeidas++;

            if (count($fila) !== 6) {
                $lineasKo++;

                $this->printErrorConsola($numeroLinea, 'Número de columnas inválido (se esperaban 6 para categoría)');

                $this->registrarError(
                    $erroresDetectados,
                    $erroresGuardados,
                    $maxErrores,
                    $numeroLinea,
                    'formato',
                    'Número de columnas inválido (se esperaban 6 para categoría)',
                    'columnas=' . count($fila)
                );

                if ($erroresDetectados >= $maxErrores) {
                    $cortePorMaxErrores = true;
                    break;
                }

                $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
                continue;
            }

            [$categoriaRaw, $nombreRaw, $descripcionRaw, $precioRaw, $stockRaw, $fechaRaw] = $fila;

            $categoria = trim((string) $categoriaRaw);
            $nombre = trim((string) $nombreRaw);
            $descripcion = trim((string) $descripcionRaw);
            $precio = trim((string) $precioRaw);
            $stock = trim((string) $stockRaw);
            $fechaUltimaVenta = trim((string) $fechaRaw);

            if ($this->esFilaSoloCategoria($categoria, $nombre, $descripcion, $precio, $stock, $fechaUltimaVenta)) {
                $lineasOk++;

                $categoriaActual = $nombre;
                $tmpCategoryNameActual = $nombre;

                $categoryName = $nombre;
                if ($categoryName !== '' && ! isset($categoriasVistas[$categoryName]) && ! isset($categoriasMap[$categoryName])) {
                    $categoriasVistas[$categoryName] = true;
                    $categoriasBuffer[] = [
                        'name' => $categoryName,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if (count($categoriasBuffer) >= self::CHUNK_SIZE) {
                    $this->flushCategorias($categoriasBuffer, $categoriasMap);
                }

                $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
                continue;
            }

            if ($this->esFilaProducto($categoria, $nombre)) {

                if ($categoria !== '') {
                    $categoriaActual = $categoria;
                    $tmpCategoryNameActual = $categoria;
                }

                $categoriaEfectiva = $categoriaActual;

                if ($categoriaEfectiva === null || trim($categoriaEfectiva) === '') {
                    $lineasKo++;

                    $this->printErrorConsola($numeroLinea, 'Producto sin categoría definida (no hay categoría de bloque y columna A vacía)');

                    $this->registrarError(
                        $erroresDetectados,
                        $erroresGuardados,
                        $maxErrores,
                        $numeroLinea,
                        'producto',
                        'Producto sin categoría definida (no hay categoría de bloque y columna A vacía)',
                        "nombre={$nombre}"
                    );

                    if ($erroresDetectados >= $maxErrores) {
                        $cortePorMaxErrores = true;
                        break;
                    }

                    $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
                    continue;
                }

                $motivo = $this->validarFilaProducto($descripcion, $precio, $stock, $fechaUltimaVenta);

                if ($motivo !== null) {
                    $lineasKo++;

                    $this->printErrorConsola($numeroLinea, $motivo);

                    $this->registrarError(
                        $erroresDetectados,
                        $erroresGuardados,
                        $maxErrores,
                        $numeroLinea,
                        'producto',
                        $motivo,
                        "categoria={$categoriaEfectiva} | nombre={$nombre}"
                    );

                    if ($erroresDetectados >= $maxErrores) {
                        $cortePorMaxErrores = true;
                        break;
                    }

                    $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
                    continue;
                }

                if (! isset($categoriasVistas[$categoriaEfectiva]) && ! isset($categoriasMap[$categoriaEfectiva])) {
                    $categoriasVistas[$categoriaEfectiva] = true;
                    $categoriasBuffer[] = [
                        'name' => $categoriaEfectiva,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if (count($categoriasBuffer) >= self::CHUNK_SIZE) {
                    $this->flushCategorias($categoriasBuffer, $categoriasMap);
                }

                $productosBuffer[] = [
                    'category_name' => $categoriaEfectiva,
                    'price' => $precio,
                    'stock' => $stock,
                    'last_sold_at' => $fechaUltimaVenta,
                    'name_es' => $nombre,
                    'description_es' => $descripcion,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $lineasOk++;

                if (count($productosBuffer) >= self::CHUNK_SIZE) {

                    if (! empty($categoriasBuffer)) {
                        $this->flushCategorias($categoriasBuffer, $categoriasMap);
                    }

                    $this->flushProductosYTraducciones($productosBuffer, $categoriasMap);

                    while ($this->productosInsertadosTmp >= $proximoHitoInsercion) {
                        fwrite(
                            STDOUT,
                            "Inserción TMP | Products={$this->productosInsertadosTmp} Translations={$this->traduccionesInsertadasTmp}\n"
                        );
                        $proximoHitoInsercion += self::PROGRESO_CADA_LINEAS;
                    }
                }

                $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
                continue;
            }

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

            $this->printProgreso($numeroLinea, $lineasLeidas, $lineasOk, $lineasKo);
        }

        if (! empty($categoriasBuffer)) {
            $this->flushCategorias($categoriasBuffer, $categoriasMap);
        }
        if (! empty($productosBuffer)) {
            $this->flushProductosYTraducciones($productosBuffer, $categoriasMap);
        }

        fwrite(
            STDOUT,
            "Inserción TMP FINAL | Products={$this->productosInsertadosTmp} Translations={$this->traduccionesInsertadasTmp}\n"
        );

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
            'tmpProducts' => $this->productosInsertadosTmp,
            'tmpTranslations' => $this->traduccionesInsertadasTmp,
        ];

        if ($erroresDetectados > 0) {
            Log::error('Import CSV: proceso KO', array_merge($resumen, [
                'erroresEjemplo' => $erroresGuardados,
            ]));

            $motivoFinal = 'CSV inválido';
            if ($cortePorTimeout) {
                $motivoFinal = 'CSV inválido: timeout';
            } elseif ($cortePorMaxErrores) {
                $motivoFinal = 'CSV inválido: demasiados errores';
            }

            fwrite(
                STDERR,
                "[ERROR] Import KO: {$motivoFinal} | Leídas={$lineasLeidas} OK={$lineasOk} KO={$lineasKo} Errores={$erroresDetectados} TMP Products={$this->productosInsertadosTmp} TMP Translations={$this->traduccionesInsertadasTmp}\n"
            );

            throw new RuntimeException($motivoFinal);
        }

        fwrite(
            STDOUT,
            "Import OK | Leídas={$lineasLeidas} OK={$lineasOk} KO={$lineasKo} TMP Products={$this->productosInsertadosTmp} TMP Translations={$this->traduccionesInsertadasTmp}\n"
        );

        Log::info('Import CSV: proceso OK', $resumen);
    }

    private function flushCategorias(array &$buffer, array &$map): void
    {
        if (empty($buffer)) {
            return;
        }

        DB::table('tmp_categories')->insertOrIgnore($buffer);

        $names = array_column($buffer, 'name');

        $ids = DB::table('tmp_categories')
            ->whereIn('name', $names)
            ->pluck('id', 'name');

        foreach ($ids as $name => $id) {
            $map[$name] = (int) $id;
        }

        $buffer = [];
    }

    private function flushProductosYTraducciones(array &$buffer, array $map): void
    {
        if (empty($buffer)) {
            return;
        }

        $insertProducts = [];
        $esTranslations = [];

        foreach ($buffer as $row) {
            $categoryName = $row['category_name'];

            $insertProducts[] = [
                'category_id' => $map[$categoryName],
                'price' => $row['price'],
                'stock' => $row['stock'],
                'last_sold_at' => $row['last_sold_at'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ];

            $esTranslations[] = [
                'name' => $row['name_es'] ?? null,
                'description' => $row['description_es'] ?? null,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ];
        }

        DB::table('tmp_products')->insert($insertProducts);

        $count = count($insertProducts);
        $this->productosInsertadosTmp += $count;

        $firstId = (int) DB::getPdo()->lastInsertId();

        $translations = [];
        $esId = (int) $this->languageIds['es'];
        $enId = (int) $this->languageIds['en'];
        $frId = (int) $this->languageIds['fr'];

        for ($i = 0; $i < $count; $i++) {
            $productId = $firstId + $i;

            // ES con datos del CSV
            $translations[] = [
                'product_id' => $productId,
                'language_id' => $esId,
                'name' => $esTranslations[$i]['name'],
                'description' => $esTranslations[$i]['description'],
                'created_at' => $esTranslations[$i]['created_at'],
                'updated_at' => $esTranslations[$i]['updated_at'],
            ];

            // EN vacío
            $translations[] = [
                'product_id' => $productId,
                'language_id' => $enId,
                'name' => null,
                'description' => null,
                'created_at' => $esTranslations[$i]['created_at'],
                'updated_at' => $esTranslations[$i]['updated_at'],
            ];

            // FR vacío
            $translations[] = [
                'product_id' => $productId,
                'language_id' => $frId,
                'name' => null,
                'description' => null,
                'created_at' => $esTranslations[$i]['created_at'],
                'updated_at' => $esTranslations[$i]['updated_at'],
            ];
        }

        DB::table('tmp_product_translations')->insert($translations);
        $this->traduccionesInsertadasTmp += count($translations);

        $buffer = [];
    }

    private function resolvePath(string $csvPath): string
    {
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

        return implode(',', $filaCabecera) === self::CABECERA_ESPERADA;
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
        return $nombre !== '';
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

        fwrite(
            STDOUT,
            "Línea {$numeroLinea} | Leídas={$lineasLeidas} OK={$lineasOk} KO={$lineasKo}\n"
        );
    }

    private function printErrorConsola(int $numeroLinea, string $motivo): void
    {
        fwrite(STDERR, "[ERROR] Línea {$numeroLinea}: {$motivo}\n");
    }
}
