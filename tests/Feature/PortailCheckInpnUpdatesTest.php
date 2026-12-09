<?php

namespace Tests\Feature;

use App\Models\ReferentielImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * portail:check-inpn-updates : détection des mises à jour des jeux INPN
 * sur data.gouv.fr. Le 1er lancement établit la baseline (aucun
 * signalement), les suivants signalent les ressources nouvelles/modifiées
 * (last_modified ou checksum) et les supprimées. L'état de référence est
 * un JSON local (config surchargée ici vers un fichier temporaire).
 */
class PortailCheckInpnUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private string $fichierEtat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fichierEtat = sys_get_temp_dir().'/datagouv-etat-test-'.uniqid().'.json';
        config(['portail.datagouv.fichier_etat' => $this->fichierEtat]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->fichierEtat)) {
            unlink($this->fichierEtat);
        }

        parent::tearDown();
    }

    private function fakeDataset(string $slug, array $resources, string $modified = '2026-12-09T06:00:00+00:00'): void
    {
        Http::fake([
            "www.data.gouv.fr/api/1/datasets/{$slug}/" => Http::response([
                'modified' => $modified,
                'resources' => $resources,
            ]),
        ]);
    }

    private function ressource(string $id, string $titre, string $lastModified, ?string $checksum = null): array
    {
        $r = [
            'id' => $id,
            'title' => $titre,
            'url' => 'https://inpn.mnhn.fr/docs/Shape/'.$id.'.zip',
            'last_modified' => $lastModified,
        ];
        if ($checksum !== null) {
            $r['extras'] = ['analysis:checksum' => $checksum];
        }

        return $r;
    }

    private function fakeTroisDatasets(string $lastModified = '2026-12-09T05:33:50+00:00'): void
    {
        $this->fakeDataset('inpn-donnees-du-programme-znieff', [
            $this->ressource('z1', 'ZNIEFF I métropole', $lastModified, 'c1'),
        ]);
        $this->fakeDataset('inpn-donnees-du-programme-natura-2000', [
            $this->ressource('sic', 'SIC', $lastModified, 'c2'),
        ]);
        $this->fakeDataset('inpn-donnees-du-programme-espaces-proteges', [
            $this->ressource('ap', 'Aires protégées', $lastModified, 'c3'),
        ]);
    }

    public function test_premier_lancement_baseline_sans_signalement(): void
    {
        $this->fakeTroisDatasets();

        $this->artisan('portail:check-inpn-updates')
            ->expectsOutputToContain('Aucune mise à jour détectée')
            ->assertExitCode(0);

        $this->assertFileExists($this->fichierEtat);
        $etat = json_decode((string) file_get_contents($this->fichierEtat), true);
        $this->assertArrayHasKey('znieff', $etat);
        $this->assertArrayHasKey('z1', $etat['znieff']['resources']);
    }

    public function test_deuxieme_lancement_signale_la_ressource_modifiee(): void
    {
        // Stub stateful : Http::fake appelé une 2e fois ne remplace pas les
        // stubs (le 1er match gagne), on pilote donc la réponse via $phase.
        /** @var int $phase */
        $phase = 1;
        Http::fake(function ($request) use (&$phase) {
            $url = $request->url();
            $datasets = [
                'inpn-donnees-du-programme-znieff' => $phase === 1
                    ? ['modified' => '2026-12-09T06:00:00+00:00', 'resources' => [
                        $this->ressource('z1', 'ZNIEFF I métropole', '2026-12-09T05:33:50+00:00', 'c1'),
                    ]]
                    : ['modified' => '2026-12-10T06:00:00+00:00', 'resources' => [
                        // L'INPN publie une nouvelle version du shapefile ZNIEFF I…
                        $this->ressource('z1', 'ZNIEFF I métropole', '2026-12-10T05:00:00+00:00', 'c1b'),
                        // …et un shapefile ZNIEFF II métropole apparaît.
                        $this->ressource('z2', 'ZNIEFF II métropole', '2026-12-10T05:00:00+00:00', 'c9'),
                    ]],
                'inpn-donnees-du-programme-natura-2000' => ['modified' => '2026-12-09T06:00:00+00:00', 'resources' => [
                    $this->ressource('sic', 'SIC', '2026-12-09T05:33:50+00:00', 'c2'),
                ]],
                'inpn-donnees-du-programme-espaces-proteges' => ['modified' => '2026-12-09T06:00:00+00:00', 'resources' => [
                    $this->ressource('ap', 'Aires protégées', '2026-12-09T05:33:50+00:00', 'c3'),
                ]],
            ];
            foreach ($datasets as $slug => $payload) {
                if (str_contains($url, '/datasets/'.$slug.'/')) {
                    return Http::response($payload);
                }
            }

            return Http::response('', 404);
        });

        $this->artisan('portail:check-inpn-updates')->assertExitCode(0);

        $phase = 2;
        $this->artisan('portail:check-inpn-updates')
            ->expectsOutputToContain('2 mise(s) à jour détectée(s)')
            ->expectsOutputToContain('ZNIEFF I métropole')
            ->expectsOutputToContain('ZNIEFF II métropole')
            ->assertExitCode(0);
    }

    public function test_reset_reinitialise_la_baseline_sans_signalement(): void
    {
        $this->fakeTroisDatasets();
        $this->artisan('portail:check-inpn-updates')->assertExitCode(0);

        $this->fakeTroisDatasets('2026-12-20T05:33:50+00:00');
        $this->artisan('portail:check-inpn-updates', ['--reset' => true])
            ->expectsOutputToContain('Aucune mise à jour détectée')
            ->assertExitCode(0);
    }

    public function test_premier_lancement_signale_les_ressources_publiees_depuis_le_dernier_import(): void
    {
        // Dernier import ZNIEFF le 1er décembre : la ressource publiée le
        // 9 décembre doit être signalée « en attente » dès le 1er lancement
        // (pas de fichier d'état local, comme en production au déploiement).
        ReferentielImport::create([
            'source' => 'znieff',
            'version_source' => 'extraction ZNIEFF INPN — juin 2025',
            'nb_entites' => 20078,
            'importe_le' => '2026-12-01 10:00:00',
        ]);

        $this->fakeTroisDatasets('2026-12-09T05:33:50+00:00');

        $this->artisan('portail:check-inpn-updates')
            ->expectsOutputToContain('1 mise(s) à jour détectée(s)')
            ->expectsOutputToContain('ZNIEFF I métropole')
            ->assertExitCode(0);
    }

    public function test_api_indisponible_code_retour_echec(): void
    {
        Http::fake(['www.data.gouv.fr/*' => Http::response('', 503)]);

        $this->artisan('portail:check-inpn-updates')->assertExitCode(1);
    }
}
