<?php

use App\Enums\Quality;
use App\Enums\Size;
use App\Enums\Status;
use App\Exceptions\Credits\InsufficientCreditsException;
use App\Jobs\SubmitImageGeneration;
use App\Models\CreditWallet;
use App\Models\ImageGeneration;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

function newImageGenerationPayload($overrides = []): array
{
    return array_merge([
        'prompt' => 'An epic battle in space',
        'quality' => Quality::High->value,
        'size' => Size::Landscape->value,
        'reference_images' => [
            'https://picsum.photos/id/866/200/300.jpg',
            'https://picsum.photos/id/1062/200/300.jpg',
        ],
        'idempotency_key' => Str::uuid()->toString(),
        'estimated_cost' => '0.000000000',
    ], $overrides);
}

test('can request new image generation', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 10.000000000,
    ]);

    $payload = newImageGenerationPayload();

    $response = actingAs($user)
        ->post(route('generations.store'), $payload);

    $imageGeneration = ImageGeneration::latest()->first();

    Queue::assertPushed(SubmitImageGeneration::class,
        fn (SubmitImageGeneration $job) => $job->generation->is($imageGeneration)
    );

    $this->assertNotNull($imageGeneration);

    $response->assertRedirectToRoute('generations.show', $imageGeneration->ulid);
});

test('prompt, quality, size, and idempotency_key are required for image generation', function (): void {
    $payload = newImageGenerationPayload([
        'prompt' => null,
        'quality' => null,
        'size' => null,
        'idempotency_key' => null,
    ]);

    $user = User::factory()->create();

    $response = actingAs($user)
        ->post(route('generations.store'), $payload);

    $response->assertInvalid(['prompt', 'quality', 'size', 'idempotency_key']);
});

test('image generation prompt is capped at 4000 characters', function (): void {
    $payload = newImageGenerationPayload([
        'prompt' => str_repeat('a', 4001),
    ]);

    $user = User::factory()->create();

    $response = actingAs($user)
        ->post(route('generations.store'), $payload);

    $response->assertInvalid(['prompt']);
});

test('allows image generation when user has sufficient credits', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 10.000000000,
    ]);

    $response = actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload());

    $imageGeneration = ImageGeneration::latest()->first();

    expect($imageGeneration)->not->toBeNull()
        ->and((float) $imageGeneration->estimated_cost)->toBeGreaterThan(0);

    Queue::assertPushed(SubmitImageGeneration::class);
    $response->assertRedirectToRoute('generations.show', $imageGeneration->ulid);
});

test('blocks image generation when user has no credit wallet or zero balance', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    // No CreditWallet created (defaults to 0.0 balance in CreateNewImageGeneration)

    actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload())
        ->assertRedirect()
        ->assertSessionHasErrors(['credits']);

    expect(ImageGeneration::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('blocks image generation when wallet balance cannot cover the estimated cost', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 0.000000001, // Intentionally too low to cover any generation
    ]);

    $response = actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload())
        ->assertRedirect()
        ->assertSessionHasErrors(['credits']);

    expect(ImageGeneration::count())->toBe(0);
    Queue::assertNothingPushed();
});

test('blocks image generation when in-flight jobs exhaust available credits', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 1.000000000,
    ]);

    // Simulate an active, unbilled generation holding up 0.999999999 in credits
    ImageGeneration::factory()->create([
        'user_id' => $user->id,
        'status' => Status::inFlightStatuses()[0], // e.g., Status::Queued or Status::Processing
        'estimated_cost' => '0.999999999',
        'user_cost' => null, // Must be null so it counts as in-flight
    ]);

    $response = actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload())
        ->assertRedirect()
        ->assertSessionHasErrors(['credits']);

    // Only the initial in-flight record should exist
    expect(ImageGeneration::count())->toBe(1);
    Queue::assertNothingPushed();
});

test('allows new generation if previous jobs are already billed or not in-flight', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 5.000000000,
    ]);

    // Previous job has already been billed (user_cost is set), so it shouldn't block new ones
    ImageGeneration::factory()->create([
        'user_id' => $user->id,
        'status' => Status::inFlightStatuses()[0],
        'estimated_cost' => '4.900000000',
        'user_cost' => '4.900000000',
    ]);

    $response = actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload());

    expect(ImageGeneration::count())->toBe(2);
    Queue::assertPushed(SubmitImageGeneration::class);
    $response->assertRedirect();
});

test('allows idempotent retry even if available credits have since dropped', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    CreditWallet::factory()->create([
        'user_id' => $user->id,
        'balance' => 0.000000000, // User no longer has enough credits for a *new* job
    ]);

    $idempotencyKey = Str::uuid()->toString();

    $existing = ImageGeneration::factory()->create([
        'user_id' => $user->id,
        'idempotency_key' => $idempotencyKey,
        'estimated_cost' => '0.500000000',
        'dispatched_at' => null, // Simulate a previous crash before job dispatch
    ]);

    $response = actingAs($user)
        ->post(route('generations.store'), newImageGenerationPayload([
            'idempotency_key' => $idempotencyKey,
        ]));

    // Should succeed without throwing InsufficientCreditsException and dispatch the job
    $response->assertRedirectToRoute('generations.show', $existing->ulid);
    Queue::assertPushed(SubmitImageGeneration::class, 1);
    expect($existing->fresh()->dispatched_at)->not->toBeNull();
});
