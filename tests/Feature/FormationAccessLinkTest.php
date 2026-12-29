<?php

namespace Tests\Feature;

use App\Mail\FormationRegistrationConfirmation;
use App\Models\Formation;
use App\Models\FormationRegistration;
use App\Models\User;
use App\Services\GeniusPayService;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class FormationAccessLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_online_registration_receives_the_access_link_by_email_and_confirmation_page(): void
    {
        Mail::fake();
        $telegram = Mockery::mock(TelegramService::class);
        $telegram->shouldReceive('notifyNewFormationRegistration')->once();
        $this->app->instance(TelegramService::class, $telegram);

        $accessLink = 'https://meet.example.test/formation-room';
        $formation = $this->createFormation($accessLink, isFree: true);

        $this->get(route('formation.show', $formation->slug))
            ->assertOk()
            ->assertDontSee($accessLink);
        $this->get(route('formations'))
            ->assertOk()
            ->assertDontSee($accessLink);

        $this->post(route('formation.register', $formation->slug), [
            'name' => 'Awa Traoré',
            'email' => 'awa@example.test',
            'phone' => '0700000000',
        ])->assertRedirect();

        $registration = FormationRegistration::query()->firstOrFail();

        $this->assertSame('confirmed', $registration->status);

        Mail::assertSent(FormationRegistrationConfirmation::class, function (FormationRegistrationConfirmation $mail) use ($accessLink) {
            return str_contains($mail->render(), $accessLink);
        });

        $this->get(route('formation.confirmation', $registration->token))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Formations/Confirmation')
                ->where('formation.platform_link', $accessLink));
    }

    public function test_unconfirmed_registration_does_not_expose_the_online_access_link(): void
    {
        $accessLink = 'https://meet.example.test/formation-room';
        $formation = $this->createFormation($accessLink);

        $payment = Mockery::mock(GeniusPayService::class);
        $payment->shouldReceive('createPayment')
            ->once()
            ->andReturn([
                'reference' => 'payment-ref',
                'checkout_url' => 'https://pay.example.test/checkout',
            ]);
        $this->app->instance(GeniusPayService::class, $payment);

        $this->post(route('formation.register', $formation->slug), [
            'name' => 'Awa Traoré',
            'email' => 'awa@example.test',
            'phone' => '0700000000',
        ])->assertRedirect('https://pay.example.test/checkout');

        $registration = FormationRegistration::query()->firstOrFail();

        $this->get(route('formation.confirmation', $registration->token))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Formations/Confirmation')
                ->missing('formation.platform_link'));
    }

    public function test_admin_can_resend_formation_details_to_a_confirmed_participant(): void
    {
        Mail::fake();

        $accessLink = 'https://meet.example.test/formation-room';
        $formation = $this->createFormation($accessLink);
        $registration = FormationRegistration::query()->create([
            'formation_id' => $formation->id,
            'name' => 'Awa Traoré',
            'email' => 'awa@example.test',
            'phone' => '0700000000',
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/formations/{$formation->id}/inscriptions/{$registration->id}/email")
            ->assertOk()
            ->assertJson([
                'message' => 'Les informations de la formation ont été envoyées par email.',
            ]);

        Mail::assertSent(FormationRegistrationConfirmation::class, function (FormationRegistrationConfirmation $mail) use ($accessLink) {
            return $mail->hasTo('awa@example.test')
                && str_contains($mail->render(), $accessLink);
        });
    }

    public function test_admin_cannot_send_access_details_to_an_unconfirmed_participant(): void
    {
        Mail::fake();

        $formation = $this->createFormation('https://meet.example.test/formation-room');
        $registration = FormationRegistration::query()->create([
            'formation_id' => $formation->id,
            'name' => 'Awa Traoré',
            'email' => 'awa@example.test',
            'phone' => '0700000000',
            'status' => 'pending',
            'payment_status' => 'unpaid',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/formations/{$formation->id}/inscriptions/{$registration->id}/email")
            ->assertUnprocessable();

        Mail::assertNothingSent();
    }

    private function createFormation(string $accessLink, bool $isFree = false): Formation
    {
        return Formation::query()->create([
            'title' => 'Formation en ligne',
            'slug' => 'formation-en-ligne',
            'type' => 'online',
            'is_free' => $isFree,
            'price' => $isFree ? 0 : 5000,
            'platform_link' => $accessLink,
            'is_published' => true,
        ]);
    }
}
