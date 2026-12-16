<?php

namespace App\Http\Middleware;

use App\Models\PlatformAdminActivity;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records only successful state-changing requests made by a platform
 * Superadmin. Request bodies, query strings, IP addresses and credentials are
 * intentionally not persisted.
 */
class RecordPlatformAdminActivity
{
    private const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /** High-impact data exports merit an audit trail even though they are GET requests. */
    private const SENSITIVE_READ_ROUTES = ['admin.stores.export', 'admin.donations.export'];

    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $route = $request->route();
        $routeName = $route?->getName();

        $isSuperadminRequest = $actor instanceof User
            && $actor->isSuperadmin()
            && is_string($routeName)
            && str_starts_with($routeName, 'admin.');

        $activityType = in_array($request->method(), self::MUTATING_METHODS, true)
            ? 'mutation'
            : (in_array($routeName, self::SENSITIVE_READ_ROUTES, true) && $request->isMethod('GET')
                ? 'sensitive_read'
                : null);

        $shouldRecord = $isSuperadminRequest && $activityType !== null;

        $response = $next($request);

        if (! $shouldRecord || ! $this->isSuccessfulResponse($request, $response, $activityType)) {
            return $response;
        }

        try {
            $subject = $this->subject($route?->parameters() ?? []);

            PlatformAdminActivity::query()->create([
                'actor_user_id' => $actor->getKey(),
                'activity_type' => $activityType,
                'route_name' => Str::limit($routeName, 120, ''),
                'http_method' => $request->method(),
                'subject_type' => $subject['type'],
                'subject_id' => $subject['id'],
                'response_status' => $response->getStatusCode(),
                'occurred_at' => now(),
            ]);
        } catch (Throwable $exception) {
            // Auditing is best-effort and must not turn an already committed
            // action into an apparent failure. Log no request data or secrets.
            try {
                Log::warning('Could not persist platform admin activity.', [
                    'route_name' => $routeName,
                    'exception' => $exception::class,
                ]);
            } catch (Throwable) {
                // Even a failed logging backend must not mask the action result.
            }
        }

        return $response;
    }

    private function isSuccessfulResponse(Request $request, Response $response, string $activityType): bool
    {
        $status = $response->getStatusCode();

        // Mutation routes may redirect after successful form submissions;
        // sensitive reads should return a direct 2xx response.
        if ($status < 200 || $status >= ($activityType === 'mutation' ? 400 : 300)) {
            return false;
        }

        // Laravel validation failures commonly redirect with 302. Treat those,
        // and explicit controller error flashes, as failed actions.
        if ($request->hasSession()) {
            $session = $request->session();

            if ($session->has('errors') || $session->has('error')) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string,mixed> $parameters
     * @return array{type:?string,id:?string}
     */
    private function subject(array $parameters): array
    {
        foreach (array_reverse($parameters) as $parameter) {
            if ($parameter instanceof Model) {
                return [
                    'type' => Str::snake(class_basename($parameter)),
                    'id' => Str::limit((string) $parameter->getKey(), 64, ''),
                ];
            }
        }

        return ['type' => null, 'id' => null];
    }
}
