<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PriceListSeeder extends Seeder
{
    /**
     * إضافة الفئتين الافتراضيتين إن لم تُنشآ من قبل فقط، حتى لا يُلغى تعديل العميل لأسمائهما أو حذفه لهما.
     */
    public function run(): void
    {
        foreach ([1 => 'قائمة عملاء A', 2 => 'قائمة عملاء B'] as $id => $name) {
            DB::table('price_lists')->insertOrIgnore([
                'id'         => $id,
                'name'       => $name,
                'is_default' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
