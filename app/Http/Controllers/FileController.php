<?php

namespace App\Http\Controllers;

use App\Access\RouteAccess;
use App\Models\TimePunch;
use App\Models\User;
use App\Support\Files;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileController extends Controller
{
    public function __invoke(Request $request, string $path): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless(Files::belongsToCurrentTenant($path) && $this->mayOpen($user, $path) && Files::disk()->exists($path), 404);

        return Files::disk()->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Personal papers are for the people whose screens show them. Yard and
     * delivery photos are part of everyone's work.
     */
    private function mayOpen(User $user, string $path): bool
    {
        return match (explode('/', $path)[2] ?? '') {
            // Licences and insurance: customer files and signing at the counter.
            'documents' => RouteAccess::allowsRoute($user, 'customers.edit') || RouteAccess::allowsRoute($user, 'rentals.agreement'),
            'agreements', 'signatures' => RouteAccess::allowsRoute($user, 'rentals.show'),
            // Clock-in photos: whoever approves timesheets, and the person themselves.
            'time-photos' => Gate::forUser($user)->allows('manage-time')
                || TimePunch::query()->where('photo_path', $path)->whereHas('employee', fn ($q) => $q->where('user_id', $user->id))->exists(),
            default => true,
        };
    }
}
