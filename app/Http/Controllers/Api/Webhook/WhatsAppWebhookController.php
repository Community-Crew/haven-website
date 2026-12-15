<?php

namespace App\Http\Controllers\Api\Webhook;

use App\Http\Controllers\Controller;
use App\Services\PhoneVerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta's WhatsApp Cloud API webhook. Configure in the Meta app as
 * https://api.havencommunity.nl/api/webhooks/whatsapp with
 * WHATSAPP_VERIFY_TOKEN as the verify token, subscribed to "messages".
 */
class WhatsAppWebhookController extends Controller
{
    /**
     * The handshake Meta does when the webhook URL is saved.
     */
    public function verify(Request $request): Response
    {
        $token = config('services.whatsapp.verify_token');

        if ($request->query('hub_mode') !== 'subscribe' || blank($token)
            || ! hash_equals((string) $token, (string) $request->query('hub_verify_token'))) {
            return response('', 403);
        }

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request, PhoneVerificationService $verification): Response
    {
        $secret = config('services.whatsapp.app_secret');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), (string) $secret);

        if (blank($secret) || ! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response('', 403);
        }

        $verification->handleIncoming($request->json()->all());

        // Anything but a 200 makes Meta retry, and eventually disable the webhook.
        return response('', 200);
    }
}
