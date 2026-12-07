<?php

namespace App\Http\Controllers\Concerns;

use App\Models\PrescriptionRequest;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * doc 112 D-184 — a prescription photo, streamed from the private disk by a route that has
 * already decided the caller may see it. `private, no-store`: a medical document is never
 * kept by a shared cache or the browser's disk cache.
 */
trait StreamsPrescriptionImages
{
    protected function streamImage(PrescriptionRequest $prescription, int $index): StreamedResponse
    {
        $image = $prescription->image($index);
        $disk = Storage::disk('local');

        abort_unless($image !== null && $disk->exists($image['path']), 404);

        return $disk->response($image['path'], null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline',
        ]);
    }
}
