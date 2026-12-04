<?php

namespace App\Http\Controllers\Aixm;

use App\Http\Controllers\Controller;
use App\Models\Aixm\IconTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class IconTemplateController extends Controller
{
    /**
     * Icon templates for the current user, keyed by icon key: the shared defaults
     * (owned by no user), each overridden by whatever the current user personally saved.
     * Public route - an anonymous visitor just gets the shared defaults, no overrides.
     */
    public function index()
    {
        $userId = Auth::guard('api')->user()?->id ?? 0;

        $rows = IconTemplate::whereIn('user_id', [0, $userId])
            ->get()
            ->sortBy(fn (IconTemplate $row) => $row->user_id === 0 ? 0 : 1);

        $icons = [];
        foreach ($rows as $row) {
            $icons[$row->key] = [
                'svg' => $row->svg,
                'isDynamic' => $row->is_dynamic,
                'defaults' => $row->defaults,
            ];
        }

        return $this->successResponse($icons);
    }

    /**
     * Save the current user's personal override for an icon key.
     */
    public function update(Request $request, string $key)
    {
        $iconTemplate = IconTemplate::updateOrCreate(
            ['key' => $key, 'user_id' => Auth::guard('api')->user()->id],
            $this->iconAttributes($request)
        );

        return $this->successResponse($iconTemplate);
    }

    /**
     * Reset the current user's personal override for an icon key (falls back to the default).
     */
    public function destroy(string $key)
    {
        IconTemplate::where('key', $key)
            ->where('user_id', Auth::guard('api')->user()->id)
            ->delete();

        return $this->successResponse(null, null, 204);
    }

    /**
     * Save the shared default icon for a key (admin only).
     */
    public function updateDefault(Request $request, string $key)
    {
        if (! Auth::guard('api')->user()->isAdmin()) {
            return $this->errorResponse(trans('auth.not_enough_privileges'), 403);
        }

        $iconTemplate = IconTemplate::updateOrCreate(
            ['key' => $key, 'user_id' => 0],
            $this->iconAttributes($request)
        );

        return $this->successResponse($iconTemplate);
    }

    private function iconAttributes(Request $request): array
    {
        return [
            // JsonSnake (global middleware) has already converted isDynamic -> is_dynamic
            // by the time this runs
            'is_dynamic' => $request->boolean('is_dynamic'),
            'svg' => $request->input('svg'),
            'defaults' => $request->input('defaults'),
        ];
    }
}
