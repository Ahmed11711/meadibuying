<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // مرآة للشيت: بتتبدل بالكامل مع كل قراءة، فأي تعديل أو حذف هناك بيظهر هنا.
        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $t->string('tab', 200);
            $t->unsignedInteger('row_number');
            $t->date('date')->nullable()->index();
            $t->text('name')->nullable();       // مشفر
            $t->text('phone')->nullable();      // مشفر
            $t->char('phone_key', 64)->nullable()->index(); // بصمة للمقارنة من غير كشف الرقم
            $t->string('course', 200)->nullable();
            $t->decimal('price', 12, 2)->nullable();
            $t->string('payment', 100)->nullable();
            $t->string('payment_type', 20);     // full | installment | installment_payment | missing
            $t->string('source', 200)->nullable();
            $t->string('code_key', 100)->nullable()->index();
            $t->string('moderator', 100)->nullable();
            $t->json('issues')->nullable();
            $t->unsignedInteger('duplicate_of')->nullable();
        });

        Schema::create('sheet_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 200);
            $t->string('code_key', 100)->index();
            $t->string('campaign', 300)->nullable();
            $t->string('adset', 300)->nullable();
        });

        // الربط اليدوي. ad_id فاضي = المصدر ده مش إعلان.
        Schema::create('code_links', function (Blueprint $t) {
            $t->id();
            $t->string('account_id', 40);
            $t->string('code_key', 100);
            $t->string('ad_id', 32)->nullable();
            $t->timestamps();
            $t->unique(['account_id', 'code_key']);
        });

        Schema::create('sheet_syncs', function (Blueprint $t) {
            $t->id();
            $t->boolean('ok');
            $t->unsignedInteger('rows')->default(0);
            $t->string('error', 1000)->nullable();
            $t->timestamp('finished_at');
        });
    }

    public function down(): void
    {
        foreach (['sheet_syncs', 'code_links', 'sheet_codes', 'sales'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
