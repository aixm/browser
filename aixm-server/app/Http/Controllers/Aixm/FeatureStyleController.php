<?php

namespace App\Http\Controllers\Aixm;

use App\Http\Controllers\Controller;
use App\Models\Aixm\Feature;
use App\Models\Aixm\FeatureStyle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class FeatureStyleController extends Controller
{
    /** sentinel feature type for the fallback style, not tied to a particular AIXM feature */
    private const DEFAULT_FEATURE_TYPE = 'Default';

    /**
     * Feature styles for the current user, keyed by feature type: the shared defaults
     * (owned by no user), each overridden by whatever the current user personally saved.
     * Public route - an anonymous visitor just gets the shared defaults, no overrides.
     */
    public function index()
    {
        $userId = Auth::guard('api')->user()?->id ?? 0;

        $rows = FeatureStyle::with('feature')
            ->whereIn('user_id', [0, $userId])
            ->get()
            ->sortBy(fn (FeatureStyle $row) => $row->user_id === 0 ? 0 : 1);

        $styles = [];
        foreach ($rows as $row) {
            $featureType = $row->feature_id === 0 ? self::DEFAULT_FEATURE_TYPE : $row->feature?->name;
            if ($featureType) {
                $styles[$featureType] = $row->style;
            }
        }

        return $this->successResponse($styles);
    }

    /**
     * Save the current user's personal override for a feature type.
     */
    public function update(Request $request, string $featureType)
    {
        $featureId = $this->resolveFeatureId($featureType);
        if ($featureId === null) {
            return $this->errorResponse("Unknown feature type '{$featureType}'", 404);
        }

        $featureStyle = FeatureStyle::updateOrCreate(
            ['feature_id' => $featureId, 'user_id' => Auth::guard('api')->user()->id],
            ['style' => $request->input('style', [])]
        );

        return $this->successResponse($featureStyle->style);
    }

    /**
     * Reset the current user's personal override for a feature type (falls back to the default).
     */
    public function destroy(string $featureType)
    {
        $featureId = $this->resolveFeatureId($featureType);
        if ($featureId === null) {
            return $this->errorResponse("Unknown feature type '{$featureType}'", 404);
        }

        FeatureStyle::where('feature_id', $featureId)
            ->where('user_id', Auth::guard('api')->user()->id)
            ->delete();

        return $this->successResponse(null, null, 204);
    }

    /**
     * Save the shared default style for a feature type (admin only).
     */
    public function updateDefault(Request $request, string $featureType)
    {
        if (! Auth::guard('api')->user()->isAdmin()) {
            return $this->errorResponse(trans('auth.not_enough_privileges'), 403);
        }

        $featureId = $this->resolveFeatureId($featureType);
        if ($featureId === null) {
            return $this->errorResponse("Unknown feature type '{$featureType}'", 404);
        }

        $featureStyle = FeatureStyle::updateOrCreate(
            ['feature_id' => $featureId, 'user_id' => 0],
            ['style' => $request->input('style', [])]
        );

        return $this->successResponse($featureStyle->style);
    }

    private function resolveFeatureId(string $featureType): ?int
    {
        if ($featureType === self::DEFAULT_FEATURE_TYPE) {
            return 0;
        }

        return Feature::getFeature($featureType)?->id;
    }
}
