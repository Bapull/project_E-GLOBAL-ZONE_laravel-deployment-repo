<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateStudentForeignersTable extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('student_foreigners', function (Blueprint $table) {
            $table->unsignedBigInteger('std_for_id');
            $table->string('password');
            $table->unsignedBigInteger('std_for_dept');
            $table->string('std_for_name');
            $table->string('std_for_lang');
            $table->string('std_for_country');
            $table->unsignedBigInteger('std_for_num_of_delay_permission')->default(0);
            $table->unsignedBigInteger('std_for_num_of_delay_input')->default(0);
            $table->unsignedTinyInteger('std_for_state_of_favorite')->default(0);
            $table->rememberToken();
            $table->timestamps();

            /* 기본키 설정 */
            $table->primary('std_for_id');

            /* 외래키 설정 */
            $table->foreign('std_for_dept')
                ->references('dept_id')
                ->on('departments')
                ->onUpdate('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_foreigners');
    }
}
