<?php

namespace Database\Seeders;

use App\Models\Aixm\IconTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

class IconTemplateSeeder extends Seeder
{
    /**
     * Seeds the shared default icon (user_id=0) for every icon key, ported from the
     * LuciadRIA sibling project's featureStyles.json iconTemplates section - restricted
     * to the subset actually referenced by a feature style's defaultIcon/propertyIcons.
     */
    public function run(): void
    {
        $path = database_path('seeders/data/icon-templates.json');
        $icons = json_decode(File::get($path), true);

        foreach ($icons as $key => $icon) {
            IconTemplate::updateOrCreate(
                ['key' => $key, 'user_id' => 0],
                [
                    'is_dynamic' => $icon['isDynamic'] ?? false,
                    'svg' => $icon['svg'],
                    'defaults' => $icon['defaults'] ?? null,
                ]
            );
        }
    }
}
