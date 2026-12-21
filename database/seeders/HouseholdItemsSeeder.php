<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class HouseholdItemsSeeder extends Seeder
{
    /**
     * بذر التصنيف العام والوحدات الثلاث والأصناف الـ 32 من كشف الأسعار بشكل آمن وقابل لإعادة التشغيل.
     */
    public function run(): void
    {
        $items = $this->catalogRows();

        $summary = DB::transaction(function () use ($items): array {
            $category = $this->ensureGeneralCategory();

            $pieceUnit  = $this->ensureUnit('حبة', 'ح');
            $dozenUnit  = $this->ensureUnit('دستة', 'د');
            $cartonUnit = $this->ensureUnit('كرتونة', 'ك');

            $createdItems = 0;
            $updatedItems = 0;

            foreach ($items as $row) {
                $dozensPerCarton = (int) $row['dozens_per_carton'];
                $dozenPrice      = (float) $row['dozen_price'];
                $cartonPrice     = (float) $row['carton_price'];
                $piecePrice      = round($dozenPrice / 12, 2);
                $cartonFactor    = $dozensPerCarton * 12;

                $item = Item::withTrashed()->firstOrNew([
                    'name' => $row['name'],
                ]);

                $isNew = !$item->exists;

                if ($isNew) {
                    $item->fill([
                        'category_id'           => $category->id,
                        'category_path'         => $category->path,
                        'item_type'             => 'product',
                        'profit_margin'         => 0.00,
                        'purchase_currency_id'  => null,
                        'pricing_policy'        => 'manual',
                        'min_margin_percentage' => 0.00,
                        'rounding_rule'         => 'none',
                        'base_unit_id'          => $pieceUnit->id,
                        'is_active'             => true,
                        'is_composite'          => false,
                        'track_batches'         => false,
                        'expiry_date'           => null,
                    ]);
                    $item->save();
                    $createdItems++;
                } else {
                    if ($item->trashed()) {
                        $item->restore();
                    }

                    $item->fill([
                        'category_id'   => $category->id,
                        'category_path' => $category->path,
                        'base_unit_id'  => $pieceUnit->id,
                        'is_active'     => true,
                    ]);
                    $item->save();
                    $updatedItems++;
                }

                $this->ensureItemUnit($item, $pieceUnit, 1.0, $piecePrice);
                $this->ensureItemUnit($item, $dozenUnit, 12.0, $dozenPrice);
                $this->ensureItemUnit($item, $cartonUnit, (float) $cartonFactor, $cartonPrice);
            }

            return [
                'category' => $category->name,
                'created'  => $createdItems,
                'updated'  => $updatedItems,
                'total'    => count($items),
            ];
        });

        if ($this->command) {
            $this->command->info(
                "تم تنفيذ HouseholdItemsSeeder بنجاح: التصنيف ({$summary['category']})، الوحدات (حبة / دستة / كرتونة)، "
                . "إجمالي الأصناف ({$summary['total']}) — جديد ({$summary['created']})، محدّث ({$summary['updated']})."
            );
        }
    }

    /**
     * ضمان وجود التصنيف العام وتفعيله واكتمال مساره الشجري.
     */
    private function ensureGeneralCategory(): Category
    {
        $category = Category::withTrashed()->firstOrCreate(
            ['name' => 'تصنيف عام'],
            [
                'parent_id' => null,
                'is_active' => true,
            ]
        );

        if ($category->trashed()) {
            $category->restore();
        }

        if (!$category->is_active) {
            $category->update(['is_active' => true]);
        }

        if (empty($category->path)) {
            $category->updatePath();
            $category->refresh();
        }

        return $category;
    }

    /**
     * ضمان وجود الوحدة في دليل الوحدات وتفعيلها دون تكرار.
     */
    private function ensureUnit(string $name, string $shortName): Unit
    {
        $unit = Unit::withTrashed()->firstOrCreate(
            ['name' => $name],
            [
                'short_name' => $shortName,
                'is_active'  => true,
            ]
        );

        if ($unit->trashed()) {
            $unit->restore();
        }

        if (!$unit->is_active || empty($unit->short_name)) {
            $unit->fill([
                'is_active'  => true,
                'short_name' => $unit->short_name ?: $shortName,
            ])->save();
        }

        return $unit;
    }

    /**
     * ضمان ربط وحدة القياس بالصنف مع الحفاظ على التكلفة اليدوية إن كانت مسجلة مسبقاً.
     */
    private function ensureItemUnit(Item $item, Unit $unit, float $factor, float $price): void
    {
        $itemUnit = ItemUnit::withTrashed()->firstOrNew([
            'item_id' => $item->id,
            'unit_id' => $unit->id,
        ]);

        if (!$itemUnit->exists) {
            $itemUnit->fill([
                'conversion_factor' => $factor,
                'cost'              => 0.0000,
                'foreign_cost'      => null,
                'price'             => $price,
            ]);
            $itemUnit->save();

            return;
        }

        if ($itemUnit->trashed()) {
            $itemUnit->restore();
        }

        $itemUnit->fill([
            'conversion_factor' => $factor,
            'price'             => $price,
        ])->save();
    }

    /**
     * قائمة الأصناف الـ 32 المستخرجة حرفياً من كشف الأسعار المرفق.
     *
     * @return array<int, array{name: string, dozens_per_carton: int, carton_price: float, dozen_price: float}>
     */
    private function catalogRows(): array
    {
        return [
            ['name' => 'كورا صغيرة بغطا',      'dozens_per_carton' => 6,  'carton_price' => 360000, 'dozen_price' => 60000],
            ['name' => 'صحن عصيدة',            'dozens_per_carton' => 5,  'carton_price' => 400000, 'dozen_price' => 80000],
            ['name' => 'صحن مربع 10',          'dozens_per_carton' => 8,  'carton_price' => 400000, 'dozen_price' => 50000],
            ['name' => 'صحن مربع 9',           'dozens_per_carton' => 12, 'carton_price' => 480000, 'dozen_price' => 40000],
            ['name' => 'صحن مربع 8',           'dozens_per_carton' => 18, 'carton_price' => 540000, 'dozen_price' => 30000],
            ['name' => 'صحن مربع 7',           'dozens_per_carton' => 30, 'carton_price' => 540000, 'dozen_price' => 18000],
            ['name' => 'درج رباعي',            'dozens_per_carton' => 12, 'carton_price' => 264000, 'dozen_price' => 22000],
            ['name' => 'عياشة قلوب',           'dozens_per_carton' => 12, 'carton_price' => 420000, 'dozen_price' => 35000],
            ['name' => 'عياشة راتان',          'dozens_per_carton' => 8,  'carton_price' => 400000, 'dozen_price' => 50000],
            ['name' => 'عياشة برونتو',         'dozens_per_carton' => 10, 'carton_price' => 200000, 'dozen_price' => 20000],
            ['name' => 'طقم ثلاجة مربع',       'dozens_per_carton' => 30, 'carton_price' => 390000, 'dozen_price' => 13000],
            ['name' => 'تركية صغيرة مع ستيكر', 'dozens_per_carton' => 10, 'carton_price' => 440000, 'dozen_price' => 44000],
            ['name' => 'طقم صواني ثلاثي',      'dozens_per_carton' => 12, 'carton_price' => 480000, 'dozen_price' => 40000],
            ['name' => 'جك كبير',              'dozens_per_carton' => 30, 'carton_price' => 300000, 'dozen_price' => 10000],
            ['name' => 'جك وسط',               'dozens_per_carton' => 36, 'carton_price' => 162000, 'dozen_price' => 4500],
            ['name' => 'جك صغير',              'dozens_per_carton' => 36, 'carton_price' => 108000, 'dozen_price' => 3000],
            ['name' => 'جك كرستال',            'dozens_per_carton' => 12, 'carton_price' => 240000, 'dozen_price' => 20000],
            ['name' => 'كاسة جك',              'dozens_per_carton' => 40, 'carton_price' => 480000, 'dozen_price' => 12000],
            ['name' => 'كاسة مسكة',            'dozens_per_carton' => 10, 'carton_price' => 260000, 'dozen_price' => 26000],
            ['name' => 'سرويس صغير',           'dozens_per_carton' => 13, 'carton_price' => 416000, 'dozen_price' => 32000],
            ['name' => 'سرويس كبير',           'dozens_per_carton' => 9,  'carton_price' => 495000, 'dozen_price' => 55000],
            ['name' => 'عصارة ليمون',          'dozens_per_carton' => 16, 'carton_price' => 288000, 'dozen_price' => 18000],
            ['name' => 'صحن شطة',              'dozens_per_carton' => 36, 'carton_price' => 414000, 'dozen_price' => 11500],
            ['name' => 'سلة قمامة',            'dozens_per_carton' => 24, 'carton_price' => 360000, 'dozen_price' => 15000],
            ['name' => 'شوكة',                 'dozens_per_carton' => 40, 'carton_price' => 250000, 'dozen_price' => 6250],
            ['name' => 'ملعقة',                'dozens_per_carton' => 40, 'carton_price' => 250000, 'dozen_price' => 6250],
            ['name' => 'عصيدة فراشة',          'dozens_per_carton' => 12, 'carton_price' => 324000, 'dozen_price' => 27000],
            ['name' => 'جردل 3 كيلو',          'dozens_per_carton' => 4,  'carton_price' => 240000, 'dozen_price' => 60000],
            ['name' => 'جردل 5 كيلو',          'dozens_per_carton' => 4,  'carton_price' => 380000, 'dozen_price' => 95000],
            ['name' => 'جردل 7 كيلو',          'dozens_per_carton' => 2,  'carton_price' => 240000, 'dozen_price' => 120000],
            ['name' => 'جردل 10 كيلو',         'dozens_per_carton' => 2,  'carton_price' => 370000, 'dozen_price' => 185000],
            ['name' => 'صفاية اطباق',          'dozens_per_carton' => 2,  'carton_price' => 360000, 'dozen_price' => 180000],
        ];
    }
}
