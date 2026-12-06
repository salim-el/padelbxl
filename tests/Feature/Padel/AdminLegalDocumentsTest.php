<?php

namespace Tests\Feature\Padel;

use App\Models\LegalDocument;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** F35 : l'administrateur publie une nouvelle version des documents légaux. */
class AdminLegalDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', 'claire.vermeulen@example.test')->firstOrFail();
    }

    private function publish(array $overrides = [])
    {
        return $this->actingAs($this->admin)->post('/admin/legal', [
            'type' => 'terms', 'version' => '2027.1', 'published_at' => today()->toDateString(),
            'content' => ['fr' => 'Nouvelles conditions.', 'nl' => 'Nieuwe voorwaarden.', 'en' => 'New terms.'],
            ...$overrides,
        ]);
    }

    public function test_only_the_administrator_publishes(): void
    {
        $marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
        $this->actingAs($marc)->get('/admin/legal')->assertForbidden();
        $this->actingAs($marc)->post('/admin/legal', [])->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/legal')->assertOk()->assertInertia(fn ($page) => $page->component('admin/legal')->has('versions'));
    }

    public function test_a_new_version_must_be_accepted_and_is_shown_on_the_public_page(): void
    {
        $lucas = User::where('email', 'lucas.martin@example.test')->firstOrFail();
        $this->actingAs($lucas)->get('/bookings')->assertOk();

        $this->publish()->assertSessionHasNoErrors();
        $this->assertSame(3, LegalDocument::where('version', '2027.1')->count());
        $this->assertSame(1, Activity::where('event', 'legal-published')->count());

        $this->actingAs($lucas)->get('/bookings')->assertRedirect('/legal/accept');
        auth()->logout();
        $this->withSession(['locale' => 'nl'])->get('/conditions-generales')
            ->assertInertia(fn ($page) => $page->component('page')->where('page.body', 'Nieuwe voorwaarden.'));
        // La politique de confidentialité n'a pas changé : sa page reste celle du code.
        $this->get('/confidentialite')->assertInertia(fn ($page) => $page->component('legal/privacy'));
    }

    public function test_a_future_version_waits_for_its_date(): void
    {
        $this->publish(['published_at' => today()->addWeek()->toDateString()])->assertSessionHasNoErrors();
        $this->get('/conditions-generales')->assertInertia(fn ($page) => $page->component('legal/terms'));
    }

    public function test_a_version_is_published_once_in_the_three_languages(): void
    {
        $this->publish()->assertSessionHasNoErrors();
        $this->publish(['content' => ['fr' => 'Autre.', 'nl' => 'Ander.', 'en' => 'Other.']])->assertSessionHasErrors('version');
        $this->publish(['version' => '2027.2', 'content' => ['fr' => 'Seulement en français.']])->assertSessionHasErrors(['content.nl', 'content.en']);
        $this->publish(['version' => 'v3', 'published_at' => today()->subDay()->toDateString()])->assertSessionHasErrors(['version', 'published_at']);
        $this->assertSame(['Nouvelles conditions.'], LegalDocument::where('type', 'terms')->where('version', '2027.1')->where('locale', 'fr')->pluck('content')->all());
    }
}
