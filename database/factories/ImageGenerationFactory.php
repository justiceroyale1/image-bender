<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Quality;
use App\Enums\Size;
use App\Enums\Status;
use App\Models\ImageGeneration;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ImageGeneration>
 */
class ImageGenerationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<model-property<ImageGeneration>, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'prompt' => fake()->sentence(),
            'quality' => Quality::Medium,
            'size' => Size::Square,
            'status' => Status::Queued,
            'estimated_cost' => '0.000000000',
            'reference_images' => null,
            'image_url' => null,
            'image_url_expires_at' => null,
        ];
    }
}
