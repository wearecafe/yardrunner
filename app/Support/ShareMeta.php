<?php

namespace App\Support;

use App\Models\Tenant;
use App\Share\ShareCard;
use App\Share\ShareCards;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The link preview (Open Graph and Twitter card) for public pages: the home
 * page, the help center, the sign-in pages and the pages a yard's customers
 * open. Each page's words and image come from its card (App\Share\ShareCards).
 * Pages behind a sign-in get none, so a shared link to a yard's orders shows
 * nothing about them.
 */
class ShareMeta
{
    public const IMAGE = '/og-image.png';

    public const TITLE = 'YardRunner: inventory, orders and rentals for masonry and landscape supply yards';

    public const DESCRIPTION = 'The counter, the yard, the trucks, the rental fleet and the contractor portal in one system for masonry and landscape supply yards. Accounting goes to QuickBooks Online.';

    /** Middleware that means a page needs someone signed in (or a private link). */
    private const PRIVATE_MIDDLEWARE = ['auth', 'verified', 'portal', 'back-office', 'time', 'signed'];

    /**
     * @param  array<string, mixed>  $page  The Inertia page object.
     * @return array{title: string, description: string, url: string, image: string, alt: string, site: string}|null
     */
    public static function for(Request $request, array $page): ?array
    {
        if (! self::isPublic($request)) {
            return null;
        }

        $card = self::card($request, $page);

        return [
            'title' => $card->title ?? self::TITLE,
            'description' => Str::limit($card->summary ?? self::DESCRIPTION, 200),
            'url' => $request->url(),
            'image' => $card?->imageUrl() ?? url(self::IMAGE),
            'alt' => $card->headline ?? self::TITLE,
            'site' => $card->siteName ?? 'YardRunner',
        ];
    }

    /**
     * The page's own card. Null (the home page, and sign-in steps like a
     * password reset) uses the YardRunner image and words.
     *
     * @param  array<string, mixed>  $page
     */
    private static function card(Request $request, array $page): ?ShareCard
    {
        $cards = app(ShareCards::class);
        $category = $page['props']['category']['slug'] ?? '';
        $yard = fn (string $name, ?Tenant $tenant): ?ShareCard => $tenant === null ? null : $cards->yard($tenant, $name);
        $named = $request->route('tenant');
        $named = $named instanceof Tenant ? $named : null;

        return match ($page['component'] ?? null) {
            'auth/login' => $cards->page('login'),
            'auth/register' => $cards->page('register'),
            'auth/demo' => $cards->page('demo'),
            'help/index', 'help/search' => $cards->page('help'),
            'help/category' => $cards->page("help/{$category}"),
            'help/article' => $cards->page("help/{$category}/".($page['props']['article']['slug'] ?? '')),
            'public/book' => $yard('booking', $named),
            'portal/login' => $yard('portal', $named),
            // Private links: the controller set the tenant from the token.
            'public/quote' => $yard('quote', CurrentTenant::get()),
            'kiosk/agreement' => $yard('agreement', CurrentTenant::get()),
            default => null,
        };
    }

    private static function isPublic(Request $request): bool
    {
        $route = $request->route();
        if ($route === null) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            $name = Str::before($middleware, ':');
            if (in_array($name, self::PRIVATE_MIDDLEWARE, true)) {
                return false;
            }
        }

        return true;
    }
}
