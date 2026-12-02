<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BonusRule;
use App\Models\DriverBonusAward;
use App\Models\Setting;
use App\Services\AuditLogService;
use App\Services\Loyalty\LoyaltyConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminLoyaltyController extends Controller
{
    public function config(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => LoyaltyConfig::get()]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $data = $request->validate(LoyaltyConfig::rules());
        $current = Setting::where('key', 'loyalty_config')->value('value');
        $stored = is_string($current) ? (json_decode($current, true) ?: []) : [];
        $new = array_replace_recursive($stored, $data);
        foreach (['rider', 'captain'] as $side) {
            if (isset($data[$side]['tiers'])) {
                $new[$side]['tiers'] = $data[$side]['tiers']; // tier lists are replaced whole
            }
        }
        Setting::updateOrCreate(['key' => 'loyalty_config'], ['value' => json_encode($new), 'group' => 'loyalty', 'type' => 'json']);
        AuditLogService::log('loyalty_config_updated', $request->user()->id, 'admin', null, null, null, ['keys' => array_keys($data)]);

        return response()->json(['success' => true, 'data' => LoyaltyConfig::get()]);
    }

    private function ruleRules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'name' => "$req|string|max:80", 'name_ar' => 'nullable|string|max:80',
            'period' => "$req|in:daily,weekly", 'target_trips' => "$req|integer|min:1|max:500",
            'reward_amount' => "$req|numeric|min:1|max:5000",
            'peak_start' => 'nullable|date_format:H:i', 'peak_end' => 'nullable|date_format:H:i|after:peak_start|required_with:peak_start',
            'streak_days' => 'nullable|integer|min:2|max:30',
            'min_rating' => 'nullable|numeric|min:0|max:5', 'min_acceptance_rate' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'sometimes|boolean', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date|after:starts_at',
        ];
    }

    public function rules(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => BonusRule::orderBy('period')->orderBy('target_trips')->get()]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $rule = BonusRule::create($request->validate($this->ruleRules(true)));
        AuditLogService::log('bonus_rule_created', $request->user()->id, 'admin', BonusRule::class, $rule->id, (float) $rule->reward_amount);

        return response()->json(['success' => true, 'data' => $rule], 201);
    }

    public function updateRule(Request $request, int $id): JsonResponse
    {
        $rule = BonusRule::find($id);
        if (! $rule) {
            return response()->json(['success' => false, 'message' => 'Not found', 'code' => 'NOT_FOUND'], 404);
        }
        $rule->update($request->validate($this->ruleRules(false)));
        AuditLogService::log('bonus_rule_updated', $request->user()->id, 'admin', BonusRule::class, $rule->id, (float) $rule->reward_amount, ['active' => $rule->is_active]);

        return response()->json(['success' => true, 'data' => $rule->fresh()]);
    }

    /** Rules that already paid something are switched off, never deleted, so the history keeps its meaning. */
    public function deleteRule(Request $request, int $id): JsonResponse
    {
        $rule = BonusRule::find($id);
        if (! $rule) {
            return response()->json(['success' => false, 'message' => 'Not found', 'code' => 'NOT_FOUND'], 404);
        }
        if (DriverBonusAward::where('bonus_rule_id', $id)->exists()) {
            $rule->update(['is_active' => false]);

            return response()->json(['success' => true, 'message' => 'Rule has awards, so it was deactivated instead of deleted']);
        }
        $rule->delete();
        AuditLogService::log('bonus_rule_deleted', $request->user()->id, 'admin', BonusRule::class, $id);

        return response()->json(['success' => true]);
    }

    public function awards(): JsonResponse
    {
        $rows = DriverBonusAward::with('rule:id,name')->orderByDesc('id')->paginate(30);

        return response()->json(['success' => true, 'data' => $rows->items(), 'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(), 'total_paid' => (float) DriverBonusAward::sum('amount')]]);
    }
}
