<?php

declare(strict_types=1);

namespace App\Data\ImageGeneration;

use App\Actions\ImageGeneration\CalculateGenerationCost;
use App\Contracts\ImageGenerator;
use App\Http\Requests\StoreImageGenerationRequest;

readonly class NewImageGenerationData
{
    /**
     * @param  array<int, string>  $referenceImages
     */
    public function __construct(
        public int $userId,
        public string $idempotencyKey,
        public string $prompt,
        public string $quality,
        public string $size,
        public string $estimatedCost,
        public array $referenceImages = [],
    ) {}

    public static function fromRequest(StoreImageGenerationRequest $request, ImageGenerator $generator): self
    {
        $prompt = (string) $request->validated('prompt');
        $quality = (string) $request->validated('quality');
        $size = (string) $request->validated('size');
        /** @var array<int, string> $referenceImages */
        $referenceImages = $request->validated('reference_images', []);

        $estimate = CalculateGenerationCost::make()->estimate(
            pricing: $generator->pricing(),
            prompt: $prompt,
            quality: $quality,
            size: $size,
            referenceImages: $referenceImages,
        );

        return new self(
            userId: (int) $request->user()->id,
            idempotencyKey: (string) $request->validated('idempotency_key'),
            prompt: $prompt,
            quality: $quality,
            size: $size,
            estimatedCost: $estimate['user_cost'], // Marked-up worst-case string e.g. "0.448650000"
            referenceImages: $referenceImages,
        );
    }
}
