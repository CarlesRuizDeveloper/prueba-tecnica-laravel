<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class LanguagesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $now = Carbon::now();

        DB::table('languages')->insert([
            [
                'code' => 'es',
                'name' => 'Español',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'en',
                'name' => 'English',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'fr',
                'name' => 'Français',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }
}
