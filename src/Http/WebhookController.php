<?php

namespace Deva7mad\LaravelCouriersEg\Http;

use Deva7mad\LaravelCouriersEg\CarrierManager;
use Deva7mad\LaravelCouriersEg\Events\TrackingUpdated;
use Deva7mad\LaravelCouriersEg\Redactor;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST {webhooks.path}/{carrier}: public; the carrier's signature or shared secret is the authentication.
 * Answers 404 for a carrier it doesn't know, 401 when verification fails (nothing is parsed), else fires
 * TrackingUpdated per update and answers what the carrier's push protocol expects.
 */
class WebhookController
{
    public function __invoke(Request $request, string $carrier, CarrierManager $couriers, Dispatcher $events): JsonResponse
    {
        abort_unless($couriers->supports($carrier), 404);
        $provider = $couriers->carrier($carrier);
        abort_unless($provider->verifyWebhook($request), 401);

        $payload = (array) Redactor::scrub($request->all());
        foreach ($provider->parseWebhook($request) as $update) {
            $events->dispatch(new TrackingUpdated($carrier, $update, $payload));
        }

        return new JsonResponse($provider->webhookAcknowledgement() ?? (object) []);
    }
}
