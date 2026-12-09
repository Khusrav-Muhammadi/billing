<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Организация из запроса CRM должна принадлежать тенанту, от имени которого пришёл запрос.
 *
 * CRM присылает organization_id (b_organization_id из своей базы) и sub_domains — поддомены
 * тенанта (из tenant id и его доменов, без `-back`). Пускаем, только если clients.sub_domain
 * этой организации есть в списке. Так утёкший BILLING_CRM_TOKEN не даёт читать и оплачивать
 * любую организацию по id: нужна ещё правильная пара «организация — поддомен».
 *
 * Ставится после crm.token. Алиас: crm.organization.
 */
class VerifyCrmTenantOrganization
{
    public function handle(Request $request, Closure $next): Response
    {
        $organizationId = filter_var($request->input('organization_id'), FILTER_VALIDATE_INT);
        $subDomains = $this->subDomains($request->input('sub_domains'));

        if ($organizationId === false || $organizationId < 1 || $subDomains === []) {
            return response()->json([
                'message' => 'Нужны organization_id и sub_domains тенанта.',
            ], 422);
        }

        $belongs = Organization::query()
            ->whereKey($organizationId)
            ->whereHas('client', fn ($query) => $query->whereIn('sub_domain', $subDomains))
            ->exists();

        if (! $belongs) {
            Log::warning('crm.organization: организация не принадлежит тенанту', [
                'organization_id' => $organizationId,
                'sub_domains' => $subDomains,
                'path' => $request->path(),
            ]);

            return response()->json([
                'message' => 'Организация не принадлежит этому тенанту.',
            ], 403);
        }

        return $next($request);
    }

    /** @return list<string> */
    private function subDomains(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }

        if (! is_array($value)) {
            return [];
        }

        $result = [];
        foreach (array_slice($value, 0, 10) as $item) {
            $item = is_string($item) ? strtolower(trim($item)) : '';
            if ($item !== '' && strlen($item) <= 63 && preg_match('/^[a-z0-9-]+$/', $item)) {
                $result[] = $item;
            }
        }

        return array_values(array_unique($result));
    }
}
