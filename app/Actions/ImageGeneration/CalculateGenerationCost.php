<?php

declare(strict_types=1);

namespace App\Actions\ImageGeneration;

use App\Data\ImageGeneration\PricingData;

readonly class CalculateGenerationCost
{
    private const int SCALE = 9;

    private const string PER_MILLION = '1000000';

    public function __construct(
        private string $markupMultiplier,
    ) {}

    public static function make(): self
    {
        $multiplier = config('ai-image.markup_multiplier', '1.25');

        return new self(
            markupMultiplier: is_numeric($multiplier) ? (string) $multiplier : '1.25',
        );
    }

    /**
     * Worst-case marked-up estimate used before generation completes.
     *
     * @param  array<int, string>  $referenceImages
     * @return array{provider_cost: string, user_cost: string}
     */
    public function estimate(
        PricingData $pricing,
        string $prompt,
        string $quality,
        string $size,
        array $referenceImages = [],
    ): array {
        $trimmed = trim($prompt);

        if ($trimmed === '') {
            return [
                'provider_cost' => '0.000000000',
                'user_cost' => '0.000000000',
            ];
        }

        $charsPerToken = to_numeric_string($pricing->tokens['characters_per_text_token']);
        $variance = to_numeric_string($pricing->tokens['text_token_variance']);
        $baseTextTokens = to_numeric_string(ceil(mb_strlen($trimmed) / $charsPerToken));
        $maxTextTokens = bcmul($baseTextTokens, bcadd('1', $variance, self::SCALE), self::SCALE);

        $validRefs = count(array_filter($referenceImages, fn (string $url): bool => trim($url) !== ''));
        $imageTokens = (string) ($validRefs * $pricing->tokens['per_reference_image']);

        $outputTokens = (string) ($pricing->tokens['output'][$quality][$size] ?? 0);
        $reasoningTokens = (string) ($pricing->tokens['reasoning'][$quality]['max'] ?? 0);

        $providerCost = $this->computeFromTokens(
            usage: [
                'input_text_tokens' => $maxTextTokens,
                'input_image_tokens' => $imageTokens,
                'output_tokens' => $outputTokens,
                'reasoning_tokens' => $reasoningTokens,
            ],
            rates: $pricing->rates,
        );

        return $this->withMarkup($providerCost);
    }

    /**
     * Exact costs calculated from the succeeded generation's locked-in rates and actual token usage.
     *
     * @param  array{input_text_tokens: int|string, input_image_tokens: int|string, output_tokens: int|string, reasoning_tokens: int|string}  $usage
     * @param  array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}  $rates
     * @return array{provider_cost: string, user_cost: string}
     */
    public function actual(array $usage, array $rates): array
    {
        $providerCost = $this->computeFromTokens($usage, $rates);

        return $this->withMarkup($providerCost);
    }

    /**
     * @param  array<string, int|string>  $usage
     * @param  array<string, string>  $rates
     */
    private function computeFromTokens(array $usage, array $rates): string
    {
        $textRate = to_numeric_string($rates['input_text_tokens'] ?? null);
        $imageRate = to_numeric_string($rates['input_image_tokens'] ?? null);
        $outputRate = to_numeric_string($rates['output_tokens'] ?? null);
        $reasoningRate = to_numeric_string($rates['reasoning_tokens'] ?? null);

        $textCost = bcdiv(
            bcmul(to_numeric_string($usage['input_text_tokens'] ?? 0), $textRate, self::SCALE),
            self::PER_MILLION,
            self::SCALE
        );

        $imageCost = bcdiv(
            bcmul(to_numeric_string($usage['input_image_tokens'] ?? 0), $imageRate, self::SCALE),
            self::PER_MILLION,
            self::SCALE
        );

        $outputCost = bcdiv(
            bcmul(to_numeric_string($usage['output_tokens'] ?? 0), $outputRate, self::SCALE),
            self::PER_MILLION,
            self::SCALE
        );

        $reasoningCost = bcdiv(
            bcmul(to_numeric_string($usage['reasoning_tokens'] ?? 0), $reasoningRate, self::SCALE),
            self::PER_MILLION,
            self::SCALE
        );

        return bcadd(
            bcadd($textCost, $imageCost, self::SCALE),
            bcadd($outputCost, $reasoningCost, self::SCALE),
            self::SCALE
        );
    }

    /**
     * @return array{provider_cost: string, user_cost: string}
     */
    private function withMarkup(string $providerCost): array
    {
        $userCost = bcmul(to_numeric_string($providerCost), to_numeric_string($this->markupMultiplier), self::SCALE);

        return [
            'provider_cost' => $providerCost,
            'user_cost' => $userCost,
        ];
    }
}
