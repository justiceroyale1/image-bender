<?php

declare(strict_types=1);

namespace App\Actions\ImageGeneration;

use App\Data\ImageGeneration\NewImageGenerationData;
use App\Enums\Status;
use App\Exceptions\Credits\InsufficientCreditsException;
use App\Jobs\SubmitImageGeneration;
use App\Models\CreditWallet;
use App\Models\ImageGeneration;
use Illuminate\Support\Facades\DB;

class CreateNewImageGeneration
{
    public function execute(NewImageGenerationData $data): ImageGeneration
    {
        return DB::transaction(function () use ($data): ImageGeneration {
            // 1. Check idempotency first so retries of an already-created generation succeed
            $existing = ImageGeneration::where('user_id', $data->userId)
                ->where('idempotency_key', $data->idempotencyKey)
                ->first();

            if ($existing) {
                if ($existing->dispatched_at === null) {
                    dispatch(new SubmitImageGeneration($existing))->afterCommit();
                    $existing->update(['dispatched_at' => now()]);
                }

                return $existing;
            }

            // 2. Lock wallet & subtract in-flight (queued/processing) estimated costs
            $wallet = CreditWallet::lockForUpdate()
                ->where('user_id', $data->userId)
                ->first();

            $inFlightCost = ImageGeneration::where('user_id', $data->userId)
                ->whereNull('user_cost') // Not yet billed
                ->whereIn('status', Status::inFlightStatuses())
                ->pluck('estimated_cost')
                ->reduce(
                    fn (string $carry, string $cost): string => bcadd($carry, to_numeric_string($cost), 9),
                    '0.000000000'
                );

            $walletBalance = number_format($wallet->balance ?? 0.0, 9, '.', '');
            $availableForNewJobs = bcsub($walletBalance, $inFlightCost, 9);

            if (bccomp($availableForNewJobs, to_numeric_string($data->estimatedCost), 9) < 0) {
                throw new InsufficientCreditsException;
            }

            // 3. Create generation (deduction happens later on webhook completion)
            $generation = ImageGeneration::create([
                'user_id' => $data->userId,
                'idempotency_key' => $data->idempotencyKey,
                'prompt' => $data->prompt,
                'quality' => $data->quality,
                'size' => $data->size,
                'estimated_cost' => $data->estimatedCost,
                'reference_images' => $data->referenceImages,
            ]);

            dispatch(new SubmitImageGeneration($generation))->afterCommit();
            $generation->update(['dispatched_at' => now()]);

            return $generation;
        });
    }
}
