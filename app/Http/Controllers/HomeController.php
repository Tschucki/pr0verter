<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;

class HomeController extends Controller
{
    public function __invoke(Request $request)
    {
        return Inertia::render('Converter/Show', [
            'playbackSpeed' => [
                'maxDuration' => (int) config('converter.playback_speed.max_duration'),
                'min' => (float) config('converter.playback_speed.min'),
                'max' => (float) config('converter.playback_speed.max'),
            ],
        ]);
    }
}
