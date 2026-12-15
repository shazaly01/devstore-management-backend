<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Services\SequenceService;
use Illuminate\Database\Seeder;

class SequenceSeeder extends Seeder
{
    /**
     * تهيئة ومزامنة تسلسلات الترقيم الافتراضية للمستندات المالية والتجارية الأساسية.
     */
    public function run(): void
    {
        app(SequenceService::class)->syncDefaultSequences();

        if ($this->command) {
            $this->command->info('تم تهيئة ومزامنة تسلسلات الترقيم الافتراضية بنجاح.');
        }
    }
}
