<?php

namespace App\Jobs;

use App\Actions\ImageGeneration\CalculateGenerationCost;
use App\Enums\Status;
use App\Models\CreditWallet;
use App\Models\ImageGeneration;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class ProcessPixelforgeWebhook implements ShouldQueue
{
    use Queueable;

    /**
     * Retry up to 5 times in case a webhook arrives before provider_id is persisted.
     */
    public int $tries = 5;

    public function __construct(
        public readonly WebhookEvent $webhookEvent,
    ) {}

    public function handle(): void
    {
        if ($this->webhookEvent->processed_at !== null) {
            return;
        }

        $payload = $this->webhookEvent->payload;
        $eventType = $this->webhookEvent->type;
        $object = $payload['data']['object'] ?? null;

        if (! is_array($object) || empty($object['id'])) {
            $this->webhookEvent->update(['processed_at' => now()]);

            return;
        }

        $generationId = $object['metadata']['generation_id'] ?? null;

        $generationExists = ImageGeneration::lockForUpdate()
            ->when(
                $generationId !== null,
                fn ($query) => $query->where('id', $generationId),
                fn ($query) => $query->where('provider_id', $object['id']),
            )
            ->exists();

        if (! $generationExists) {
            if ($this->attempts() < $this->tries) {
                $this->release(2);
            }

            return;
        }

        DB::transaction(function () use ($eventType, $object, $generationId): void {

            /** @var ImageGeneration|null $generation */
            $generation = ImageGeneration::lockForUpdate()
                ->when(
                    $generationId !== null,
                    fn ($query) => $query->where('id', $generationId),
                    fn ($query) => $query->where('provider_id', $object['id']),
                )
                ->first();

            // Never move backwards from a terminal state (handles out-of-order webhooks)
            if ($generation->status->isTerminal()) {
                $this->markProcessed();

                return;
            }

            match ($eventType) {
                'generation.processing' => $generation->update([
                    'provider_id' => $generation->provider_id ?? $object['id'],
                    'status' => Status::Processing,
                    'provider_response' => $object,
                ]),

                'generation.failed' => $generation->update([
                    'provider_id' => $generation->provider_id ?? $object['id'],
                    'status' => Status::Failed,
                    'provider_error' => $object['error'] ?? null,
                    'provider_response' => $object,
                ]),

                'generation.succeeded' => $this->handleSucceeded($generation, $object),

                default => null,
            };

            $this->markProcessed();
        });
    }

    /**
     * @param  array<string, mixed>  $object
     */
    protected function handleSucceeded(ImageGeneration $generation, array $object): void
    {
        // Bail out early before downloading if already billed/succeeded
        if ($generation->user_cost !== null || $generation->status->isTerminal()) {
            $this->markProcessed();

            return;
        }

        $remoteUrl = is_string($object['image_url'] ?? null) ? $object['image_url'] : null;
        $storedUrl = null;
        $disk = $this->resolveAvailableDisk();

        // Download the PNG outside the DB transaction if a persistent disk is available.
        if (! empty($disk) && ! empty($remoteUrl)) {
            try {
                $response = Http::timeout(30)->get($remoteUrl);

                if ($response->successful()) {
                    $path = "generations/{$generation->ulid}.png";

                    /** @var FilesystemAdapter $storage */
                    $storage = Storage::disk($disk);

                    if (Storage::disk($disk)->put($path, $response->body())) {
                        $storedUrl = url($storage->url($path));
                    }
                }
            } catch (ConnectionException) {
                // Gracefully fall back to $remoteUrl on network/timeout errors
            }
        }

        DB::transaction(function () use ($generation, $object, $remoteUrl, $storedUrl): void {
            // Re-lock inside the transaction to prevent race conditions on concurrent retries
            $lockedGeneration = ImageGeneration::lockForUpdate()->find($generation->id);

            if (! $lockedGeneration || $lockedGeneration->user_cost !== null) {
                $this->markProcessed();

                return;
            }

            $costs = CalculateGenerationCost::make()->actual(
                usage: array_key_exists('usage', $object) ? $object['usage'] : [],
                rates: array_key_exists('rates', $object) ? $object['rates'] : [],
            );

            $lockedGeneration->update([
                'status' => Status::Succeeded,
                'image_url' => $storedUrl ?? $remoteUrl,
                'image_url_expires_at' => $storedUrl !== null
                    ? null
                    : ($object['image_url_expires_at'] ?? null),
                'provider_cost' => $costs['provider_cost'],
                'user_cost' => $costs['user_cost'],
                'provider_response' => $object,
            ]);

            $billedAmount = (float) $costs['user_cost'];

            if ($billedAmount > 0) {
                $wallet = CreditWallet::lockForUpdate()
                    ->where('user_id', $lockedGeneration->user_id)
                    ->first();

                if ($wallet) {
                    $deduction = min($wallet->balance, $billedAmount);
                    $wallet->balance -= $deduction;
                    $wallet->save();
                }
            }

            $this->markProcessed();
        });
    }

    /**
     * Resolve the configured storage disk only if it is properly set up and safe to persist to.
     */
    protected function resolveAvailableDisk(): ?string
    {
        $disk = config('ai-image.storage_disk');

        if (! is_string($disk) || $disk === '') {
            return null;
        }

        /** @var array<string, mixed>|null $diskConfig */
        $diskConfig = config("filesystems.disks.{$disk}");

        if (! is_array($diskConfig)) {
            return null;
        }

        // Prevent writing to local/public disk in production (ephemeral filesystem)
        if (app()->isProduction() && ($diskConfig['driver'] ?? null) === 'local') {
            return null;
        }

        // Verify S3-compatible disks actually have credentials and a bucket configured
        if (($diskConfig['driver'] ?? null) === 's3') {
            $hasBucket = is_string($diskConfig['bucket'] ?? null) && $diskConfig['bucket'] !== '';
            $hasKey = is_string($diskConfig['key'] ?? null) && $diskConfig['key'] !== '';
            $hasSecret = is_string($diskConfig['secret'] ?? null) && $diskConfig['secret'] !== '';

            if (! $hasBucket || ! $hasKey || ! $hasSecret) {
                return null;
            }
        }

        return $disk;
    }

    protected function markProcessed(): void
    {
        $this->webhookEvent->update([
            'processed_at' => now(),
        ]);
    }
}
