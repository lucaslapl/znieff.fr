<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\NaturaSite;
use App\Support\Croisements;
use App\Support\Especes;
use App\Support\Recherche;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Sites Natura 2000 : liste paginée (?q= code ou nom, ?dept=, ?type=SIC|ZPS)
 * et fiche par code européen (?page_communes=, ?page_habitats=,
 * ?page_especes=).
 *
 * @group Natura 2000
 */
class NaturaController extends Controller
{
    /**
     * Liste paginée des sites Natura 2000.
     *
     * @queryParam q string Code européen ou nom du site. Example: FR2300128
     * @queryParam dept string Code département (via les communes croisées). Example: 27
     * @queryParam type string Type de site : sic (ZSC) ou zps. Example: sic
     * @queryParam page int Page demandée. Example: 1
     */
    public function index(Request $request): JsonResponse
    {
        $dept = Recherche::dept($request->query('dept'));
        $q = Recherche::terme($request->query('q'));
        $typeBrut = $request->query('type');
        $type = is_string($typeBrut) && in_array(strtolower($typeBrut), ['sic', 'zps'], true) ? strtolower($typeBrut) : null;

        /** @var LengthAwarePaginator<NaturaSite> $pages */
        $pages = $this->paginateBornee(
            $this->requete($q, $dept, $type),
            self::PAR_PAGE,
            array_filter(['q' => $q, 'dept' => $dept, 'type' => $type], fn ($v) => $v !== null && $v !== '')
        );

        return $this->json([
            'items' => array_map(fn (NaturaSite $s) => $this->ligne($s), $pages->items()),
            'pagination' => $this->pagination($pages),
        ]);
    }

    /**
     * Fiche d'un site Natura 2000 : attributs, communes, habitats et
     * espèces du formulaire standard (FSD), paginés.
     *
     * @urlParam code string required Code européen du site (ex. FR8212001). Example: FR2300128
     *
     * @queryParam page_communes int Page des communes. Example: 1
     * @queryParam page_habitats int Page des habitats d'intérêt communautaire. Example: 1
     * @queryParam page_especes int Page des espèces du formulaire standard (directives et autres espèces FSD). Example: 1
     */
    public function show(Request $request, string $code): JsonResponse
    {
        $code = strtoupper($code);
        /** @var NaturaSite|null $site */
        $site = NaturaSite::query()->find($code);
        if ($site === null) {
            abort(404);
        }

        $communes = Croisements::communesNaturaPagine($site->code, $this->page($request, 'page_communes'), self::PAR_PAGE);
        $habitats = Especes::habitatsNaturaPagine($site->code, $this->page($request, 'page_habitats'), self::PAR_PAGE);
        $especes = Especes::especesNaturaPagine($site->code, $this->page($request, 'page_especes'), self::PAR_PAGE);

        // DOCOB (document public INPN) : exposé uniquement quand le fichier
        // est réellement servi par la route filtrée /natura/{code}/docob.pdf.
        $cheminDocob = rtrim((string) config('portail.stockage_docob'), '/').'/'.$site->code.'.pdf';
        $docobPresent = DB::table('natura_docob')->where('site_code', $site->code)->exists() && is_file($cheminDocob);

        return $this->json([
            'site' => [
                'code' => $site->code,
                'type' => strtoupper((string) $site->type),
                'nom' => $site->nom,
                'superficie_ha' => $site->superficie_ha,
                'superficie_ref_ha' => $site->superficie_ref_ha,
                'precision_saisie' => $site->precision_saisie,
                'date_designation' => $site->date_designation?->toDateString(),
                'date_modif_geo' => $site->date_modif_geo?->toDateString(),
                'url_inpn' => $site->url_inpn,
                'url' => route('natura.show', $site->code),
                'geojson' => '/geo/natura/'.$site->code.'.geojson',
                'docob' => $docobPresent ? route('natura.docob', $site->code) : null,
            ],
            'communes' => [
                'items' => $communes['items'],
                'pagination' => $this->blocPagination($communes),
            ],
            'habitats' => [
                'items' => $habitats['items'],
                'pagination' => $this->blocPagination($habitats),
            ],
            'especes' => [
                'items' => $especes['items'],
                'pagination' => $this->blocPagination($especes),
            ],
        ]);
    }

    /**
     * @return EloquentBuilder<NaturaSite>
     */
    private function requete(string $q, ?string $dept, ?string $type): EloquentBuilder
    {
        return NaturaSite::query()
            ->withCount('communes as nb_communes')
            ->when($dept !== null, fn (EloquentBuilder $query) => $query->whereHas('communes', fn (EloquentBuilder $c) => $c->where('dept', $dept)))
            ->when($q !== '', function (EloquentBuilder $query) use ($q) {
                $query->where(function (EloquentBuilder $w) use ($q) {
                    if (Recherche::estCodeInpn($q)) {
                        $w->where('code', strtoupper($q));
                    }
                    $w->orWhere('nom', 'like', '%'.$q.'%');
                });
            })
            ->when($type !== null, fn (EloquentBuilder $query) => $query->where('type', $type))
            ->orderByDesc('superficie_ha');
    }

    /**
     * @return array{code: string, type: string, nom: ?string, superficie_ha: ?float, superficie_ref_ha: ?float, nb_communes: int, date_designation: ?string, date_modif_geo: ?string, url_inpn: ?string, url: string, geojson: string}
     */
    private function ligne(NaturaSite $s): array
    {
        return [
            'code' => $s->code,
            'type' => strtoupper((string) $s->type),
            'nom' => $s->nom,
            'superficie_ha' => $s->superficie_ha,
            'superficie_ref_ha' => $s->superficie_ref_ha,
            'nb_communes' => (int) $s->nb_communes,
            'date_designation' => $s->date_designation?->toDateString(),
            'date_modif_geo' => $s->date_modif_geo?->toDateString(),
            'url_inpn' => $s->url_inpn,
            'url' => route('natura.show', $s->code),
            'geojson' => '/geo/natura/'.$s->code.'.geojson',
        ];
    }

    /**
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
