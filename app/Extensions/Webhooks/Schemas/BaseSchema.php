<?php

namespace App\Extensions\Webhooks\Schemas;

use App\Enums\TablerIcon;
use App\Enums\WebhookScope;
use App\Helpers\OutboundUrlGuard;
use App\Models\WebhookConfiguration;
use BackedEnum;
use Filament\Schemas\Components\Component;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

abstract class BaseSchema implements WebhookSchemaInterface
{
    abstract public function getId(): string;

    public function getLabel(): string
    {
        return Str::headline($this->getId());
    }

    public function getColor(): ?string
    {
        return null;
    }

    public function getIcon(): string|BackedEnum|null
    {
        return TablerIcon::Webhook;
    }

    /** @return Component[] */
    public function getFormComponents(WebhookScope $scope): array
    {
        return [];
    }

    public function getPreviewComponent(): ?string
    {
        return null;
    }

    /** @return string[] */
    public function getPreviewFields(): array
    {
        return [];
    }

    public function matchesEndpoint(string $endpoint): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function getPayloadRules(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function mutateFormDataBeforeSave(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function mutateFormDataBeforeFill(array $data): array
    {
        return $data;
    }

    /**
     * @param  array<string, mixed>  $eventData
     * @return array<string, mixed>
     */
    public function preparePayload(WebhookConfiguration $webhookConfiguration, array $eventData): array
    {
        return $eventData;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $eventData
     * @return array<string, string>
     */
    public function prepareHeaders(WebhookConfiguration $webhookConfiguration, array $payload, array $eventData): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    public function deliver(WebhookConfiguration $webhookConfiguration, array $payload, array $headers): Response
    {
        return $this->request($webhookConfiguration)
            ->withHeaders($headers)
            ->post($webhookConfiguration->endpoint, $payload);
    }

    /**
     * A request that only connects to the addresses that were checked for this webhook's endpoint.
     * Types with their own deliver() should start from this one too.
     *
     * @throws RuntimeException when the endpoint is on a private network that is not allowed, or can't be pinned without cURL
     */
    protected function request(WebhookConfiguration $webhookConfiguration): PendingRequest
    {
        $resolve = App::make(OutboundUrlGuard::class)->resolve($webhookConfiguration->endpoint, config('panel.webhook.allowed_hosts', []));
        if ($resolve === null) {
            throw new RuntimeException("Webhook #$webhookConfiguration->id was not delivered, its endpoint can't be resolved or is not allowed. Private addresses have to be listed in APP_WEBHOOK_ALLOWED_HOSTS.");
        }

        // A redirect could lead back to a private address
        $request = Http::timeout($this->getTimeout())->withoutRedirecting();

        if ($resolve !== []) {
            // Only cURL can connect to a given address
            if (!function_exists('curl_init')) {
                throw new RuntimeException("Webhook #$webhookConfiguration->id was not delivered, the PHP cURL extension is required.");
            }

            $request->setHandler(new CurlHandler())->withOptions(['curl' => [CURLOPT_RESOLVE => $resolve]]);
        }

        return $request;
    }

    public function wasSuccessful(Response $response): bool
    {
        return $response->successful();
    }

    public function retryAfter(Response $response): ?int
    {
        return null;
    }

    /**
     * Request timeout in seconds, used by the default deliver() implementation.
     */
    protected function getTimeout(): int
    {
        return (int) config('panel.webhook.timeout', 30);
    }
}
