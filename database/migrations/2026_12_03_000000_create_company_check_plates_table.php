<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Kompaniya tekshiruvi" sahifasi: har bir ishda (job_runs) tekshirilgan
 * avtoraqam va natijasi. Mintrans Avtoraqam jadvallaridan (mintrans_found,
 * mintrans_not_found) mustaqil — ish o'chirilsa, qatorlari ham o'chadi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_check_plates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_run_id')->constrained()->cascadeOnDelete();
            $table->string('plate', 16);
            $table->json('excel_companies'); // [{name, inn}] — Excel'da shu raqam turgan qatorlardagi kompaniyalar
            $table->string('status', 16)->index();
            $table->json('licenses')->nullable(); // amaldagi litsenziyalar (MintransClient::search() + inn)
            $table->string('message')->nullable();
            $table->timestamps();

            $table->unique(['job_run_id', 'plate']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_check_plates');
    }
};
