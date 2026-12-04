<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call( UserSeeder::class);
        $this->call( FeatureSeeder::class);
        $this->call( PropertySeeder::class);
        $this->call( EventExtensionSeeder::class);
        $this->call( DatasetSeeder::class);
        $this->call( FeatureStyleSeeder::class);
        $this->call( IconTemplateSeeder::class);
    }
}
