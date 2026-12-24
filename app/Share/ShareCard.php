<?php

namespace App\Share;

use App\Email\BrandSettings;

/**
 * What one public page's link preview says: the words in its tags and the
 * words drawn on its image (CardImage). Everything here is public, so it
 * never holds a customer, a document number or an amount.
 */
final readonly class ShareCard
{
    /** Bump when CardImage's design changes, so chat apps fetch the new image. */
    private const DESIGN = 1;

    /**
     * @param  string  $title  The preview's title, in the page's tags
     * @param  string  $headline  The large text on the image
     * @param  string  $summary  The line under it, and the preview's description
     * @param  string  $eyebrow  The small label above the headline
     * @param  BrandSettings|null  $brand  The yard's brand; null is YardRunner's own look
     * @param  array{0: string, 1: array<string, string>}  $route  The image's route and parameters
     */
    public function __construct(
        public string $title,
        public string $headline,
        public string $summary,
        public array $route,
        public string $eyebrow = '',
        public string $siteName = 'YardRunner',
        public ?BrandSettings $brand = null,
    ) {}

    /**
     * The image's address. It changes whenever the image would, because chat
     * apps and the edge cache keep what they fetched by address.
     */
    public function imageUrl(): string
    {
        return route($this->route[0], [...$this->route[1], 'v' => $this->version()]);
    }

    public function version(): string
    {
        return substr(hash('sha256', (string) json_encode([
            self::DESIGN, $this->eyebrow, $this->headline, $this->summary, $this->brand?->toArray(),
        ])), 0, 12);
    }
}
