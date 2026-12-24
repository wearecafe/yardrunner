<?php

namespace App\Share;

use App\Email\BrandSettings;
use App\Help\HelpCenter;
use App\Models\Tenant;

/**
 * Every link preview card, by page. The page's tags (ShareMeta) and the
 * image route (ShareImageController) both read it, so they always agree.
 *
 * A new public page gets a card here and its component in ShareMeta.
 */
class ShareCards
{
    /** A yard's pages its customers open. Named in the image's address. */
    public const YARD_PAGES = ['booking', 'portal', 'quote', 'agreement'];

    public function __construct(private readonly HelpCenter $help) {}

    /**
     * A YardRunner page: login, register, demo, help, help/{category} or
     * help/{category}/{article}.
     */
    public function page(string $page): ?ShareCard
    {
        $route = ['share.page', ['page' => $page]];

        return match ($page) {
            'login' => new ShareCard(
                title: 'Log in to YardRunner',
                headline: 'Log in to your yard',
                summary: 'Inventory, orders and rentals for masonry and landscape supply yards.',
                route: $route,
            ),
            'register' => new ShareCard(
                title: 'Set up your yard on YardRunner',
                headline: 'Set up your yard',
                summary: 'Inventory, orders and rentals for masonry and landscape supply yards.',
                route: $route,
            ),
            'demo' => new ShareCard(
                title: 'Try the YardRunner demo yard',
                headline: 'Try the demo yard',
                summary: 'Look around a working supply yard, from the counter to the trucks.',
                route: $route,
            ),
            'help' => new ShareCard(
                title: 'YardRunner Help',
                headline: 'Guides for running your yard',
                summary: 'The counter, pricing, accounts, fulfillment, rentals and QuickBooks.',
                route: $route,
                eyebrow: 'Help center',
            ),
            default => $this->helpPage($page, $route),
        };
    }

    /**
     * A page a yard's customers open, in the yard's brand. Quotes and
     * agreements are private links, so theirs say only which yard sent it
     * and what it is.
     */
    public function yard(Tenant $tenant, string $page): ?ShareCard
    {
        $words = match ($page) {
            'booking' => ["Book equipment at {$tenant->name}", 'Check rates and availability, and reserve online.'],
            'portal' => ["Your account at {$tenant->name}", 'Sign in to see your orders, deliveries and statement.'],
            'quote' => ["Your quote from {$tenant->name}", 'Open the link to see it and accept it.'],
            'agreement' => ["Your rental agreement from {$tenant->name}", 'Open the link to read it and sign it.'],
            default => null,
        };

        if ($words === null) {
            return null;
        }

        return new ShareCard(
            title: $words[0],
            headline: $words[0],
            summary: $words[1],
            route: ['share.yard', ['tenant' => $tenant->slug, 'page' => $page]],
            siteName: $tenant->name,
            brand: BrandSettings::for($tenant),
        );
    }

    /**
     * @param  array{0: string, 1: array<string, string>}  $route
     */
    private function helpPage(string $page, array $route): ?ShareCard
    {
        $parts = explode('/', $page);

        if ($parts[0] !== 'help' || count($parts) < 2 || count($parts) > 3) {
            return null;
        }

        $category = $this->help->category($parts[1]);
        $found = isset($parts[2]) ? $this->help->find($parts[1], $parts[2]) : null;

        if ($category === null || (isset($parts[2]) && $found === null)) {
            return null;
        }

        $title = $found->title ?? $category['title'];

        return new ShareCard(
            title: "{$title} · YardRunner Help",
            headline: $title,
            summary: $found->summary ?? $category['summary'],
            route: $route,
            eyebrow: $found === null ? 'Help center' : "Help: {$category['title']}",
        );
    }
}
