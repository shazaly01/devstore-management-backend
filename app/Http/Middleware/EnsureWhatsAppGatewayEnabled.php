<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWhatsAppGatewayEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('services.whatsapp_gateway.enabled', false)) {
            return response()->json([
                'message' => 'Not Found.',
            ], Response::HTTP_NOT_FOUND);
        }

        return $next($request);
    }
}
