<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Blocks the request with a visible dump unless `?dev=1` is passed —
     * a manual safety switch for push endpoints during testing.
     */
    protected function guardDevMode()
    {
        if (request()->query('dev', 0) == 0 && config('app.dev_mode_checked')) {
            return response()->json(['error' => 'Dev mode is enabled.']);
        }
    }
}
