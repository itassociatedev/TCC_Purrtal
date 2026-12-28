<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * On mobile data the answer to a save can get lost after the server did the work. The page then sends the same save again
 * with the same X-Save-Key (resources/js/Utils/connection.mjs): it gets the first answer back and nothing is saved twice.
 */
class SaveOnce
{
    private const SAVING = 'saving';

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('X-Save-Key');
        if ($request->isMethodSafe() || !$request->user() || !preg_match('/^[A-Za-z0-9-]{16,64}$/', $key)) {
            return $next($request);
        }

        $name = 'save-once:'.hash('sha256', implode('|', [$request->user()->getAuthIdentifier(), $request->method(), $request->path(), $key]));
        if (!Cache::add($name, self::SAVING, now()->addMinutes(5))) {
            $answer = Cache::get($name);

            return is_array($answer)
                ? $this->repeat($request, $answer)
                : response()->json(['message' => 'This is still being saved.'], 409)->header('X-Still-Saving', '1');
        }

        try {
            $response = $next($request);
        } catch (\Throwable $error) {
            Cache::forget($name);
            throw $error;
        }

        // Refused or failed: nothing was saved, so the next try must run.
        $answer = empty($response->exception) && !$request->session()->has('errors') ? $this->remember($request, $response) : null;
        $answer ? Cache::put($name, $answer, now()->addDay()) : Cache::forget($name);

        return $response;
    }

    private function remember(Request $request, Response $response): ?array
    {
        if ($response instanceof RedirectResponse) {
            return ['to' => $response->getTargetUrl(), 'flash' => array_filter($request->session()->only(['success', 'error']))];
        }

        return $response instanceof JsonResponse && $response->isSuccessful()
            ? ['json' => $response->getContent(), 'status' => $response->getStatusCode()]
            : null;
    }

    private function repeat(Request $request, array $answer): Response
    {
        return isset($answer['to'])
            ? redirect()->to($answer['to'])->with($answer['flash'])
            : JsonResponse::fromJsonString($answer['json'], $answer['status']);
    }
}
