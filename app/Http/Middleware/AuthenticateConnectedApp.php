<?php

namespace App\Http\Middleware;

use App\Models\ConnectedApp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Bearer token auth for connected apps; the token decides the band. */
class AuthenticateConnectedApp
{
    private const ATTRIBUTE = 'connected_app';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $connection = $token ? ConnectedApp::active()->where('token_hash', hash('sha256', $token))->first() : null;
        abort_if($connection === null, 401);

        $connection->update(['last_used_at' => now()]);
        $request->attributes->set(self::ATTRIBUTE, $connection);

        return $next($request);
    }

    public static function connection(Request $request): ConnectedApp
    {
        return $request->attributes->get(self::ATTRIBUTE);
    }
}
