<?php

namespace Platform\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ergänzt 401-Antworten der MCP-Endpunkte um den WWW-Authenticate-Header (RFC 9728),
 * damit Clients (z. B. Cloudflare MCP-Portal) die Protected-Resource-Metadaten finden.
 */
class McpWwwAuthenticate
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 401 && ! $response->headers->has('WWW-Authenticate')) {
            $baseUrl = rtrim(config('app.url'), '/');
            $response->headers->set(
                'WWW-Authenticate',
                'Bearer realm="OAuth", resource_metadata="' . $baseUrl . '/.well-known/oauth-protected-resource/mcp", scope="mcp:use"'
            );
        }

        return $response;
    }
}
