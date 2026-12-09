<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Yaml\Yaml;

/**
 * Post-traitement de la spec OpenAPI générée par Scribe (public/docs/openapi.yaml).
 *
 * Scribe déduit les exemples du schéma des réponses réelles : les nœuds
 * « type: array » dont les items sont des objets reçoivent un exemple
 * liste d'objets. Les visionneuses OpenAPI tierces (dont celle de
 * data.gouv.fr sur les « dataservices ») affichent cet exemple en faisant
 * un String() du tableau JavaScript : « [object Object],[object Object]… ».
 *
 * Cette commande supprime l'exemple des nœuds « type: array » dont
 * l'exemple est une liste d'objets/tableaux (les exemples de tableaux
 * scalaires et d'objets sont conservés : ils s'affichent correctement,
 * propriété par propriété). Les exemples de réponses complètes (bloc
 * « example » de la réponse 200) ne sont pas des nœuds de schéma : ils
 * restent intacts. À lancer après chaque « scribe:generate » :
 *
 *   SCRIBE_BASE_URL=https://znieff.fr php artisan scribe:generate
 *   php artisan scribe:fix-array-examples
 */
class ScribeFixArrayExamplesCommand extends Command
{
    protected $signature = 'scribe:fix-array-examples
        {--file= : chemin de la spec OpenAPI (défaut : public/docs/openapi.yaml)}';

    protected $description = 'Supprime les exemples de tableaux d’objets de la spec OpenAPI (affichés « [object Object] » par les visionneuses)';

    public function handle(): int
    {
        $file = (string) ($this->option('file') ?: public_path('docs/openapi.yaml'));

        if (! is_file($file)) {
            $this->error('Spec introuvable : '.$file);

            return self::FAILURE;
        }

        $spec = Yaml::parseFile($file);
        if (! is_array($spec)) {
            $this->error('Spec illisible : '.$file);

            return self::FAILURE;
        }

        $supprimes = $this->nettoie($spec);

        // Mêmes flags d'écriture que Scribe (Writing\Writer) pour un diff stable.
        file_put_contents(
            $file,
            Yaml::dump($spec, 20, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP)
        );

        $this->info(sprintf('%d exemple(s) de tableau d’objets supprimé(s) dans %s', $supprimes, $file));

        return self::SUCCESS;
    }

    /**
     * Supprime « example » sur les nœuds « type: array » dont l'exemple est
     * une liste contenant au moins un objet/tableau. Retourne le nombre
     * de suppressions.
     */
    private function nettoie(mixed &$node): int
    {
        $n = 0;

        if (is_array($node)) {
            if (($node['type'] ?? null) === 'array'
                && array_key_exists('example', $node)
                && is_array($node['example'])
                && $node['example'] !== []
                && array_is_list($node['example'])
                && count(array_filter($node['example'], fn ($e) => is_array($e))) > 0
            ) {
                unset($node['example']);
                $n++;
            }

            foreach ($node as &$enfant) {
                $n += $this->nettoie($enfant);
            }
            unset($enfant);
        }

        return $n;
    }
}
