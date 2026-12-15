<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->id();
            $table->string('model', 50)->comment('كود نوع المستند مثل sales_invoice أو voucher_receipt');
            $table->foreignId('cost_center_id')->nullable()->constrained('cost_centers')->nullOnDelete();
            $table->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
            $table->unsignedSmallInteger('period_year')->nullable()->comment('سنة الفترة المحاسبية أو الميلادية');
            $table->unsignedTinyInteger('period_month')->nullable()->comment('شهر الفترة عند التصفير الشهري');
            $table->string('scope_key', 100)->unique()->comment('المفتاح الفريد الحاسم للنطاق: المستند + مركز التكلفة + الفترة');
            $table->string('format', 100)->comment('قالب الترقيم مثل {PREFIX}-INV-{Y}-{00000}');
            $table->string('reset_frequency', 20)->default('yearly')->comment('دورية التصفير: yearly | monthly | never');
            $table->unsignedBigInteger('next_value')->default(1)->comment('القيمة التسلسلية التالية');
            $table->softDeletes();
            $table->timestamps();

            $table->index(['model', 'cost_center_id']);
            $table->index(['model', 'fiscal_year_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
