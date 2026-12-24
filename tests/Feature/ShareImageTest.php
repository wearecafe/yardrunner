<?php

namespace Tests\Feature;

use App\Email\BrandSettings;
use App\Help\HelpCenter;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Rental;
use App\Models\Tenant;
use App\Share\ShareCards;
use App\Support\Files;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Link preview images: one per public page, drawn from the page's own words.
 */
class ShareImageTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_help_page_has_its_own_image(): void
    {
        $help = app(HelpCenter::class);
        $pages = ['/help', ...array_map(fn (string $c) => "/help/{$c}", array_keys($help->categories()))];

        foreach ($help->all() as $article) {
            $pages[] = $article->url();
        }

        $images = [];

        foreach ($pages as $page) {
            $image = $this->imageOn($this->get($page)->assertOk());
            $this->assertStringContainsString("/share{$page}.png?v=", $image);
            $this->assertIsPreview($this->getImage($image));
            $images[] = $image;
        }

        $this->assertCount(count($pages), array_unique($images));
    }

    public function test_sign_in_pages_have_their_own_images(): void
    {
        foreach (['login', 'register'] as $page) {
            $image = $this->imageOn($this->get("/{$page}")->assertOk());
            $this->assertStringContainsString("/share/{$page}.png", $image);
            $this->assertIsPreview($this->getImage($image));
        }

        $this->assertNotNull(app(ShareCards::class)->page('demo'));
    }

    public function test_images_set_no_cookies_and_are_cached_at_the_edge(): void
    {
        $response = $this->get((string) app(ShareCards::class)->page('login')?->imageUrl())->assertOk();

        $this->assertSame([], $response->headers->getCookies());
        $this->assertStringContainsString('s-maxage', (string) $response->headers->get('Cache-Control'));
    }

    public function test_any_other_address_redirects_to_the_current_image(): void
    {
        $url = (string) app(ShareCards::class)->page('help')?->imageUrl();

        foreach (['/share/help.png', '/share/help.png?v=old', $url.'&again=1', '/share/help.png?v[]=x'] as $old) {
            $response = $this->get($old)->assertRedirect($url);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    public function test_unknown_pages_have_no_image(): void
    {
        $tenant = Tenant::factory()->create();

        foreach (['nope', 'dashboard', 'help/nope', 'help/selling/nope', 'login/selling', 'yard/nope/quote', "yard/{$tenant->slug}/orders"] as $page) {
            $this->get("/share/{$page}.png")->assertNotFound();
        }
    }

    public function test_a_yards_pages_carry_the_yards_name_and_not_yardrunners(): void
    {
        $tenant = Tenant::factory()->create(['name' => 'Stone & Sons "Best" Supply']);

        foreach (['book.show' => 'booking', 'portal.login' => 'portal'] as $route => $page) {
            $response = $this->get(route($route, $tenant->slug))->assertOk()
                ->assertSee('<meta property="og:site_name" content="'.e($tenant->name).'">', false);

            $this->assertStringNotContainsString('YardRunner', $this->previewTags($response));
            $image = $this->imageOn($response);
            $this->assertStringContainsString("/share/yard/{$tenant->slug}/{$page}.png", $image);
            $this->assertIsPreview($this->getImage($image));
        }
    }

    public function test_the_booking_image_is_only_there_while_rentals_is_on(): void
    {
        $tenant = Tenant::factory()->create(['rentals_enabled' => false]);
        $this->get(route('share.yard', [$tenant->slug, 'booking']))->assertNotFound();

        $lapsed = Tenant::factory()->trialEnded()->create();
        $this->get(route('share.yard', [$lapsed->slug, 'booking']))->assertNotFound();
    }

    public function test_private_links_say_only_which_yard_and_what_it_is(): void
    {
        $user = $this->signInToNewTenant();
        $tenant = $user->tenant;
        $this->assertNotNull($tenant);
        $customer = Customer::factory()->create(['first_name' => 'Marguerite', 'last_name' => 'Quillfeather']);

        $order = Order::factory()->create(['customer_id' => $customer->id]);
        $order->forceFill(['quote_token' => 'quote-token-secret', 'total_cents' => 987_654])->save();
        $rental = Rental::factory()->create(['customer_id' => $customer->id]);
        $rental->forceFill(['signing_token' => 'sign-token-secret'])->save();

        auth()->logout();
        CurrentTenant::set(null);

        foreach ([
            ['quotes.public', 'quote-token-secret', 'Your quote from ', $order->number, 'quote'],
            ['rentals.public-sign', 'sign-token-secret', 'Your rental agreement from ', $rental->number, 'agreement'],
        ] as [$route, $token, $title, $number, $page]) {
            $response = $this->get(route($route, $token))->assertOk()
                ->assertSee('<meta property="og:title" content="'.e($title.$tenant->name).'">', false);
            $tags = $this->previewTags($response);

            foreach (['Marguerite', 'Quillfeather', (string) $number, '9,876', '987654', 'YardRunner'] as $private) {
                $this->assertStringNotContainsString($private, $tags);
            }

            $image = $this->imageOn($response);
            $this->assertStringContainsString("/share/yard/{$tenant->slug}/{$page}.png", $image);
            $this->assertStringNotContainsString($token, $image);
            $this->assertIsPreview($this->getImage($image));
        }
    }

    public function test_a_yards_logo_and_colours_change_the_image_and_its_address(): void
    {
        Storage::fake((string) config('yardrunner.files_disk'));
        $tenant = Tenant::factory()->create();
        $url = fn () => (string) app(ShareCards::class)->yard($tenant->refresh(), 'portal')?->imageUrl();
        $before = $url();
        $plain = $this->getImage($before)->getContent();

        BrandSettings::save($tenant, ['primary' => '#1F5F46', 'header_style' => 'brand']);
        $green = $url();
        $this->assertNotSame($before, $green);
        $image = imagecreatefromstring((string) $this->getImage($green)->getContent());
        $this->assertNotFalse($image);
        $this->assertSame(0x1F5F46, imagecolorat($image, 5, 5));
        $this->get($before)->assertRedirect($green);

        CurrentTenant::set($tenant);
        $path = Files::storeUpload(UploadedFile::fake()->image('logo.png', 300, 100), 'branding');
        BrandSettings::save($tenant, ['logo_path' => $path, 'logo_version' => 'abc']);
        $this->assertNotSame($green, $url());
        $this->assertNotSame($plain, $this->getImage($url())->getContent());

        // A logo that's gone or can't be read leaves the words.
        Files::disk()->put($path, 'not an image');
        $this->assertIsPreview($this->getImage($url()));
        Files::disk()->delete($path);
        $this->assertIsPreview($this->getImage($url()));
    }

    public function test_awkward_names_still_draw(): void
    {
        foreach ([str_repeat('Granite ', 30), str_repeat('W', 120), 'Béton & Pavé &#65; Ltée', '石材', ''] as $i => $name) {
            $tenant = Tenant::factory()->create(['name' => $name, 'slug' => "awkward-{$i}"]);
            $this->assertIsPreview($this->getImage((string) app(ShareCards::class)->yard($tenant, 'quote')?->imageUrl()));
        }
    }

    private function getImage(string $url): TestResponse
    {
        // Each page's image is a separate visitor's fetch, not one person's 120 a minute.
        return $this->withoutMiddleware(ThrottleRequests::class)->get($url)->assertOk();
    }

    private function assertIsPreview(TestResponse $response): void
    {
        $response->assertHeader('Content-Type', 'image/png');
        $size = getimagesizefromstring((string) $response->getContent());
        $this->assertNotFalse($size);
        $this->assertSame([1200, 630], [$size[0], $size[1]]);
        // WhatsApp skips large images; these stay well under.
        $this->assertLessThan(300_000, strlen((string) $response->getContent()));
    }

    private function imageOn(TestResponse $response): string
    {
        $this->assertSame(1, preg_match('/property="og:image" content="([^"]+)"/', (string) $response->getContent(), $found));

        return html_entity_decode($found[1]);
    }

    private function previewTags(TestResponse $response): string
    {
        preg_match_all('/<meta (?:property="og:|name="twitter:|name="description")[^>]*>/', (string) $response->getContent(), $found);
        // The page's own address holds its token and is what was shared.
        $tags = array_filter($found[0], fn (string $tag) => ! str_contains($tag, 'og:url'));
        $this->assertNotEmpty($tags);

        return implode("\n", $tags);
    }
}
