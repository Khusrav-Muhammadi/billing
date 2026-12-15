<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Requests\Referral\StoreReferralRequest;
use App\Models\Referral;
use App\Services\Referrals\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Пригласи друга». Один и тот же контроллер подключён под crm.token, site.token
 * и sanctum: логика не зависит от того, откуда пришёл запрос.
 */
class ReferralController extends Controller
{
    public function __construct(private ReferralService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'client_id' => ['nullable', 'integer', 'required_without:sub_domain'],
            'sub_domain' => ['nullable', 'string', 'max:63', 'required_without:client_id'],
        ]);

        $inviter = $this->service->resolveInviter($data['client_id'] ?? null, $data['sub_domain'] ?? null);

        return response()->json([
            'referrals' => $this->service->listFor($inviter)->map(fn (Referral $referral) => $this->present($referral)),
        ]);
    }

    public function store(StoreReferralRequest $request): JsonResponse
    {
        $data = $request->validated();
        $inviter = $this->service->resolveInviter($data['client_id'] ?? null, $data['sub_domain'] ?? null);

        $referral = $this->service->create($inviter, $data, $this->source($request));

        return response()->json(['referral' => $this->present($referral->fresh('rewardCurrency'))], 201);
    }

    private function source(Request $request): string
    {
        $path = $request->path();

        if (str_starts_with($path, 'api/site/')) {
            return 'site';
        }

        if (str_starts_with($path, 'api/crm/')) {
            return 'crm';
        }

        return 'admin';
    }

    private function present(Referral $referral): array
    {
        return [
            'id' => $referral->id,
            'friend_name' => $referral->friend_name,
            'friend_email' => $referral->friend_email,
            'friend_phone' => $referral->friend_phone,
            'friend_company' => $referral->friend_company,
            'comment' => $referral->comment,
            'status' => $referral->status,
            'friend_paid_at' => $referral->friend_paid_at?->toDateTimeString(),
            'reward_sum' => $referral->reward_sum,
            'reward_currency' => $referral->rewardCurrency?->symbol_code,
            'rewarded_at' => $referral->rewarded_at?->toDateTimeString(),
            'created_at' => $referral->created_at?->toDateTimeString(),
        ];
    }
}
