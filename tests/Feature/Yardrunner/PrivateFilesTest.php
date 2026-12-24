<?php

namespace Tests\Feature\YardRunner;

use App\Enums\UserRole;
use App\Models\Customer;
use App\Models\CustomerDocument;
use App\Models\Location;
use App\Models\User;
use App\Support\Files;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Licences, insurance certificates, signatures and photos are private to
 * the business they belong to.
 */
class PrivateFilesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('yardrunner.files_disk'));
        $this->user = $this->signInToNewTenant();
        $this->customer = Customer::factory()->create();
    }

    private function licence(?UploadedFile $file = null): CustomerDocument
    {
        $this->post(route('customers.documents.store', $this->customer), [
            'kind' => 'drivers_licence', 'file' => $file ?? UploadedFile::fake()->image('licence.jpg'), 'expires_on' => '2030-01-01', 'reference' => 'W1234',
        ])->assertSessionHasNoErrors();

        return $this->customer->documents()->latest('id')->firstOrFail();
    }

    public function test_a_licence_is_stored_shown_and_deleted(): void
    {
        $document = $this->licence();
        $url = (string) Files::url($document->path);

        $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $this->get($url)->headers->get('Cache-Control'));
        $this->get(route('customers.edit', $this->customer))->assertInertia(fn ($page) => $page->where('documents.0.url', $url));

        $this->delete(route('customers.documents.destroy', [$this->customer, $document]))->assertSessionHasNoErrors();
        $this->get($url)->assertNotFound();
        $this->assertSame(0, CustomerDocument::query()->count());
    }

    public function test_nobody_outside_the_business_can_open_it(): void
    {
        $document = $this->licence();
        $url = (string) Files::url($document->path);

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));

        $this->signInToNewTenant();
        $this->get($url)->assertNotFound();
        $mine = 'tenants/'.auth()->user()?->tenant_id.'/../'.$this->user->tenant_id.substr((string) $document->path, strlen("tenants/{$this->user->tenant_id}"));
        $this->get('/files/'.$mine)->assertNotFound();
        $this->delete(route('customers.documents.destroy', [$this->customer->id, $document->id]))->assertNotFound();
        $this->assertTrue(Files::disk()->exists((string) $document->path));
    }

    public function test_a_document_is_only_deleted_through_its_own_customer(): void
    {
        $document = $this->licence();
        $this->delete(route('customers.documents.destroy', [Customer::factory()->create(), $document]))->assertNotFound();
        $this->assertSame(1, CustomerDocument::query()->count());
    }

    public function test_only_roles_that_handle_customers_open_their_documents(): void
    {
        $url = (string) Files::url($this->licence()->path);
        $yard = Location::query()->firstOrFail();

        foreach ([[UserRole::Sales, true], [UserRole::RentalDesk, true], [UserRole::YardCrew, false], [UserRole::Driver, false], [UserRole::Purchasing, false], [UserRole::ServiceTech, false]] as [$role, $may]) {
            $user = User::factory()->create(['tenant_id' => $this->user->tenant_id]);
            $user->setRoles([$role])->save();
            $user->setYards([$yard->id]);
            $response = $this->actingAs($user->refresh())->get($url);
            $this->assertSame($may, $response->getStatusCode() === 200, "{$role->value}: {$response->getStatusCode()}");
        }
    }

    public function test_a_file_is_named_for_what_it_is_not_what_it_says(): void
    {
        $image = UploadedFile::fake()->image('x.jpg');
        $disguised = new UploadedFile($image->getRealPath(), 'page.html', 'image/jpeg', null, true);
        $document = $this->licence($disguised);
        $this->assertStringEndsWith('.jpg', (string) $document->path);

        // A real file, since Laravel's fake ones report the type their name suggests.
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, '<html><script>alert(1)</script></html>');
        $html = new UploadedFile($path, 'licence.jpg', 'image/jpeg', null, true);
        $this->post(route('customers.documents.store', $this->customer), ['kind' => 'drivers_licence', 'file' => $html])->assertSessionHasErrors('file');
    }
}
