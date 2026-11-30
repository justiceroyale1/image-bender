<?php

namespace App\Http\Controllers;

use App\Actions\Credits\CalculateAvailableCredits;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NewImageGenerationPageController extends Controller
{
    public function __invoke(Request $request, CalculateAvailableCredits $action): Response
    {
        return Inertia::render('generations/New', [
            'availableCredits' => $action->forUser($request->user()),
        ]);
    }
}
