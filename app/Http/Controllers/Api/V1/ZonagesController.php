<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Zonage;
use App\Support\Croisements;
use App\Support\Especes;
use App\Support\Recherche;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * ZNIEFF (types I et II) : liste paginée (?q= identifiant ou nom, ?dept=,
 * ?type=z1|z2) et fiche par identifiant national INPN, avec communes et
 * espèces déterminantes paginées (?page_communes=, ?page_especes=,
 * ?groupe=). Espèces hors confidentielles/sensibles (filtre absolu posé
 * côté requête dans App\Support\Especes).
 *
 * @group ZNIEFF
 */
class ZonagesController extends Controller
{
    /**
     * Liste paginée des ZNIEFF (types I et II).
     *
     * @queryParam q string Identifiant national, ancien numéro régional ou nom. Example: 230009093
     * @queryParam dept string Code département (via les communes croisées). Example: 27
     * @queryParam type string Type de zone : z1 ou z2. Example: z2
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $dept = Recherche::dept($request->query('dept'));
        $q = Recherche::terme($request->query('q'));
        $type = $request->query('type') === 'z1' || $request->query('type') === 'z2' ? (string) $request->query('type') : null;

        /** @var LengthAwarePaginator<Zonage> $pages */
        $pages = $this->paginateBornee(
            $this->requete($q, $dept, $type),
            self::PAR_PAGE,
            array_filter(['q' => $q, 'dept' => $dept, 'type' => $type], fn ($v) => $v !== null && $v !== '')
        );

        return $this->json([
            'items' => array_map(fn (Zonage $z) => $this->ligne($z), $pages->items()),
            'pagination' => $this->pagination($pages),
        ]);
    }

    /**
     * Fiche d'une ZNIEFF : attributs INPN, parent/enfants, communes et
     * espèces déterminantes paginées (hors espèces confidentielles/sensibles).
     *
     * @urlParam id string required Identifiant national ZNIEFF (ex. 240009732). Example: 230009093
     *
     * @queryParam page_communes int Page des communes. Example: 1
     * @queryParam page_especes int Page des espèces déterminantes. Example: 1
     * @queryParam groupe string Filtre par groupe taxonomique (ex. Oiseaux). Example: Oiseaux
     */
    public function show(Request $request, string $id): JsonResponse
    {
        /** @var Zonage|null $zonage */
        $zonage = Zonage::query()->find($id);
        if ($zonage === null || ($zonage->famille !== 'z1' && $zonage->famille !== 'z2')) {
            abort(404);
        }

        $communes = Croisements::communesZonagePagine($zonage->id, $this->page($request, 'page_communes'), self::PAR_PAGE);

        $groupes = Especes::groupesZonage($zonage->id);
        $groupe = $request->query('groupe');
        $groupe = is_string($groupe) && in_array($groupe, array_column($groupes, 'groupe'), true) ? $groupe : null;
        $especes = Especes::especesZonagePagine($zonage->id, $this->page($request, 'page_especes'), self::PAR_PAGE, $groupe);

        /** @var Zonage|null $parent */
        $parent = $zonage->parent()->first(['id', 'nom', 'famille']);
        /** @var Collection<int, Zonage> $enfants */
        $enfants = $zonage->enfants()->orderBy('nom')->get(['id', 'nom', 'famille']);

        // Fiche PDF INPN : servie uniquement si importée, présente sur le
        // disque ET zone non sensible — jamais de fuite sur la sensibilité
        // d'une zone via l'API (pas de champ « sensible » exposé).
        $cheminPdf = rtrim((string) config('portail.stockage_pdf'), '/').'/'.$zonage->id.'.pdf';
        $pdfPresent = DB::table('znieff_pdfs')->where('zonage_id', $zonage->id)->exists()
            && is_file($cheminPdf)
            && ! Especes::zoneSensible($zonage->id);

        return $this->json([
            'zonage' => [
                'id' => $zonage->id,
                'type' => $zonage->famille === 'z1' ? 'I' : 'II',
                'famille' => $zonage->famille,
                'nom' => $zonage->nom,
                'num_regional' => $zonage->num_regional,
                'superficie_ha' => $zonage->superficie_ha,
                'superficie_ref_ha' => $zonage->superficie_ref_ha,
                'precision_saisie' => $zonage->precision_saisie,
                'date_crea' => $zonage->date_crea?->toDateString(),
                'date_modif_geo' => $zonage->date_modif_geo?->toDateString(),
                'url_inpn' => $zonage->url_inpn,
                'url' => route('znieff.show', $zonage->id),
                'geojson' => '/geo/zonages/'.$zonage->famille.'/'.$zonage->id.'.geojson',
                'fiche_pdf' => $pdfPresent ? route('znieff.pdf', $zonage->id) : null,
            ],
            'parent' => $parent !== null ? [
                'id' => $parent->id,
                'nom' => $parent->nom,
                'famille' => $parent->famille,
            ] : null,
            'enfants' => $enfants->map(fn (Zonage $z) => [
                'id' => $z->id,
                'nom' => $z->nom,
                'famille' => $z->famille,
            ])->all(),
            'communes' => [
                'items' => $communes['items'],
                'pagination' => $this->blocPagination($communes),
            ],
            'especes' => [
                'items' => array_map(fn (array $e) => $e + [
                    'url' => $e['fiche'] ? route('espece.show', $e['cd_ref']) : null,
                ], $especes['items']),
                'pagination' => $this->blocPagination($especes),
                'groupes' => $groupes,
                'groupe_actif' => $groupe,
            ],
        ]);
    }

    /**
     * @return EloquentBuilder<Zonage>
     */
    private function requete(string $q, ?string $dept, ?string $type): EloquentBuilder
    {
        return Zonage::query()
            ->withCount('communes as nb_communes')
            ->when($type !== null, fn (EloquentBuilder $query) => $query->where('famille', $type))
            ->when($dept !== null, fn (EloquentBuilder $query) => $query->whereHas('communes', fn (EloquentBuilder $c) => $c->where('dept', $dept)))
            ->when($q !== '', function (EloquentBuilder $query) use ($q) {
                $query->where(function (EloquentBuilder $w) use ($q) {
                    if (Recherche::estIdentifiantZnieff($q)) {
                        $w->where('id', $q)->orWhere('num_regional', $q);
                    }
                    $w->orWhere('nom', 'like', '%'.$q.'%');
                });
            })
            ->orderByDesc('superficie_ha');
    }

    /**
     * @return array{id: string, famille: string, type: string, nom: string, num_regional: ?string, superficie_ha: ?float, superficie_ref_ha: ?float, nb_communes: int, date_crea: ?string, date_modif_geo: ?string, url_inpn: ?string, url: string, geojson: string}
     */
    private function ligne(Zonage $z): array
    {
        return [
            'id' => $z->id,
            'famille' => $z->famille,
            'type' => $z->famille === 'z1' ? 'I' : 'II',
            'nom' => $z->nom,
            'num_regional' => $z->num_regional,
            'superficie_ha' => $z->superficie_ha,
            'superficie_ref_ha' => $z->superficie_ref_ha,
            'nb_communes' => (int) $z->nb_communes,
            'date_crea' => $z->date_crea?->toDateString(),
            'date_modif_geo' => $z->date_modif_geo?->toDateString(),
            'url_inpn' => $z->url_inpn,
            'url' => route('znieff.show', $z->id),
            'geojson' => '/geo/zonages/'.$z->famille.'/'.$z->id.'.geojson',
        ];
    }

    /**
     * Bloc pagination uniforme pour les sous-listes paginées par les
     * méthodes de App\Support (Croisements / Especes).
     *
     * @param  array{total: int, page: int, derniere: int}  $p
     * @return array{total: int, page: int, par_page: int, derniere: int}
     */
    private function blocPagination(array $p): array
    {
        return [
            'total' => $p['total'],
            'page' => $p['page'],
            'par_page' => self::PAR_PAGE,
            'derniere' => $p['derniere'],
        ];
    }
}
