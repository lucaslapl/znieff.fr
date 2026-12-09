<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * scribe:fix-array-examples : la spec OpenAPI générée par Scribe embarque
 * des exemples de tableaux d'objets, que les visionneuses tierces
 * (data.gouv.fr…) affichent en « [object Object] ». La commande les
 * supprime sans toucher aux exemples scalaires, d'objets ni aux exemples
 * de réponses complètes.
 */
class ScribeFixArrayExamplesTest extends TestCase
{
    private string $fichier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fichier = tempnam(sys_get_temp_dir(), 'openapi-test-').'.yaml';
    }

    protected function tearDown(): void
    {
        @unlink($this->fichier);
        parent::tearDown();
    }

    public function test_supprime_les_exemples_de_tableaux_d_objets(): void
    {
        $spec = [
            'openapi' => '3.0.3',
            'paths' => [
                '/api/v1/communes' => [
                    'get' => [
                        'responses' => [
                            200 => [
                                'content' => [
                                    'application/json' => [
                                        'schema' => [
                                            // exemple de réponse complète : conservé
                                            'example' => ['data' => ['items' => [['insee' => '27375']]]],
                                            'type' => 'object',
                                            'properties' => [
                                                'data' => [
                                                    'type' => 'object',
                                                    'properties' => [
                                                        'items' => [
                                                            'type' => 'array',
                                                            // exemple tableau d'objets : supprimé
                                                            'example' => [['insee' => '27375'], ['insee' => '27394']],
                                                            'items' => [
                                                                'type' => 'object',
                                                                'properties' => [
                                                                    'insee' => ['type' => 'string', 'example' => '27375'],
                                                                ],
                                                            ],
                                                        ],
                                                        'tags' => [
                                                            'type' => 'array',
                                                            // exemple tableau scalaire : conservé
                                                            'example' => ['a', 'b'],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        file_put_contents($this->fichier, Yaml::dump($spec, 20, 2));

        $this->assertSame(0, Artisan::call('scribe:fix-array-examples', ['--file' => $this->fichier]));

        $nettoyee = Yaml::parseFile($this->fichier);
        $schema = $nettoyee['paths']['/api/v1/communes']['get']['responses'][200]['content']['application/json']['schema'];

        // exemple de tableau d'objets supprimé, schéma items conservé
        $this->assertArrayNotHasKey('example', $schema['properties']['data']['properties']['items']);
        $this->assertSame('27375', $schema['properties']['data']['properties']['items']['items']['properties']['insee']['example']);
        // exemple de tableau scalaire conservé
        $this->assertSame(['a', 'b'], $schema['properties']['data']['properties']['tags']['example']);
        // exemple de réponse complète conservé
        $this->assertSame([['insee' => '27375']], $schema['example']['data']['items']);
    }

    public function test_fichier_absent_renvoie_une_erreur(): void
    {
        $this->assertSame(1, Artisan::call('scribe:fix-array-examples', ['--file' => '/nonexistent/openapi.yaml']));
    }
}
