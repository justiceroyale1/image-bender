<?php

declare(strict_types=1);

namespace App\Data\ImageGeneration;

readonly class PricingData
{
    /**
     * @param  array{input_text_tokens: string, input_image_tokens: string, output_tokens: string, reasoning_tokens: string}  $rates
     * @param  array{
     *     characters_per_text_token: int,
     *     text_token_variance: float,
     *     per_reference_image: int,
     *     output: array<string, array<string, int>>,
     *     reasoning: array<string, array{min: int, max: int}>
     * }  $tokens
     */
    public function __construct(
        public string $currency,
        public string $unit,
        public array $rates,
        public array $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            currency: (string) $data['currency'],
            unit: (string) $data['unit'],
            rates: [
                'input_text_tokens' => (string) $data['rates']['input_text_tokens'],
                'input_image_tokens' => (string) $data['rates']['input_image_tokens'],
                'output_tokens' => (string) $data['rates']['output_tokens'],
                'reasoning_tokens' => (string) $data['rates']['reasoning_tokens'],
            ],
            tokens: [
                'characters_per_text_token' => (int) $data['tokens']['characters_per_text_token'],
                'text_token_variance' => (float) $data['tokens']['text_token_variance'],
                'per_reference_image' => (int) $data['tokens']['per_reference_image'],
                'output' => $data['tokens']['output'],
                'reasoning' => $data['tokens']['reasoning'],
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'unit' => $this->unit,
            'rates' => $this->rates,
            'tokens' => $this->tokens,
        ];
    }
}
