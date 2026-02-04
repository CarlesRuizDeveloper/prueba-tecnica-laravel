<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ImportMergeCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'import:merge';

    /**
     * The console command description.
     */
    protected $description = 'Consolida categorías, productos y traducciones desde tablas temporales a tablas finales';

    private const CHUNK_SIZE = 1000;

    public function handle(): int
    {
        $this->info('Iniciando consolidación TMP -> finales...');

        try {
            $tmpCategorias = (int) DB::table('tmp_categories')->count();
            $tmpProductos = (int) DB::table('tmp_products')->count();
            $tmpTraducciones = (int) DB::table('tmp_product_translations')->count();

            $this->line("TMP | Categories={$tmpCategorias} Products={$tmpProductos} Translations={$tmpTraducciones}");

            if ($tmpProductos === 0) {
                $this->error('[ERROR] Consolidación abortada: no hay productos en tablas temporales');
                Log::warning('Merge TMP abortado: tmp_products vacío', [
                    'tmpCategories' => $tmpCategorias,
                    'tmpProducts' => $tmpProductos,
                    'tmpTranslations' => $tmpTraducciones,
                ]);
                return self::FAILURE;
            }

            $esperadas = $tmpProductos * 3;
            if ($tmpTraducciones !== $esperadas) {
                $this->error("[ERROR] Consolidación abortada: traducciones TMP inválidas (esperadas={$esperadas}, actuales={$tmpTraducciones})");
                Log::error('Merge TMP abortado: conteo de traducciones no es correcto', [
                    'tmpProducts' => $tmpProductos,
                    'tmpTranslations' => $tmpTraducciones,
                    'expectedTranslations' => $esperadas,
                ]);
                return self::FAILURE;
            }

            $this->info('Prechecks OK');

            DB::transaction(function () use ($tmpCategorias): void {
                $this->info('Consolidando categorías...');

                $categoriasAntes = (int) DB::table('categories')->count();

                DB::table('tmp_categories')
                    ->orderBy('id')
                    ->chunkById(self::CHUNK_SIZE, function ($chunk): void {
                        $rows = $chunk->map(static function ($r) {
                            return [
                                'name' => $r->name,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ];
                        })->all();

                        if (! empty($rows)) {
                            DB::table('categories')->insertOrIgnore($rows);
                        }
                    }, column: 'id');

                $categoriasDespues = (int) DB::table('categories')->count();
                $categoriasNuevas = max(0, $categoriasDespues - $categoriasAntes);

                $this->info("Consolidación categories OK | Nuevas={$categoriasNuevas}");
            });

            $this->info('Vaciando tablas finales (truncate)...');

            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::statement('TRUNCATE TABLE product_translations');
            DB::statement('TRUNCATE TABLE products');
            DB::statement('SET FOREIGN_KEY_CHECKS=1');

            $this->info('Insertando products...');

            $productosInsertados = 0;

            DB::table('tmp_products')
                ->orderBy('id')
                ->chunkById(self::CHUNK_SIZE, function ($chunk) use (&$productosInsertados): void {
                    $idsTmp = $chunk->pluck('id')->all();

                    $rows = DB::table('tmp_products as tp')
                        ->join('tmp_categories as tc', 'tc.id', '=', 'tp.category_id')
                        ->join('categories as c', 'c.name', '=', 'tc.name')
                        ->whereIn('tp.id', $idsTmp)
                        ->select([
                            'tp.id as id',
                            'c.id as category_id',
                            'tp.price as price',
                            'tp.stock as stock',
                            'tp.last_sold_at as last_sold_at',
                            'tp.created_at as created_at',
                            'tp.updated_at as updated_at',
                        ])
                        ->orderBy('tp.id')
                        ->get()
                        ->map(fn($r) => (array) $r)
                        ->all();

                    if (! empty($rows)) {
                        DB::table('products')->insert($rows);
                        $productosInsertados += count($rows);

                        if ($productosInsertados % 50000 === 0) {
                            $this->line("Consolidación products | Insertados={$productosInsertados}");
                        }
                    }
                }, column: 'id');

            $this->info('Insertando product_translations...');

            $translationsInsertadas = 0;

            DB::table('tmp_product_translations')
                ->orderBy('id')
                ->chunkById(self::CHUNK_SIZE, function ($chunk) use (&$translationsInsertadas): void {
                    $rows = $chunk->map(static function ($r) {
                        return [
                            'product_id' => $r->product_id,
                            'language_id' => $r->language_id,
                            'name' => $r->name,
                            'description' => $r->description,
                            'created_at' => $r->created_at,
                            'updated_at' => $r->updated_at,
                        ];
                    })->all();

                    if (! empty($rows)) {
                        DB::table('product_translations')->insert($rows);

                        $translationsInsertadas += count($rows);

                        if ($translationsInsertadas % 50000 === 0) {
                            $this->line("Consolidación translations | Insertadas={$translationsInsertadas}");
                        }
                    }
                }, column: 'id');

            $this->info("Consolidación OK | Products={$productosInsertados} Translations={$translationsInsertadas}");

            Log::info('Merge TMP OK', [
                'tmpCategories' => $tmpCategorias,
                'tmpProducts' => $tmpProductos,
                'tmpTranslations' => $tmpTraducciones,
                'productsInserted' => $productosInsertados,
                'translationsInserted' => $translationsInsertadas,
            ]);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('[ERROR] Consolidación KO: ' . $e->getMessage());

            Log::error('Merge TMP KO', [
                'error' => $e->getMessage(),
                'exception' => $e,
                'db' => env('DB_DATABASE'),
            ]);

            return self::FAILURE;
        }
    }
}
