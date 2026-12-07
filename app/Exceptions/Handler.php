<?php

namespace App\Exceptions;

use App\Http\Api\ApiError;
use App\Http\Api\ShopApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    public function render($request, Throwable $e)
    {
        if ($request->is('api/*')) {
            return $this->renderApiException($request, $e);
        }

        return parent::render($request, $e);
    }

    protected function prepareResponse($request, Throwable $e)
    {
        if ($request->is('api/*')) {
            return $this->renderApiException($request, $e)->prepare($request);
        }

        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

        if ($e instanceof HttpExceptionInterface ? ! in_array($status, [500, 503], true) : config('app.debug')) {
            return parent::prepareResponse($request, $e);
        }

        // The response factory resolves the redirector, which needs the session store.
        try {
            $viewName = $status === 503 ? 'errors.503' : 'errors.500';
            $response = new Response(
                view($viewName, ['exception' => $e])->render(),
                $status,
                $e instanceof HttpExceptionInterface ? $e->getHeaders() : [],
            );
        } catch (Throwable $viewException) {
            if (config('app.debug')) {
                throw $viewException;
            }

            $this->report($viewException);
            $fallback = $this->convertExceptionToResponse($e);
            $response = new Response($fallback->getContent(), $fallback->getStatusCode(), $fallback->headers->all());
        }

        return $response->withException($e)->prepare($request);
    }

    private function renderApiException(Request $request, Throwable $e): JsonResponse
    {
        if ($e instanceof ShopApiException) {
            return ApiError::response($request, $e->status, $e->errorCode, $e->getMessage(), $e->details, $e->headers);
        }

        if ($e instanceof ValidationException) {
            return ApiError::response($request, 422, 'validation_failed', 'Podane dane są nieprawidłowe.', $e->errors());
        }

        if ($e instanceof AuthenticationException) {
            return ApiError::response($request, 401, 'unauthenticated', 'Wymagany jest ważny token uwierzytelniający.');
        }

        if ($e instanceof AuthorizationException) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : 'Brak uprawnień do wykonania tej operacji.';

            return ApiError::response($request, 403, 'forbidden', $message);
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanego zasobu.');
        }

        if ($e instanceof ThrottleRequestsException) {
            /** @var array<string, string|int> $headers */
            $headers = $e->getHeaders();

            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Przekroczono limit zapytań. Spróbuj ponownie później.',
                null,
                $headers,
            );
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            /** @var array<string, string|int> $headers */
            $headers = $e->getHeaders();

            return ApiError::response($request, 405, 'method_not_allowed', 'Niedozwolona metoda HTTP.', null, $headers);
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $code = match ($status) {
                400 => 'bad_request',
                401 => 'unauthenticated',
                403 => 'forbidden',
                404 => 'resource_not_found',
                409 => 'conflict',
                413 => 'payload_too_large',
                422 => 'validation_failed',
                429 => 'rate_limit_exceeded',
                503 => 'service_unavailable',
                default => 'internal_error',
            };
            $message = ($status >= 500 && ! config('app.debug'))
                ? 'Wystąpił wewnętrzny błąd serwera.'
                : ($e->getMessage() !== '' ? $e->getMessage() : 'Nie udało się obsłużyć żądania.');
            /** @var array<string, string|int> $headers */
            $headers = $e->getHeaders();

            return ApiError::response($request, $status, $code, $message, null, $headers);
        }

        return ApiError::response(
            $request,
            500,
            'internal_error',
            config('app.debug') ? $e->getMessage() : 'Wystąpił wewnętrzny błąd serwera.',
        );
    }
}
