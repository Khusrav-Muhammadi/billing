<?php

namespace App\Exceptions;

use App\Services\Portal\PortalApiException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // API для портала сотрудников (/api/portal/*): ошибки всегда {error, message} — контракт SSO-00-spec.md.
        $this->ignore(PortalApiException::class);
        $this->renderable(function (Throwable $e, Request $request) {
            if (! $request->is('api/portal/*')) {
                return null;
            }

            return match (true) {
                $e instanceof PortalApiException => $e->render(),
                $e instanceof ValidationException => response()->json(['error' => 'validation_failed', 'message' => $e->getMessage(), 'errors' => $e->errors()], 422),
                $e instanceof ThrottleRequestsException => response()->json(['error' => 'too_many_requests', 'message' => 'Слишком много запросов'], 429, $e->getHeaders()),
                $e instanceof NotFoundHttpException => response()->json(['error' => 'not_found', 'message' => 'Не найдено'], 404),
                $e instanceof HttpExceptionInterface => response()->json(['error' => 'http_error', 'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Ошибка запроса'], $e->getStatusCode(), $e->getHeaders()),
                default => response()->json(['error' => 'server_error', 'message' => 'Внутренняя ошибка биллинга'], 500),
            };
        });

        // Служебный API Customer Success: ошибки всегда JSON {error, message}, даже 429 и 500.
        $this->renderable(function (Throwable $e, Request $request) {
            if (!$request->is('api/cs/*')) {
                return null;
            }

            if ($e instanceof ThrottleRequestsException) {
                return response()->json(['error' => 'rate_limited', 'message' => 'Слишком много запросов.'], 429, $e->getHeaders());
            }
            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $code = match ($status) {
                    404 => 'not_found',
                    405 => 'method_not_allowed',
                    default => 'http_error',
                };

                return response()->json(['error' => $code, 'message' => $status === 404 ? 'Не найдено.' : 'Запрос отклонён.'], $status);
            }
            if ($e instanceof ValidationException) {
                return response()->json(['error' => 'validation_failed', 'message' => $e->validator->errors()->first()], 422);
            }

            return response()->json(['error' => 'server_error', 'message' => 'Внутренняя ошибка.'], 500);
        });
    }
}
