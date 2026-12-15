<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\PortalApiException;
use App\Services\Portal\PortalUsers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Provisioning API (контракт 2) двух приложений портала: billing (/api/portal/v1) и partners (/api/portal/partners/v1).
 * Приложение — параметр маршрута по умолчанию portalApp. Вызывает только портал (portal.service).
 * Ошибки — {error, message}. X-Portal-Actor (кто из админов портала) пишется в журнал portal.
 */
class ProvisioningController extends Controller
{
    public function roles(Request $request): JsonResponse
    {
        return response()->json(PortalUsers::roles($this->app($request)));
    }

    public function show(Request $request, string $portalUuid): JsonResponse
    {
        $user = PortalUsers::find($this->uuid($portalUuid));
        if ($user === null) {
            throw new PortalApiException('user_not_found', 'Пользователь с таким portal_uuid не найден', 404);
        }

        return response()->json(PortalUsers::payload($this->app($request), $user));
    }

    public function upsert(Request $request, string $portalUuid): JsonResponse
    {
        $uuid = $this->uuid($portalUuid);
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', 'string', 'max:32'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $app = $this->app($request);
        $user = PortalUsers::upsert($app, $uuid, [
            'email' => (string) $data['email'],
            'name' => (string) $data['name'],
            'role' => (string) $data['role'],
            'active' => (bool) ($data['active'] ?? true),
        ], $this->actor($request));

        return response()->json(['id' => (int) $user->id, 'portal_uuid' => $user->portal_uuid, 'role' => (string) $user->role]);
    }

    public function destroy(Request $request, string $portalUuid): JsonResponse
    {
        $uuid = $this->uuid($portalUuid);
        $user = PortalUsers::deactivate($this->app($request), $uuid, $this->actor($request));

        return response()->json(['id' => $user?->id, 'portal_uuid' => $uuid, 'active' => false]);
    }

    private function app(Request $request): string
    {
        $app = (string) $request->route('portalApp', 'billing');

        return in_array($app, PortalUsers::APPS, true) ? $app : 'billing';
    }

    private function actor(Request $request): ?string
    {
        $actor = trim((string) $request->header('X-Portal-Actor', ''));

        return $actor !== '' ? $actor : null;
    }

    private function uuid(string $value): string
    {
        if (! Str::isUuid($value)) {
            throw new PortalApiException('invalid_portal_uuid', 'portal_uuid должен быть UUID', 422);
        }

        return Str::lower($value);
    }
}
