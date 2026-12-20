<?php

namespace App\Http\Controllers;

use App\Services\FacilityContext;
use App\Services\FacilityLogo;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FacilityLogoController
{
    public function __invoke(FacilityContext $facility, FacilityLogo $logos): BinaryFileResponse
    {
        $logo = $logos->image($facility->current());
        abort_unless($logo, 404);

        return response()->file($logo['path'], [
            'Content-Type' => $logo['mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, no-cache',
        ]);
    }
}
