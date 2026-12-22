<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\FeatureFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminFeatureController extends Controller
{
    public function __construct(
        private FeatureFlagService $featureService,
    ) {}

    public function index(): JsonResponse
    {
        // The database keeps the English name and description. The Arabic labels come from
        // config/arabic_labels.php keyed by the feature code, so nothing is renamed in the table.
        $features = array_map(function (array $feature) {
            $labels = config('arabic_labels.features.'.($feature['code'] ?? ''), []);

            $feature['name_ar'] = $labels['name'] ?? null;
            $feature['description_ar'] = $labels['description'] ?? null;
            $feature['category_ar'] = config('arabic_labels.feature_categories.'.($feature['category'] ?? '')) ?? null;

            return $feature;
        }, $this->featureService->all());

        return response()->json([
            'success' => true,
            'data' => [
                'features' => $features,
                // Kept as plain strings: the screen filters the feature list by these values.
                'categories' => $this->featureService->categories(),
            ],
        ]);
    }

    public function update(Request $request, string $code): JsonResponse
    {
        $request->validate([
            'is_enabled' => 'required|boolean',
        ]);

        $enabled = $request->boolean('is_enabled');

        if ($enabled) {
            $this->featureService->enable($code);
        } else {
            $this->featureService->disable($code);
        }

        return response()->json([
            'success' => true,
            'message' => ($enabled ? 'Enabled' : 'Disabled')." feature: {$code}",
        ]);
    }
}
