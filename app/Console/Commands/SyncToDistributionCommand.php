<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Finder\Finder;

class SyncToDistributionCommand extends Command
{
    /**
     * اسم وتوقيع الأمر في سطر الأوامر
     *
     * @var string
     */
    protected $signature = 'app:sync-dist {--target=C:\PandaDistribution\app : مسار مجلد التوزيع المستهدف}';

    /**
     * وصف وظيفة الأمر
     *
     * @var string
     */
    protected $description = 'مزامنة كود المشروع الأصلي إلى حزمة التوزيع المحمولة مع حماية بيانات العميل والإعدادات';

    /**
     * تنفيذ الأمر البرمجي
     */
    public function handle(): int
    {
        $sourcePath = base_path();
        $targetPath = rtrim($this->option('target'), '/\\');

        $this->info('====================================================');
        $this->info('  بدء مزامنة كود المشروع إلى مجلد التوزيع المحمول   ');
        $this->info('====================================================');

        // 1. التحقق من وجود مجلد التوزيع المستهدف
        if (!File::isDirectory($targetPath)) {
            $this->error("❌ المجلد المستهدف غير موجود: {$targetPath}");
            $this->line("يرجى التأكد من إنشاء مسار C:\\PandaDistribution\\app أولاً.");
            return self::FAILURE;
        }

        // 2. بوابة الأمان: التحقق من وجود زوج نواة الأمان الموقعة قبل حذف أي مصدر خام
        $sourcePhar = $sourcePath . DIRECTORY_SEPARATOR . 'panda_core.phar';
        $sourcePubKey = $sourcePath . DIRECTORY_SEPARATOR . 'panda_core.phar.pubkey';
        $targetPhar = $targetPath . DIRECTORY_SEPARATOR . 'panda_core.phar';
        $targetPubKey = $targetPath . DIRECTORY_SEPARATOR . 'panda_core.phar.pubkey';
        $sourceCoreEngine = $sourcePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'core_src' . DIRECTORY_SEPARATOR . 'PandaSecurityEngine.php';

        $sourceHasPhar = File::exists($sourcePhar);
        $sourceHasPubKey = File::exists($sourcePubKey);
        if ($sourceHasPhar !== $sourceHasPubKey) {
            $this->error('❌ تم العثور على أحد ملفَي النواة فقط في المشروع (panda_core.phar بدون .pubkey أو العكس).');
            $this->line('يرجى إعادة تشغيل: php build_phar.php ثم إعادة المزامنة.');
            return self::FAILURE;
        }

        $sourceHasPharPair = $sourceHasPhar && $sourceHasPubKey;
        $targetHasPharPair = File::exists($targetPhar) && File::exists($targetPubKey);
        if (!$sourceHasPharPair && !$targetHasPharPair) {
            $this->error('❌ لم يتم العثور على ملفَي النواة الموقعة (panda_core.phar و panda_core.phar.pubkey) لا في المشروع ولا في مجلد التوزيع.');
            $this->line('تم إيقاف المزامنة لحماية العميل من توقف النظام. شغّل أولاً: php build_phar.php');
            return self::FAILURE;
        }

        if ($sourceHasPharPair && File::exists($sourceCoreEngine) && filemtime($sourceCoreEngine) > filemtime($sourcePhar)) {
            $this->warn('⚠ تنبيه: ملف app/core_src/PandaSecurityEngine.php أحدث من panda_core.phar! يُفضّل إعادة تشغيل: php build_phar.php');
        }

        if (File::exists($sourcePath . DIRECTORY_SEPARATOR . 'license_private.key')) {
            $this->warn('⚠ تنبيه أمني: وُجد license_private.key في جذر المشروع (سيتم استبعاده من النسخ). يُنصح بنقله إلى storage/license_private.key.');
        }

        // 3. تنظيف كاش لارافيل بالكامل لضمان عدم نقل إعدادات الكاش القديمة
        $this->comment('1. تنظيف كاش لارافيل في المشروع الحالي...');
        Artisan::call('optimize:clear');
        $this->line(Artisan::output());

        // 4. تحديد المجلدات والملفات المستبعدة لحماية بيانات العميل وأدوات الأمان والتطوير
        $excludedDirs = [
            'storage',
            'node_modules',
            '.git',
            'bootstrap/cache',
            'app/core_src',
            'public/storage',
            'tests',
            'docs',
        ];

        $excludedRelativeFiles = [
            'build_phar.php',
            'license_private.key',
            'phpunit.xml',
            'generate-tree.php',
            'project_tree_filtered.txt',
            'app/Console/Commands/GenerateLicenseCommand.php',
            'app/Console/Commands/GenerateLicenseKeysCommand.php',
            'app/Console/Commands/SyncToDistributionCommand.php',
        ];

        // تنظيف محدود لمجلد public/assets القديم في التوزيع فقط إذا كان الجديد جاهزاً في المصدر
        $sourceAssetsDir = $sourcePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
        $targetAssetsDir = $targetPath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
        if (File::isDirectory($sourceAssetsDir) && File::isDirectory($targetAssetsDir)) {
            File::cleanDirectory($targetAssetsDir);
            $this->line('✔ تم تنظيف ملفات public/assets القديمة في مجلد التوزيع.');
        }

        // 5. تجهيز محرك البحث وتحديد الملفات والمجلدات المسموح بنقلها
        $this->comment('2. مسح ونقل الملفات البرمجية المحدثة...');

        $finder = new Finder();
        $finder->in($sourcePath)
            ->ignoreDotFiles(false)
            // استبعاد مجلدات التطوير والبيانات الحساسة ومصدر النواة الخام
            ->exclude($excludedDirs)
            // استبعاد ملفات الإعدادات والمفتاح الخاص
            ->notName('.env')
            ->notName('.env.example')
            ->notName('.gitignore')
            ->notName('license_private.key');

        $copiedCount = 0;

        foreach ($finder as $item) {
            $relativePath = $item->getRelativePathname();
            $normalizedPath = str_replace('\\', '/', $relativePath);

            // حماية إضافية على ويندوز لتجاوز أي مسار أو رابط داخل المجلدات المستبعدة (مثل public/storage)
            if ($this->isExcludedPath($normalizedPath, $excludedDirs, $excludedRelativeFiles)) {
                continue;
            }

            $destination = $targetPath . DIRECTORY_SEPARATOR . $relativePath;

            if ($item->isDir()) {
                if (!File::isDirectory($destination)) {
                    File::makeDirectory($destination, 0755, true, true);
                }
            } else {
                $destDir = dirname($destination);
                if (!File::isDirectory($destDir)) {
                    File::makeDirectory($destDir, 0755, true, true);
                }
                File::copy($item->getRealPath(), $destination);
                $copiedCount++;
            }
        }

        // 6. تنظيف أي نسخ سابقة من الملفات الحساسة أو التطويرية داخل مجلد التوزيع
        if (File::exists($targetPhar) && File::exists($targetPubKey)) {
            $this->cleanupRestrictedArtifacts($targetPath);
        } else {
            $this->error('❌ لم يتم التحقق من وجود panda_core.phar و panda_core.phar.pubkey في التوزيع؛ تم تأجيل حذف app/core_src.');
            return self::FAILURE;
        }

        // 7. تنظيف مراجع أوامر التطوير الثلاثة فقط من خريطة الأصناف داخل التوزيع دون المساس بباقي الحزم أو $baseDir
        $this->cleanDistributionClassmap($targetPath);

        // تنبيه إن وُجدت ملفات SQLite قديمة في مجلد التوزيع (العملاء يعملون على MySQL)
        $targetDbDir = $targetPath . DIRECTORY_SEPARATOR . 'database';
        if (File::isDirectory($targetDbDir)) {
            $sqliteFiles = glob($targetDbDir . DIRECTORY_SEPARATOR . '*.sqlite*');
            if (!empty($sqliteFiles)) {
                $this->warn('⚠ ملاحظة: توجد ملفات SQLite قديمة داخل مجلد database في التوزيع (لم تُحذف تلقائياً؛ يمكن حذفها يدوياً لأن العملاء يعملون على MySQL).');
            }
        }

        // 8. تأمين مجلد bootstrap/cache نظيفاً في مجلد التوزيع
        $distCacheDir = $targetPath . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'cache';
        if (!File::isDirectory($distCacheDir)) {
            File::makeDirectory($distCacheDir, 0755, true, true);
        }

        // حذف أي ملفات كاش متبقية داخل مجلد كاش التوزيع عدا .gitignore
        $cacheFiles = File::files($distCacheDir);
        foreach ($cacheFiles as $file) {
            if ($file->getFilename() !== '.gitignore') {
                File::delete($file->getRealPath());
            }
        }

        $this->info("✔ تم نسخ وتحديث {$copiedCount} ملفاً بنجاح.");
        $this->info('✔ تم عزل storage و .env و app/core_src وأدوات التراخيص وملفات SQLite و public/storage.');
        $this->info('====================================================');
        $this->info('✅ اكتملت المزامنة بنجاح! حزمة التوزيع جاهزة للـ Compile في Inno Setup.');
        $this->info('====================================================');

        return self::SUCCESS;
    }

    /**
     * فحص ما إذا كان المسار النسبي مستبعداً من المزامنة.
     *
     * @param array<int, string> $excludedDirs
     * @param array<int, string> $excludedRelativeFiles
     */
    private function isExcludedPath(string $normalizedPath, array $excludedDirs, array $excludedRelativeFiles): bool
    {
        foreach ($excludedDirs as $dir) {
            if ($normalizedPath === $dir || str_starts_with($normalizedPath, $dir . '/')) {
                return true;
            }
        }

        if (in_array($normalizedPath, $excludedRelativeFiles, true)) {
            return true;
        }

        // استبعاد ملفات قواعد بيانات SQLite التجريبية (النسخة الأوفلاين تستخدم MySQL)
        if (str_starts_with($normalizedPath, 'database/') && preg_match('/\.sqlite(-shm|-wal|-journal)?$/i', $normalizedPath) === 1) {
            return true;
        }

        return false;
    }

    /**
     * إزالة النسخ القديمة من الملفات الحساسة والتطويرية إن كانت قد نُسخت للتوزيع سابقاً.
     */
    private function cleanupRestrictedArtifacts(string $targetPath): void
    {
        $restrictedDirs = [
            'app/core_src',
            'tests',
            'docs',
        ];

        foreach ($restrictedDirs as $dir) {
            $fullPath = $targetPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dir);
            if (File::isDirectory($fullPath)) {
                File::deleteDirectory($fullPath);
                $this->line("✔ تم حذف المجلد غير المسموح به من التوزيع: {$dir}");
            }
        }

        $restrictedFiles = [
            'build_phar.php',
            'license_private.key',
            'phpunit.xml',
            'generate-tree.php',
            'project_tree_filtered.txt',
            'app/Console/Commands/GenerateLicenseCommand.php',
            'app/Console/Commands/GenerateLicenseKeysCommand.php',
            'app/Console/Commands/SyncToDistributionCommand.php',
        ];

        foreach ($restrictedFiles as $file) {
            $fullPath = $targetPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
            if (File::exists($fullPath)) {
                File::delete($fullPath);
                if ($file === 'license_private.key') {
                    $this->warn('⚠ تنبيه أمني حرج: تم العثور على license_private.key في جذر التوزيع وحذفه فوراً!');
                } else {
                    $this->line("✔ تم حذف الملف المستبعد من التوزيع: {$file}");
                }
            }
        }
    }

    /**
     * إزالة مراجع الأوامر المستبعدة فقط من autoload_classmap.php في التوزيع لمنع أخطاء الملفات المفقودة.
     */
    private function cleanDistributionClassmap(string $targetPath): void
    {
        $classmapPath = $targetPath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_classmap.php';
        if (!File::exists($classmapPath)) {
            return;
        }

        $content = File::get($classmapPath);
        $excludedEntries = [
            "'App\\\\Console\\\\Commands\\\\GenerateLicenseCommand'",
            "'App\\\\Console\\\\Commands\\\\GenerateLicenseKeysCommand'",
            "'App\\\\Console\\\\Commands\\\\SyncToDistributionCommand'",
        ];

        $totalRemoved = 0;
        $updated = $content;

        foreach ($excludedEntries as $entry) {
            $pattern = '/^\s*' . preg_quote($entry, '/') . '\s*=>.*(?:\r\n|\r|\n)?/m';
            $result = preg_replace($pattern, '', $updated, -1, $removed);
            if ($result !== null) {
                $updated = $result;
                $totalRemoved += $removed;
            }
        }

        if ($totalRemoved > 0 && $updated !== $content) {
            File::put($classmapPath, $updated);
            $this->line("✔ تم تنظيف {$totalRemoved} مرجعاً لأوامر التطوير من autoload_classmap.php في التوزيع.");
        }
    }
}