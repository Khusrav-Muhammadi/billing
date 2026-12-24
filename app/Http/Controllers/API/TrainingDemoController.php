<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Training\TrainingDemoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class TrainingDemoController extends Controller
{
    public function __construct(private readonly TrainingDemoService $demos)
    {
    }

    public function show(int $candidate): JsonResponse
    {
        return response()->json(['demo' => $this->demos->current($candidate)]);
    }

    public function store(Request $request, int $candidate): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'country_id' => ['nullable', 'integer', Rule::exists('countries', 'id')],
        ]);

        return response()->json(['demo' => $this->demos->create($candidate, $data)]);
    }

    public function link(Request $request, int $candidate): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        return response()->json($this->demos->startLink($candidate, $data['email'], $data['name']));
    }

    public function confirm(Request $request, int $candidate): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);

        return response()->json(['demo' => $this->demos->confirmLink($candidate, $data['code'])]);
    }

    public function login(int $candidate): JsonResponse
    {
        return $this->crm(fn () => ['url' => $this->demos->loginUrl($candidate)]);
    }

    public function facts(Request $request, int $candidate): JsonResponse
    {
        $data = $request->validate(['since' => ['required', 'date']]);

        return $this->crm(fn () => ['facts' => $this->demos->facts($candidate, $data['since'])]);
    }

    public function close(int $candidate): JsonResponse
    {
        $this->demos->close($candidate);

        return response()->json(['ok' => true]);
    }

    /** 503, не 502: Cloudflare подменяет 502 своей страницей. */
    private function crm(callable $fn): JsonResponse
    {
        try {
            return response()->json($fn());
        } catch (RuntimeException $e) {
            report($e);

            return response()->json(['message' => 'Демо сейчас недоступно. Попробуйте через минуту.'], 503);
        }
    }
}
