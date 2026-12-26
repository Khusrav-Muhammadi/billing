<?php

namespace App\Http\Controllers;

use App\Exceptions\CurrencyRateMissingException;
use App\Http\Requests\ClientDiscount\StoreRequest;
use App\Models\ClientDiscount;
use App\Models\CommercialOffer;
use App\Models\Organization;
use App\Services\Discounts\ClientDiscountService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Раздел «Скидки клиентам»: документ на виртуальные деньги или процент. Менять документ нельзя, только отменить остаток. */
class ClientDiscountController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $discounts = ClientDiscount::query()
            ->with([
                'organization:id,name,order_number,client_id',
                'organization.client:id,sub_domain',
                'currency:id,symbol_code',
                'author:id,name',
                'canceledBy:id,name',
                'usages' => fn ($q) => $q->orderBy('id'),
                'usages.offer:id,request_type',
            ])
            ->when($search !== '', fn (Builder $q) => $q->whereHas('organization', fn (Builder $o) => $this->searchOrganizations($o, $search)))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('admin.client-discounts.index', compact('discounts', 'search'));
    }

    /** Поиск клиента для формы. Валюта — из страны клиента: в ней будут виртуальные деньги. */
    public function organizations(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        if (mb_strlen($search) < 2) {
            return response()->json(['data' => []]);
        }

        $organizations = Organization::query()
            ->with('client:id,sub_domain,country_id', 'client.country:id,currency_id', 'client.country.currency:id,symbol_code')
            ->where(fn (Builder $q) => $this->searchOrganizations($q, $search))
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'order_number', 'client_id']);

        return response()->json(['data' => $organizations->map(fn (Organization $o): array => [
            'id' => (int) $o->id,
            'name' => (string) $o->name,
            'order_number' => (string) $o->order_number,
            'sub_domain' => (string) $o->client?->sub_domain,
            'currency' => strtoupper((string) $o->client?->country?->currency?->symbol_code),
        ])]);
    }

    public function store(StoreRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $organization = Organization::query()->with('client.country.currency')->findOrFail($data['organization_id']);
        $isAmount = $data['type'] === ClientDiscount::TYPE_AMOUNT;
        $currency = $organization->client?->country?->currency;
        if ($isAmount && !$currency) {
            throw ValidationException::withMessages(['organization_id' => 'У страны клиента не указана валюта. Заполните страну в карточке клиента.']);
        }

        $discount = ClientDiscount::query()->create([
            'organization_id' => $organization->id,
            'type' => $data['type'],
            'amount' => $isAmount ? $data['amount'] : null,
            'currency_id' => $isAmount ? $currency->id : null,
            'percent' => $isAmount ? null : $data['percent'],
            'is_reusable' => !$isAmount && (bool) ($data['is_reusable'] ?? false),
            'starts_on' => $data['starts_on'],
            'expires_on' => $data['expires_on'] ?? null,
            'comment' => $data['comment'] ?? null,
            'author_id' => Auth::id(),
        ]);

        return redirect()->route('client-discounts.index')->with('success', "Скидка №{$discount->id} для «{$organization->name}» создана.");
    }

    public function cancel(ClientDiscount $discount): RedirectResponse
    {
        $error = DB::transaction(function () use ($discount): ?string {
            // Та же блокировка, что при создании оплаты: документ не отменят посреди резерва.
            $locked = ClientDiscount::query()->whereKey($discount->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at) {
                return 'Скидка уже отменена.';
            }
            if (!$locked->hasRemainder($locked->usages()->lockForUpdate()->get())) {
                return 'Отменять нечего: скидка использована или ждёт оплаты по КП. Чтобы вернуть её, отмените это КП.';
            }
            $locked->update(['canceled_at' => now(), 'canceled_by' => Auth::id()]);

            return null;
        });

        return $error
            ? redirect()->back()->withErrors(['discount' => $error])
            : redirect()->back()->with('success', "Остаток скидки №{$discount->id} отменён.");
    }

    /** Окно оплаты в генераторе КП: сколько будет к оплате со скидкой клиента. */
    public function offer(CommercialOffer $offer, ClientDiscountService $discounts): JsonResponse
    {
        try {
            return response()->json(['discount' => $discounts->preview($offer)]);
        } catch (CurrencyRateMissingException $e) {
            return response()->json(['discount' => null, 'error' => $e->getMessage()]);
        }
    }

    private function searchOrganizations(Builder $query, string $search): void
    {
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $query->where(fn (Builder $q) => $q
            ->where('name', 'like', $like)
            ->orWhere('order_number', 'like', $like)
            ->orWhere('phone', 'like', $like)
            ->orWhereHas('client', fn (Builder $c) => $c->where('sub_domain', 'like', $like)->orWhere('name', 'like', $like)));
    }
}
