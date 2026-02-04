<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ProductQueryService
{
    public function getByCategoryAndLocale(int $categoryId, string $locale): array
    {
        return DB::table('products')
            ->join('product_translations', 'product_translations.product_id', '=', 'products.id')
            ->join('languages', 'languages.id', '=', 'product_translations.language_id')
            ->where('products.category_id', $categoryId)
            ->where('languages.code', $locale)
            ->select([
                'products.id',
                'products.category_id',
                'products.price',
                'products.stock',
                'products.last_sold_at',
                'product_translations.name',
                'product_translations.description',
            ])
            ->orderBy('products.id')
            ->get()
            ->toArray();
    }

    public function getByIdAndLocale(int $productId, string $locale): ?array
    {
        $fila = DB::table('products')
            ->join('product_translations', 'product_translations.product_id', '=', 'products.id')
            ->join('languages', 'languages.id', '=', 'product_translations.language_id')
            ->where('products.id', $productId)
            ->where('languages.code', $locale)
            ->select([
                'products.id',
                'products.category_id',
                'products.price',
                'products.stock',
                'products.last_sold_at',
                'product_translations.name',
                'product_translations.description',
            ])
            ->first();

        if ($fila === null) {
            return null;
        }

        return (array) $fila;
    }
}
