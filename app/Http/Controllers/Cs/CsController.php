<?php

namespace App\Http\Controllers\Cs;

use App\Http\Controllers\Controller;
use App\Http\Resources\Cs\ClientResource;
use App\Http\Resources\Cs\HealthSnapshotResource;
use App\Http\Resources\Cs\InvoiceResource;
use App\Http\Resources\Cs\PartnerResource;
use App\Http\Resources\Cs\SubscriptionResource;
use App\Models\Client;
use App\Models\ClientHealthSnapshot;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Cs\CsRenewalException;
use App\Services\Cs\CsRenewalRequestStore;
use App\Services\Cs\CsRenewalInvoiceService;
use App\Services\Cs\CsSubscriptionService;
use App\Services\Payment\InvoiceProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/** Служебный API для Customer Success (/api/cs/v1). Ошибки: {error, message}. */
class CsController extends Controller
{
    public function clients(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'updated_since' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $query = Client::query()
            ->where(fn ($q) => $q->where('nfr', false)->orWhereNull('nfr'))
            ->whereNotNull('sub_domain')
            ->where('sub_domain', '!=', '')
            ->with(['partner:id,name', 'manager:id,name,email'])
            ->orderBy('id');

        if ($request->query('updated_since')) {
            $query->where('updated_at', '>=', Carbon::parse($request->query('updated_since')));
        }

        $page = $query->paginate((int) $request->query('per_page', 100));

        return response()->json([
            'data' => ClientResource::collection($page->getCollection())->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function subscription(int $id, CsSubscriptionService $subscriptions): JsonResponse
    {
        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        return response()->json(['data' => (new SubscriptionResource($subscriptions->forClient($client)))->resolve()]);
    }

    public function health(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->query(), ['days' => ['nullable', 'integer', 'min:1', 'max:365']]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }
        if (!Client::query()->whereKey($id)->exists()) {
            return $this->notFound('Клиент не найден.');
        }

        $days = (int) $request->query('days', 60);
        $rows = ClientHealthSnapshot::query()
            ->where('client_id', $id)
            ->whereDate('date', '>=', now()->subDays($days)->toDateString())
            ->orderByDesc('date')
            ->get();

        return response()->json(['data' => HealthSnapshotResource::collection($rows)->resolve()]);
    }

    public function healthLatest(Request $request): JsonResponse
    {
        $v = Validator::make($request->query(), [
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $ids = array_values(array_unique(array_map('intval', (array) $request->query('ids'))));

        // Последний снимок каждого клиента (у разных клиентов последний день может различаться).
        $latestDates = ClientHealthSnapshot::query()
            ->whereIn('client_id', $ids)
            ->groupBy('client_id')
            ->selectRaw('client_id, MAX(date) AS max_date')
            ->pluck('max_date', 'client_id');

        $rows = $latestDates->isEmpty() ? collect() : ClientHealthSnapshot::query()
            ->whereIn('client_id', $latestDates->keys()->all())
            ->whereIn('date', $latestDates->values()->unique()->all())
            ->get()
            ->filter(fn (ClientHealthSnapshot $s) => substr((string) $latestDates->get($s->client_id), 0, 10) === $s->date->toDateString())
            ->values();

        return response()->json(['data' => HealthSnapshotResource::collection($rows)->resolve()]);
    }

    /**
     * Счёт на продление по текущим активным услугам клиента. Тело: {months?: 1..12}, заголовок Idempotency-Key.
     */
    public function createRenewalInvoice(Request $request, int $id, CsRenewalInvoiceService $renewals): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '' || mb_strlen($key) > 191) {
            return $this->error('idempotency_key_required', 'Нужен заголовок Idempotency-Key (до 191 символа).', 400);
        }

        $v = Validator::make($request->all(), ['months' => ['nullable', 'integer', 'min:1', 'max:12']]);
        if ($v->fails()) {
            return $this->error('validation_failed', $v->errors()->first(), 422);
        }

        $client = Client::query()->find($id);
        if (!$client) {
            return $this->notFound('Клиент не найден.');
        }

        try {
            $result = $renewals->issue($client, (int) $request->input('months', 1), $key, (string) $request->attributes->get('cs_actor', 'system'));
        } catch (CsRenewalException $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus);
        }

        return response()->json(
            ['invoice' => InvoiceResource::withRequest($result['invoice'], $result['request'])],
            $result['created'] ? 201 : 200
        );
    }

    public function invoice(int $id, CsRenewalRequestStore $store): JsonResponse
    {
        $invoice = Invoice::query()->with('organization:id,client_id')->find($id);
        if (!$invoice) {
            return $this->notFound('Счёт не найден.');
        }

        $row = $store->byInvoice((int) $invoice->id);

        return response()->json(['invoice' => InvoiceResource::withRequest($invoice, $row)]);
    }

    public function invoicePdf(int $id, InvoiceProvider $provider): Response
    {
        $invoice = Invoice::query()->find($id);
        if (!$invoice) {
            return $this->notFound('Счёт не найден.');
        }

        if ($problem = $this->pdfProblem($invoice)) {
            return $problem;
        }

        return $provider->generatePDF($invoice);
    }

    /** Старые счета без additional_data (нет номера и дат): PDF не собрать, отвечаем 404 вместо 500. */
    public function pdfProblem(Invoice $invoice): ?JsonResponse
    {
        $data = json_decode((string) $invoice->additional_data, true);

        return !is_array($data) || empty($data['invoice_number'])
            ? $this->error('pdf_unavailable', 'Для этого счёта PDF недоступен.', 404)
            : null;
    }

    public function partners(): JsonResponse
    {
        $partners = User::query()
            ->whereRaw('LOWER(role) = ?', ['partner'])
            ->orderBy('id')
            ->get(['id', 'name', 'phone', 'email']);

        return response()->json(['data' => PartnerResource::collection($partners)->resolve()]);
    }

    private function notFound(string $message): JsonResponse
    {
        return $this->error('not_found', $message, 404);
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }
}
