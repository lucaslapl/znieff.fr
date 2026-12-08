<?php

namespace Tests\Feature;

use App\Mail\ContactMessage;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Formulaire de contact (/contact) : la page est publique, le POST
 * valide envoie un courriel à l'éditeur (objet « Contact Portail
 * ZNIEFF - {objet} », réponse à l'expéditeur) puis redirige avec un
 * message de confirmation ; validation RGPD (consentement obligatoire,
 * honeypot) et throttling anti-spam. Aucune donnée n'est en base.
 */
class ContactTest extends TestCase
{
    /** @return array<string, mixed> */
    private function payloadValide(array $ecrasements = []): array
    {
        return array_merge([
            'nom' => 'Jean Dupont',
            'email' => 'jean.dupont@example.fr',
            'objet' => 'Question sur une fiche ZNIEFF',
            'message' => 'Bonjour, une question sur la fiche d\'une zone proche de chez moi.',
            'consentement' => true,
        ], $ecrasements);
    }

    public function test_la_page_contact_est_publique(): void
    {
        $reponse = $this->get('/contact');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Contact/Index')
            ->where('meta.title', 'Contact')
            ->where('meta.canonical', route('contact.index'))
            ->has('meta.description'));
    }

    public function test_un_message_valide_est_envoye_par_mail(): void
    {
        Mail::fake();

        $reponse = $this->post('/contact', $this->payloadValide());

        $reponse->assertRedirect(route('contact.index'));
        $reponse->assertSessionHas('flash.contact');

        Mail::assertSent(ContactMessage::class, function (ContactMessage $mail): bool {
            $mail->assertTo((string) config('portail.contact.email'));
            $mail->assertHasSubject('Contact Portail ZNIEFF - Question sur une fiche ZNIEFF');
            $replyTo = collect($mail->replyTo);

            return $replyTo->contains(function ($a) {
                $adresse = is_array($a) ? ($a['address'] ?? null) : $a->address;
                $nom = is_array($a) ? ($a['name'] ?? null) : $a->name;

                return $adresse === 'jean.dupont@example.fr' && $nom === 'Jean Dupont';
            })
                && $mail->donnees['nom'] === 'Jean Dupont'
                && $mail->donnees['email'] === 'jean.dupont@example.fr'
                && $mail->donnees['objet'] === 'Question sur une fiche ZNIEFF';
        });
    }

    public function test_les_champs_obligatoires_et_le_consentement_sont_requis(): void
    {
        Mail::fake();

        $reponse = $this->post('/contact', []);

        $reponse->assertSessionHasErrors(['nom', 'email', 'objet', 'message', 'consentement']);
        Mail::assertNothingSent();
    }

    public function test_le_consentement_refuse_est_rejete(): void
    {
        Mail::fake();

        $reponse = $this->post('/contact', $this->payloadValide(['consentement' => false]));

        $reponse->assertSessionHasErrors(['consentement']);
        Mail::assertNothingSent();
    }

    public function test_le_honeypot_rempli_est_rejete(): void
    {
        Mail::fake();

        $reponse = $this->post('/contact', $this->payloadValide(['societe' => 'Bot & Co']));

        $reponse->assertSessionHasErrors(['societe']);
        Mail::assertNothingSent();
    }

    public function test_l_email_doivent_etre_valide(): void
    {
        Mail::fake();

        $reponse = $this->post('/contact', $this->payloadValide(['email' => 'pas-un-email']));

        $reponse->assertSessionHasErrors(['email']);
        Mail::assertNothingSent();
    }

    public function test_un_echec_denvoi_ne_produit_pas_une_500(): void
    {
        // SMTP injoignable côté serveur : l'exception est loguée et le
        // visiteur reçoit le formulaire avec un message d'erreur (flash),
        // jamais une page 500.
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP injoignable'));

        $reponse = $this->post('/contact', $this->payloadValide());

        $reponse->assertRedirect(route('contact.index'));
        $reponse->assertSessionHas('flash.erreur');
        $reponse->assertSessionMissing('flash.contact');
    }

    public function test_la_route_est_throttlee_contre_le_spam(): void
    {
        Mail::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/contact', $this->payloadValide())->assertRedirect(route('contact.index'));
        }

        $this->post('/contact', $this->payloadValide())->assertStatus(429);
        Mail::assertSent(ContactMessage::class, 5);
    }
}
