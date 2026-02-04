<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\ProductQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function getByCategory(Request $request, int $category, ProductQueryService $productQueryService): JsonResponse
    {
        $localeRecibido = $request->query('locale');

        $localePermitidos = ['es', 'en', 'fr'];

        if ($localeRecibido !== null) {
            $localeRecibido = strtolower((string) $localeRecibido);

            if (!in_array($localeRecibido, $localePermitidos, true)) {
                return response()->json([
                    'message' => 'Locale no soportado',
                    'allowed_locales' => $localePermitidos,
                ], 422);
            }
        }

        $localeEfectivo = $localeRecibido ?? (string) config('app.locale', 'en');

        $existeCategoria = Category::query()->whereKey($category)->exists();

        if (!$existeCategoria) {
            return response()->json([
                'message' => 'Categoría no encontrada',
            ], 404);
        }

        $productos = $productQueryService->getByCategoryAndLocale($category, $localeEfectivo);

        return response()->json([
            'category_id' => $category,
            'locale' => $localeEfectivo,
            'products' => $productos,
        ]);
    }

    public function getById(Request $request, int $product, ProductQueryService $productQueryService): JsonResponse
    {
        $localeRecibido = $request->query('locale');

        $localePermitidos = ['es', 'en', 'fr'];

        if ($localeRecibido !== null) {
            $localeRecibido = strtolower((string) $localeRecibido);

            if (!in_array($localeRecibido, $localePermitidos, true)) {
                return response()->json([
                    'message' => 'Locale no soportado',
                    'allowed_locales' => $localePermitidos,
                ], 422);
            }
        }

        $localeEfectivo = $localeRecibido ?? (string) config('app.locale', 'en');

        $producto = $productQueryService->getByIdAndLocale($product, $localeEfectivo);

        if ($producto === null) {
            return response()->json([
                'message' => 'Producto no encontrado',
            ], 404);
        }

        return response()->json([
            'product_id' => $product,
            'locale' => $localeEfectivo,
            'product' => $producto,
        ]);
    }
}
