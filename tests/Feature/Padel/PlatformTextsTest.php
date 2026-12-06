<?php

namespace Tests\Feature\Padel;

use App\Models\Page;
use App\Models\Translation;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F35 : l'administrateur écrit les pages publiques et corrige les traductions. */
class PlatformTextsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $marc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = User::where('email', 'claire.vermeulen@example.test')->firstOrFail();
        $this->marc = User::where('email', 'marc.dumont@example.test')->firstOrFail();
    }

    public function test_only_the_administrator_edits_texts(): void
    {
        $this->actingAs($this->marc)->get('/admin/texts')->assertForbidden();
        $this->actingAs($this->marc)->put('/admin/texts/pages', ['slug' => 'a-propos', 'locale' => 'fr', 'title' => 'X', 'body' => 'X'])->assertForbidden();
        $this->actingAs($this->marc)->put('/admin/texts/translations', ['locale' => 'nl', 'key' => 'Annuler', 'value' => 'X'])->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/texts')->assertOk()
            ->assertInertia(fn ($page) => $page->component('admin/texts')->has('pages', 0)->has('overrides', 0));
    }

    public function test_a_page_is_shown_in_the_visitor_language_or_in_french(): void
    {
        $this->actingAs($this->admin)->put('/admin/texts/pages', ['slug' => 'a-propos', 'locale' => 'fr', 'title' => 'À propos', 'body' => "Premier.\n\nSecond."])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->admin->id, Page::where('slug', 'a-propos')->value('updated_by'));
        auth()->logout();

        $this->get('/pages/a-propos')->assertOk()->assertInertia(fn ($page) => $page->component('page')->where('page.title', 'À propos'));
        // Pas encore de version néerlandaise : le visiteur lit le français.
        $this->withSession(['locale' => 'nl'])->get('/pages/a-propos')->assertInertia(fn ($page) => $page->where('page.title', 'À propos'));

        Page::create(['slug' => 'a-propos', 'locale' => 'nl', 'title' => 'Over ons', 'body' => 'Tekst.']);
        $this->withSession(['locale' => 'nl'])->get('/pages/a-propos')->assertInertia(fn ($page) => $page->where('page.title', 'Over ons'));
        $this->get('/pages/inconnue')->assertNotFound();
    }

    public function test_saving_twice_updates_the_same_page(): void
    {
        $this->actingAs($this->admin)->put('/admin/texts/pages', ['slug' => 'a-propos', 'locale' => 'fr', 'title' => 'Un', 'body' => 'Un']);
        $this->actingAs($this->admin)->put('/admin/texts/pages', ['slug' => 'a-propos', 'locale' => 'fr', 'title' => 'Deux', 'body' => 'Deux']);
        $this->assertSame(['Deux'], Page::pluck('title')->all());
    }

    public function test_an_invalid_page_is_refused(): void
    {
        $this->actingAs($this->admin)->put('/admin/texts/pages', ['slug' => 'A propos', 'locale' => 'de', 'title' => '', 'body' => ''])
            ->assertSessionHasErrors(['slug', 'locale', 'title', 'body']);
        $this->assertSame(0, Page::count());
    }

    public function test_a_corrected_translation_replaces_the_one_of_the_code(): void
    {
        $this->actingAs($this->admin)->put('/admin/texts/translations', ['locale' => 'nl', 'key' => 'Page enregistrée.', 'value' => 'Pagina bewaard.']);

        // Côté serveur : __() lit la correction.
        $this->actingAs($this->admin)->withSession(['locale' => 'nl'])
            ->put('/admin/texts/pages', ['slug' => 'a-propos', 'locale' => 'fr', 'title' => 'X', 'body' => 'X'])
            ->assertSessionHas('success', 'Pagina bewaard.');
        // Côté interface : la correction est partagée avec useT.
        $this->withSession(['locale' => 'nl'])->get('/pages/a-propos')
            ->assertInertia(fn ($page) => $page->where('translations', ['Page enregistrée.' => 'Pagina bewaard.']));
        $this->withSession(['locale' => 'fr'])->get('/pages/a-propos')->assertInertia(fn ($page) => $page->where('translations', []));
    }

    public function test_deleting_a_translation_brings_back_the_original(): void
    {
        $this->actingAs($this->admin)->put('/admin/texts/translations', ['locale' => 'nl', 'key' => 'Annuler', 'value' => 'Stop']);
        $this->assertSame(['Annuler' => 'Stop'], Translation::overrides('nl'));

        $this->actingAs($this->admin)->delete('/admin/texts/translations/' . Translation::firstOrFail()->id)->assertRedirect();
        $this->assertSame([], Translation::overrides('nl'));
    }
}
