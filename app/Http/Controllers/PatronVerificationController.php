<?php

namespace App\Http\Controllers;

use App\Services\KohaPhotoService;
use Illuminate\Http\Request;

class PatronVerificationController extends Controller
{
    public function __construct(
        protected KohaPhotoService $kohaPhotos,
    ) {
    }

    protected function ensureAccess(Request $request): void
    {
        $user = $request->user()->load('roles');
        $menuConfig = config('koha_menu', []);
        $hasPatronAccess = $user->roles
            ->flatMap(fn ($role) => $menuConfig[$role->name]['menu'] ?? [])
            ->contains('label', 'Patrons');

        abort_unless($hasPatronAccess, 403);
    }

    public function photo(Request $request, int $patronId)
    {
        $this->ensureAccess($request);

        $image = $this->kohaPhotos->get($patronId);

        if ($image === null) {
            abort(404);
        }

        return response($image)
            ->header('Content-Type', 'image/jpeg')
            ->header('Cache-Control', 'private, max-age=3600');
    }
}