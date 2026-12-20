<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorCode;
use App\Models\WhatsappInstance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates calls to the WhatsApp webhook (#8).
 *
 * Each instance has its own secret, set on the provider as the
 * X-Webhook-Secret header. Without it, anyone who knew the instance name
 * could forge messages in any resident's name. Unknown instances get the
 * same 401 as a wrong secret, so the answer does not reveal which exist.
 * The verified instance is passed on as the "whatsappInstance" attribute.
 */
class VerifyWhatsAppWebhook
{
    public const HEADER = 'X-Webhook-Secret';

    public function handle(Request $request, Closure $next): Response
    {
        $instance = WhatsappInstance::where('instance_id', (string) $request->route('instance'))->first();

        if (! $instance?->hasWebhookSecret($request->header(self::HEADER))) {
            return response()->json(['message' => 'Unauthenticated.', 'code' => ApiErrorCode::UNAUTHENTICATED], 401);
        }

        $request->attributes->set('whatsappInstance', $instance);

        return $next($request);
    }
}
