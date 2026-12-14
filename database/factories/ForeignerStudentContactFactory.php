<?php

namespace Database\Factories;

use App\Models\Student_foreigner;
use App\Models\Student_foreigners_contact;
use Illuminate\Database\Eloquent\Factories\Factory;

class ForeignerStudentContactFactory extends Factory
{
    protected $model = Student_foreigners_contact::class;

    public function definition(): array
    {
        $std_for = Student_foreigner::factory()->make();
        $std_for_id = $std_for->std_for_id;
        $std_for->save();

        return [
            'std_for_id' => $std_for_id,
            'std_for_phone' => $this->faker->unique()->cellPhoneNumber,
            'std_for_mail' => $this->faker->unique()->safeEmail,
            'std_for_zoom_id' => $this->faker->unique()->numberBetween(1000000000, 9999999999),
        ];
    }
}
