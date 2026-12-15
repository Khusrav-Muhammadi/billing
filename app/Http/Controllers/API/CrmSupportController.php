<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\ClientHealth\DemoActivityService;
use App\Services\Crm\CrmSupportClientInfoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Запросы чата техподдержки CRM (сервисный токен crm.token).
 */
class CrmSupportController extends Controller
{
    public function __construct(private readonly CrmSupportClientInfoService $clientInfo)
    {
    }

    /** GET /api/crm/support/client-info?organization_id=&sub_domain= */
    public function clientInfo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'sub_domain' => ['nullable', 'string', 'max:191'],
        ]);

        $organization = $this->clientInfo->find(
            isset($data['organization_id']) ? (int) $data['organization_id'] : null,
            $data['sub_domain'] ?? null
        );

        if (!$organization) {
            return response()->json(['message' => 'Организация не найдена.'], 404);
        }

        return response()->json($this->clientInfo->build($organization));
    }

    /** GET /api/crm/demo-activity?with_clients=1: активность демо-клиентов Узбекистана для «Рабочего места» CRM */
    public function demoActivity(Request $request, DemoActivityService $service): JsonResponse
    {
        return response()->json($service->build($request->boolean('with_clients')));
    }
}
