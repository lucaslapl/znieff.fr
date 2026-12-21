<?php

namespace Tests\Feature;

use App\Mail\AvisMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Formulaire d'avis (/avis) : la page est publique, le POST valide envoie
 * un courriel à l'éditeur (objet « Avis Portail ZNIEFF - {type} »). L'avis
 * peut être ANONYME : l'e-mail est facultatif et n'est mis en « répondre à »
 * que s'il est renseigné. Validation RGPD (consentement obligatoire,
 * honeypot) et throttling anti-spam. Aucune donnée n'est en base.
 *
 * Le trait RefreshDatabase est INDISPENSABLE ici : le test d'exposition
 * du flash fait un GET / dont les compteurs (stats) interrogent la base.
 * Sans le trait, aucune migration ne tourne et la requête échoue
 * (« no such table: communes ») — longtemps masqué par le try/catch de
 * faux zéros d'HomeController (supprimé en M3).
 */
class AvisTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payloadValide(array $ecrasements = []): array
    {
        return array_merge([
            'type' => 'suggestion',
            'message' => 'Ce serait bien d\'avoir un export GeoJSON des zonages d\'une commune.',
            'email' => 'jean.dupont@example.fr',
            'consentement' => true,
        ], $ecrasements);
    }

    public function test_la_page_avis_est_publique(): void
    {
        $reponse = $this->get('/avis');

        $reponse->assertOk();
        $reponse->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Avis/Index')
            ->where('meta.title', 'Donnez votre avis')
            ->where('meta.canonical', route('avis.index'))
            ->has('meta.description')
            ->where('typesAvis', ['suggestion', 'bug', 'donnee', 'autre']));
    }

    public function test_un_avis_valide_est_envoye_par_mail_avec_reponse_a(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide());

        // Envoi réussi : redirection vers l'accueil, confirmation en flash.
        $reponse->assertRedirect(route('home'));
        $reponse->assertSessionHas('flash.avis');

        // Le flash est bien exposé à l'arrivée sur l'accueil (bandeau).
        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('flash.avis', 'Merci pour votre avis ! Il a bien été transmis à l\'éditeur du site — vous recevrez une réponse à l\'adresse indiquée.'));

        Mail::assertSent(AvisMessage::class, function (AvisMessage $mail): bool {
            $mail->assertTo((string) config('portail.avis.email'));
            $mail->assertHasSubject('Avis Portail ZNIEFF - Suggestion');
            $replyTo = collect($mail->replyTo);

            return $replyTo->contains(fn ($a) => (is_array($a) ? ($a['address'] ?? null) : $a->address) === 'jean.dupont@example.fr')
                && $mail->donnees['type'] === 'suggestion'
                && $mail->donnees['email'] === 'jean.dupont@example.fr'
                && str_contains($mail->donnees['message'], 'export GeoJSON');
        });
    }

    public function test_un_avis_anonyme_est_accepte_sans_email_et_sans_repondre_a(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide(['email' => '']));

        $reponse->assertRedirect(route('home'));
        $reponse->assertSessionHas('flash.avis');

        Mail::assertSent(AvisMessage::class, function (AvisMessage $mail): bool {
            return $mail->donnees['email'] === null
                && $mail->replyTo === [];
        });
    }

    public function test_le_type_le_message_et_le_consentement_sont_requis(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', [
            'type' => '',
            'message' => '',
            'consentement' => false,
        ]);

        $reponse->assertSessionHasErrors(['type', 'message', 'consentement']);
        Mail::assertNothingSent();
    }

    public function test_un_type_inconnu_est_rejete(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide(['type' => 'spam']));

        $reponse->assertSessionHasErrors(['type']);
        Mail::assertNothingSent();
    }

    public function test_le_honeypot_rempli_est_rejete(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide(['societe' => 'Bot Inc.']));

        $reponse->assertSessionHasErrors(['societe']);
        Mail::assertNothingSent();
    }

    public function test_un_email_invalide_est_rejete(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide(['email' => 'pas-un-email']));

        $reponse->assertSessionHasErrors(['email']);
        Mail::assertNothingSent();
    }

    public function test_un_echec_denvoi_ne_produit_pas_une_500(): void
    {
        // SMTP injoignable côté serveur : l'exception est loguée et le
        // visiteur reçoit le formulaire avec un message d'erreur (flash),
        // jamais une page 500.
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP injoignable'));

        $reponse = $this->post('/avis', $this->payloadValide());

        $reponse->assertRedirect(route('avis.index'));
        $reponse->assertSessionHas('flash.erreur');
        $reponse->assertSessionMissing('flash.avis');
    }

    public function test_une_erreur_de_validation_redirige_au_lieu_d_une_500_quand_le_debug_est_off(): void
    {
        // Prod : APP_DEBUG=false. Le rendu d'exceptions personnalisé de
        // bootstrap/app.php ne doit PAS transformer une ValidationException
        // en page d'erreur 500 pour une requête navigateur (HTML) : Laravel
        // doit la convertir en redirection avec erreurs, comme en debug.
        config(['app.debug' => false]);
        Mail::fake();

        $reponse = $this->post('/avis', [
            'type' => 'suggestion',
            'message' => '',
            'consentement' => false,
        ]);

        $reponse->assertStatus(302);
        $reponse->assertSessionHasErrors(['message', 'consentement']);
        Mail::assertNothingSent();
    }

    public function test_la_route_est_throttlee_contre_le_spam(): void
    {
        Mail::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/avis', $this->payloadValide())->assertRedirect(route('home'));
        }

        $this->post('/avis', $this->payloadValide())->assertStatus(429);
        Mail::assertSent(AvisMessage::class, 5);
    }

    /**
     * RGPD (M16) : une erreur de validation redirige avec l'input flashé
     * (withInput) — en production ce flash atterrit dans la table
     * `sessions` (driver database). Le message et l'e-mail (même
     * facultatif) ne doivent JAMAIS y être sérialisés (dontFlash dans
     * bootstrap/app.php) ; les erreurs de validation restent flashées.
     */
    public function test_une_erreur_de_validation_ne_flashe_aucune_donnee_personnelle(): void
    {
        Mail::fake();

        $reponse = $this->post('/avis', $this->payloadValide(['consentement' => false]));

        $reponse->assertSessionHasErrors(['consentement']);
        $reponse->assertSessionMissing('_old_input.message');
        $reponse->assertSessionMissing('_old_input.email');
    }

    /**
     * RGPD (M16) : en cas d'échec SMTP, l'e-mail du visiteur ne doit pas
     * partir dans storage/logs/laravel.log (logs conservés, politique
     * « aucune donnée conservée »).
     */
    public function test_un_echec_denvoi_ne_logue_pas_l_email_du_visiteur(): void
    {
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('SMTP injoignable'));
        // Attente stricte : un appel à Log::error dont le contexte
        // contiendrait l'e-mail du visiteur ne correspondrait pas à
        // cette attente et ferait échouer le test (Mockery).
        Log::shouldReceive('error')->once()->with(
            'Formulaire d\'avis : échec de l\'envoi du courriel.',
            \Mockery::on(fn (array $contexte): bool => ! array_key_exists('email', $contexte)
                && ! array_key_exists('message', $contexte)),
        );

        $this->post('/avis', $this->payloadValide());
    }
}
