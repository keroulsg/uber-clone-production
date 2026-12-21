<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\BonusRuleRequest;
use App\Http\Requests\UpdateLoyaltyConfigRequest;
use App\Models\BonusRule;
use App\Models\Driver;
use App\Models\DriverBonusAward;
use App\Models\Setting;
use App\Models\User;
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

    public function updateConfig(UpdateLoyaltyConfigRequest $request): JsonResponse
    {
        $data = $request->validated();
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

    public function rules(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => BonusRule::orderBy('period')->orderBy('target_trips')->get()]);
    }

    public function storeRule(BonusRuleRequest $request): JsonResponse
    {
        $rule = BonusRule::create($request->validated());
        AuditLogService::log('bonus_rule_created', $request->user()->id, 'admin', BonusRule::class, $rule->id, (float) $rule->reward_amount);

        return response()->json(['success' => true, 'data' => $rule], 201);
    }

    public function updateRule(BonusRuleRequest $request, int $id): JsonResponse
    {
        $rule = BonusRule::find($id);
        if (! $rule) {
            return response()->json(['success' => false, 'message' => 'Not found', 'code' => 'NOT_FOUND'], 404);
        }
        $rule->update($request->validated());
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
        $rows = DriverBonusAward::with('rule:id,name,name_ar')->orderByDesc('id')->paginate(30);

        // The owner wants to see WHO got the bonus, not a number, so the captain's name rides along.
        $userIds = Driver::whereIn('id', $rows->pluck('driver_id')->all())->pluck('user_id', 'id')->all();
        $people = User::whereIn('id', array_values($userIds))->get(['id', 'name', 'phone'])->keyBy('id');
        $rows->getCollection()->transform(function (DriverBonusAward $a) use ($userIds, $people) {
            $person = $people->get($userIds[$a->driver_id] ?? 0);
            $a->setAttribute('driver_name', $person?->name);
            $a->setAttribute('driver_phone', $person?->phone);

            return $a;
        });

        return response()->json(['success' => true, 'data' => $rows->items(), 'meta' => ['page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(), 'total_paid' => (float) DriverBonusAward::sum('amount')]]);
    }
}
