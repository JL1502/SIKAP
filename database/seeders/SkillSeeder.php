<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Skill;

class SkillSeeder extends Seeder
{
    public function run(): void
    {
        $skills = [
            // Construction & Trades
            ['name' => 'Carpentry & Cabinet Making', 'category' => 'Construction'],
            ['name' => 'Masonry (Hollow Block Laying)', 'category' => 'Construction'],
            ['name' => 'Concrete Mixing & Plastering', 'category' => 'Construction'],
            ['name' => 'Electrical Wiring & Installation', 'category' => 'Construction'],
            ['name' => 'Plumbing & Pipe Fitting', 'category' => 'Construction'],
            ['name' => 'House Painting & Varnishing', 'category' => 'Construction'],
            ['name' => 'Welding & Metal Fabrication', 'category' => 'Construction'],
            ['name' => 'Roofing & Gutter Installation', 'category' => 'Construction'],
            ['name' => 'Tile Setting', 'category' => 'Construction'],

            // Domestic & Personal Care
            ['name' => 'Housekeeping & Deep Cleaning', 'category' => 'Domestic'],
            ['name' => 'Cooking & Meal Prep', 'category' => 'Domestic'],
            ['name' => 'Laundry & Ironing', 'category' => 'Domestic'],
            ['name' => 'Nanny & Babysitting', 'category' => 'Domestic'],
            ['name' => 'Elderly Care & Companionship', 'category' => 'Domestic'],
            ['name' => 'Gardening & Lawn Care', 'category' => 'Domestic'],

            // Agriculture & Farming
            ['name' => 'Rice Planting & Harvesting', 'category' => 'Agriculture'],
            ['name' => 'Coconut Harvesting & Copra Making', 'category' => 'Agriculture'],
            ['name' => 'Vegetable & Fruit Farming', 'category' => 'Agriculture'],
            ['name' => 'Livestock & Poultry Raising', 'category' => 'Agriculture'],
            ['name' => 'Fishery & Net Repair', 'category' => 'Agriculture'],

            // Beauty & Wellness
            ['name' => 'Hair Cutting & Styling', 'category' => 'Wellness'],
            ['name' => 'Manicure & Pedicure', 'category' => 'Wellness'],
            ['name' => 'Therapeutic Massage (Hilot)', 'category' => 'Wellness'],
            ['name' => 'Makeup Artistry', 'category' => 'Wellness'],

            // Technical & Repair
            ['name' => 'Aircon Cleaning & Repair', 'category' => 'Repair'],
            ['name' => 'Home Appliance Repair', 'category' => 'Repair'],
            ['name' => 'Mobile Phone & Laptop Repair', 'category' => 'Repair'],
            ['name' => 'Motorcycle Mechanics', 'category' => 'Repair'],

            // Transport & Driving
            ['name' => 'Tricycle Driving & Rental', 'category' => 'Transport'],
            ['name' => 'Motorcycle Delivery & Courier', 'category' => 'Transport'],
            ['name' => 'Light Vehicle Driving (Car/SUV)', 'category' => 'Transport'],
            ['name' => 'Heavy Truck Driving', 'category' => 'Transport'],

            // Tailoring & Crafts
            ['name' => 'Tailoring & Dressmaking', 'category' => 'Crafts'],
            ['name' => 'Upholstery & Furniture Repair', 'category' => 'Crafts'],
            ['name' => 'Event Decorating & Balloon Styling', 'category' => 'Crafts'],
        ];

        foreach ($skills as $skill) {
            Skill::updateOrCreate(
                ['name' => $skill['name']],
                ['category' => $skill['category']]
            );
        }
    }
}
