<?php

use App\Models\Skill;
use App\Models\WorkerProfile;
use Database\Seeders\SkillSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Ensure curated skills exist, move any real non-curated worker skills to custom_skills,
     * and remove test/unvetted rows from the global skills catalog.
     */
    public function up(): void
    {
        $curatedNames = [
            'Carpentry & Cabinet Making',
            'Masonry (Hollow Block Laying)',
            'Concrete Mixing & Plastering',
            'Electrical Wiring & Installation',
            'Plumbing & Pipe Fitting',
            'House Painting & Varnishing',
            'Welding & Metal Fabrication',
            'Roofing & Gutter Installation',
            'Tile Setting',
            'Housekeeping & Deep Cleaning',
            'Cooking & Meal Prep',
            'Laundry & Ironing',
            'Nanny & Babysitting',
            'Elderly Care & Companionship',
            'Gardening & Lawn Care',
            'Rice Planting & Harvesting',
            'Coconut Harvesting & Copra Making',
            'Vegetable & Fruit Farming',
            'Livestock & Poultry Raising',
            'Fishery & Net Repair',
            'Hair Cutting & Styling',
            'Manicure & Pedicure',
            'Therapeutic Massage (Hilot)',
            'Makeup Artistry',
            'Aircon Cleaning & Repair',
            'Home Appliance Repair',
            'Mobile Phone & Laptop Repair',
            'Motorcycle Mechanics',
            'Tricycle Driving & Rental',
            'Motorcycle Delivery & Courier',
            'Light Vehicle Driving (Car/SUV)',
            'Heavy Truck Driving',
            'Tailoring & Dressmaking',
            'Upholstery & Furniture Repair',
            'Event Decorating & Balloon Styling',
        ];

        $curatedLower = array_map(fn (string $n) => mb_strtolower($n), $curatedNames);

        DB::transaction(function () use ($curatedLower) {
            (new SkillSeeder())->run();

            $nonCurated = Skill::with('workers')
                ->get()
                ->filter(fn (Skill $s) => !in_array(mb_strtolower(trim($s->name)), $curatedLower, true));

            foreach ($nonCurated as $skill) {
                $isJunk = $this->looksLikeTestJunk($skill->name);

                if (!$isJunk) {
                    foreach ($skill->workers as $profile) {
                        $custom = is_array($profile->custom_skills) ? $profile->custom_skills : [];
                        $existingLower = array_map(
                            fn ($item) => is_string($item) ? mb_strtolower(trim($item)) : '',
                            $custom
                        );

                        if (!in_array(mb_strtolower(trim($skill->name)), $existingLower, true)) {
                            $custom[] = trim($skill->name);
                            $profile->custom_skills = array_values($custom);
                            $profile->save();
                        }
                    }
                }

                $skill->workers()->detach();
                $skill->delete();
            }
        });

        Cache::forget('skills_list');
    }

    public function down(): void
    {
        // One-way cleanup of unvetted/test skills from the global catalog.
    }

    private function looksLikeTestJunk(string $name): bool
    {
        $trimmed = trim($name);
        if (mb_strlen($trimmed) <= 2) {
            return true;
        }

        return (bool) preg_match('/\b(test|testing|asdf|qwerty|dummy|sample|foo|bar|baz|xxx|zzz)\b/i', $trimmed)
            || preg_match('/^(test|asdf|qwe|\d+)/i', $trimmed);
    }
};
