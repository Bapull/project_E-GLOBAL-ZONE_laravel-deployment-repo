<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateRestrictedStudentKoreansTable extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('restricted_student_koreans', function (Blueprint $table) {
            $table->bigIncrements('restrict_id');
            $table->unsignedBigInteger('restrict_std_kor');
            $table->string('restrict_reason');
            $table->dateTime('restrict_start_date')->useCurrent();
            $table->dateTime('restrict_end_date');
            $table->timestamps();

            /* 외래키 설정 */
            $table->foreign('restrict_std_kor')
                ->references('std_kor_id')
                ->on('student_koreans')
                ->onDelete('cascade')
                ->onUpdate('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restricted_student_koreans');
    }
}
