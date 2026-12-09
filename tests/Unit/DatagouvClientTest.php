<?php

namespace Tests\Unit;

use App\Services\DatagouvClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le client data.gouv.fr ne lit que les métadonnées publiques (ressources,
 * last_modified, checksum « analysis: ») — jamais de téléchargement de
 * données. Repli sur null si l'API est indisponible.
 */
class DatagouvClientTest extends TestCase
{
    public function test_metadonnees_extraites_des_ressources(): void
    {
        Http::fake([
            'www.data.gouv.fr/api/1/datasets/inpn-donnees-du-programme-znieff/' => Http::response([
                'modified' => '2026-12-09T06:00:00+00:00',
                'resources' => [
                    [
                        'id' => 'aaa-111',
                        'title' => 'Contours ZNIEFF I (Métropole)',
                        'url' => 'https://inpn.mnhn.fr/docs/Shape/znieff1.zip',
                        'last_modified' => '2026-12-09T05:33:50+00:00',
                        'extras' => ['analysis:checksum' => 'abc123'],
                    ],
                    [
                        'id' => 'bbb-222',
                        'title' => 'Ressource sans extras',
                        'url' => 'https://inpn.mnhn.fr/docs/Shape/znieff2.zip',
                        'last_modified' => '2026-12-09T03:00:42+00:00',
                    ],
                    ['title' => 'sans id, ignorée'],
                ],
            ]),
        ]);

        $dataset = $this->app->make(DatagouvClient::class)->dataset('inpn-donnees-du-programme-znieff');

        $this->assertSame('2026-12-09T06:00:00+00:00', $dataset['modified']);
        $this->assertCount(2, $dataset['resources']);
        $this->assertSame([
            'id' => 'aaa-111',
            'title' => 'Contours ZNIEFF I (Métropole)',
            'url' => 'https://inpn.mnhn.fr/docs/Shape/znieff1.zip',
            'last_modified' => '2026-12-09T05:33:50+00:00',
            'checksum' => 'abc123',
        ], $dataset['resources'][0]);
        $this->assertNull($dataset['resources'][1]['checksum']);
    }

    public function test_api_indisponible_repli_sur_null(): void
    {
        Http::fake(['www.data.gouv.fr/*' => Http::response('', 503)]);

        $this->assertNull($this->app->make(DatagouvClient::class)->dataset('inpn-donnees-du-programme-natura-2000'));
    }
}
