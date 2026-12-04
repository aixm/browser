<?php

namespace Database\Seeders;

use App\Models\Aixm\Feature;
use App\Models\Aixm\FeatureStyle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class FeatureStyleSeeder extends Seeder
{
    /** sentinel feature type for the fallback style, not tied to a particular AIXM feature */
    private const DEFAULT_FEATURE_TYPE = 'Default';

    /**
     * Seeds the shared default style (user_id=0) for every feature type, ported from the
     * LuciadRIA sibling project's featureStyles.json.
     */
    public function run(): void
    {
        $path = database_path('seeders/data/feature-styles.json');
        $styles = json_decode(File::get($path), true);

        foreach ($styles as $featureType => $style) {
            if ($featureType === self::DEFAULT_FEATURE_TYPE) {
                $featureId = 0;
            } else {
                $feature = Feature::getFeature($featureType);
                if (! $feature) {
                    Log::channel('stderr')->warning("FeatureStyleSeeder: unknown feature type '{$featureType}', skipping");
                    continue;
                }
                $featureId = $feature->id;
            }

            FeatureStyle::updateOrCreate(
                ['feature_id' => $featureId, 'user_id' => 0],
                ['style' => $style]
            );
        }
    }
}
