<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\Student_foreigner;
use Illuminate\Database\Eloquent\Factories\Factory;

class ForeignerStudentFactory extends Factory
{
    protected $model = Student_foreigner::class;

    public function definition(): array
    {
        $depts = Department::pluck('dept_id')->toArray();

        return [
            'std_for_id' => $this->faker->unique()->randomNumber(7, true),
            'password' => '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', // password
            'std_for_dept' => $this->faker->randomElement($depts),
            'std_for_name' => $this->faker->name,
            'std_for_lang' => $this->faker->randomElement(['영어', '일본어', '중국어']),
            'std_for_country' => $this->faker->randomElement(['프랑스', '일본', '중국', '대만', '러시아', '필리핀']),
        ];
    }
}
