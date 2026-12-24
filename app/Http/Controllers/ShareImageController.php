<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Share\CardImage;
use App\Share\ShareCard;
use App\Share\ShareCards;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Link preview images for public pages. In the marketing group: no session
 * or cookies, the same for everyone, cached at the edge.
 *
 * An image is only drawn at its current address (?v= matches the card).
 * Anything else redirects there, so an old link still gets the right image
 * and made-up addresses can't keep the server drawing.
 */
class ShareImageController extends Controller
{
    public function __construct(private readonly ShareCards $cards, private readonly CardImage $image) {}

    public function page(Request $request, string $page): Response
    {
        return $this->respond($request, $this->cards->page($page));
    }

    public function yard(Request $request, Tenant $tenant, string $page): Response
    {
        // The booking page only exists while Rentals is on (EnsureRentals).
        abort_if($page === 'booking' && ! ($tenant->rentals_enabled && $tenant->billing()->hasAccess), 404);

        return $this->respond($request, $this->cards->yard($tenant, $page));
    }

    private function respond(Request $request, ?ShareCard $card): Response
    {
        abort_if($card === null, 404);

        if ($request->query() !== ['v' => $card->version()]) {
            return redirect()->to($card->imageUrl());
        }

        return response($this->image->render($card), 200, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
