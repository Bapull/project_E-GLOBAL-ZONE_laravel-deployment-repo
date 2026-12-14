<?php

namespace App\Library\Services;

use App\Models\Setting;

class Preference
{
    public function getPreference()
    {
        return Setting::orderByDesc('setting_date')->get()->first();
    }
}
