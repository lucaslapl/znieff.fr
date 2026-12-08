<?php

namespace App\Support;

/**
 * Formatage français + chapeaux factuels des fiches.
 *
 * Tout est déterministe et construit sur les seuls attributs précalculés :
 * jamais de calcul spatial en ligne, jamais de rediffusion des données
 * naturalistes (renvoi INPN). Chapeau = anti « thin content » : résumé
 * factuel unique par fiche (maquette : encadré à filet vert).
 */
final class Chapeaux
{
    /** Nombre à la française : 6557.68 → « 6 557,68 » */
    public static function nombre(float|int|null $v, int $decimales = 2): string
    {
        if ($v === null) {
            return '—';
        }

        return number_format((float) $v, $decimales, ',', ' ');
    }

    /** Hectares : 6557.68 → « 6 557,68 ha », 728.5 → « 728,5 ha », 2710 → « 2 710 ha ». */
    public static function ha(?float $v, ?int $decimalesForcées = null): string
    {
        if ($v === null) {
            return '—';
        }
        $d = $decimalesForcées ?? (fmod((float) $v, 1.0) === 0.0 ? 0 : 2);
        $texte = self::nombre($v, $d);
        if ($d > 0) {
            // pas de zéro de queue : 728,50 → 728,5 — les superficies
            // officielles restent lisibles, les vraies décimales non.
            $texte = rtrim(rtrim($texte, '0'), ',');
        }

        return $texte.' ha';
    }

    /** Pourcentage : 49.54 → « 49,5 % » (1 décimale, jamais si entier). */
    public static function pct(?float $v): string
    {
        if ($v === null) {
            return '—';
        }

        return self::nombre((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1).' %';
    }

    /**
     * Date INPN lisible : 1982-01-01 → « 1er janvier 1982 ».
     */
    public static function date(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '—';
        }
        $jours = [1 => '1ᵉʳ'];
        $mois = [
            '', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
            'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
        ];
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
            return '—';
        }
        $jour = (int) $m[3];
        $prefixe = $jours[$jour] ?? (string) $jour;

        return $prefixe.' '.$mois[(int) $m[2]].' '.$m[1];
    }

    /**
     * Meta description (SEO) : chapeau borné à ~158 caractères, sans
     * couper un mot.
     */
    public static function meta(string $chapeau, int $max = 158): string
    {
        $chapeau = trim(strip_tags($chapeau));
        if (mb_strlen($chapeau) <= $max) {
            return $chapeau;
        }
        $coupe = mb_strcut($chapeau, 0, $max + 30);
        $dernier = mb_strrpos($coupe, ' ');
        if ($dernier === false || $dernier < 60) {
            $dernier = $max;
        }

        return rtrim(mb_substr($chapeau, 0, $dernier), " \t\n\r\0\x0B.,;:…").'…';
    }

    /**
     * Chapeau d'une fiche ZNIEFF — faits uniquement : inventaire, dates
     * INPN, superficie mesurée, communes, commune la plus couverte.
     *
     * @param  array{id: string, famille: string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, date_crea: ?string, date_modif_geo: ?string}  $z
     * @param  int  $nbCommunes  total du périmètre (pas seulement la page affichée)
     * @param  array{nom: string, part_commune: float}|null  $principale  commune la plus couverte du périmètre entier
     */
    public static function znieff(array $z, int $nbCommunes, ?array $principale): string
    {
        return implode(' ', self::znieffFaits($z, $nbCommunes, $principale));
    }

    /**
     * Faits du chapeau ZNIEFF, ordonnés pour une lecture en liste.
     *
     * @param  array{id: string, famille: string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, date_crea: ?string, date_modif_geo: ?string}  $z
     * @param  array{nom: string, part_commune: float}|null  $principale
     * @return list<string>
     */
    public static function znieffFaits(array $z, int $nbCommunes, ?array $principale): array
    {
        $type = $z['famille'] === 'z1' ? 'de type I' : 'de type II';
        $faits = ['ZNIEFF '.$type.' « '.$z['nom'].' » ('.$z['id'].'), recensée dans l\'inventaire national du patrimoine naturel'];
        if (! empty($z['date_crea'])) {
            $faits[0] .= ' depuis le '.self::date($z['date_crea']);
        }
        $faits[0] .= '.';
        if (! empty($z['date_modif_geo'])) {
            $faits[] = 'Dernière mise à jour géométrique INPN le '.self::date($z['date_modif_geo']).'.';
        }
        if ($z['superficie_ha'] !== null) {
            $fait = 'Superficie : '.self::ha($z['superficie_ha'])
                .' — aire géométrique du périmètre officiel saisi au 1/25 000 (écart de mesure ≈ ± 1 %)';
            if ($z['superficie_ref_ha'] !== null) {
                $fait .= ', superficie INPN de référence : '.self::ha($z['superficie_ref_ha']);
            }
            $faits[] = $fait.'.';
        }
        $n = $nbCommunes;
        if ($n === 0) {
            $faits[] = 'Le périmètre ne traverse aucune commune du référentiel communal.';
        } else {
            $fait = 'Le périmètre concerne '.$n.' commune'.($n > 1 ? 's' : '');
            if ($principale !== null && $principale['part_commune'] > 0) {
                $fait .= ', dont '.$principale['nom'].' couverte à '.self::pct($principale['part_commune']).' de son territoire';
            }
            $faits[] = $fait.'.';
        }
        $faits[] = 'Espèces déterminantes (hors espèces confidentielles) listées sur cette page ; descriptif complet (habitats, facteurs d\'évolution) sur la fiche INPN.';

        return $faits;
    }

    /**
     * Chapeau d'une fiche Natura 2000.
     *
     * @param  array{code: string, type: ?string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, date_designation: ?string, date_modif_geo: ?string}  $s
     * @param  int  $nbCommunes  total du périmètre (pas seulement la page affichée)
     * @param  array{nom: string, part_commune: float}|null  $principale  commune la plus couverte du périmètre entier
     */
    public static function natura(array $s, int $nbCommunes, ?array $principale, bool $docobPresent = false): string
    {
        return implode(' ', self::naturaFaits($s, $nbCommunes, $principale, $docobPresent));
    }

    /**
     * Faits du chapeau Natura 2000, ordonnés pour une lecture en liste.
     *
     * @param  array{code: string, type: ?string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, date_designation: ?string, date_modif_geo: ?string}  $s
     * @param  array{nom: string, part_commune: float}|null  $principale
     * @param  bool  $docobPresent  DOCOB disponible localement (lien « ci-dessous »)
     * @return list<string>
     */
    public static function naturaFaits(array $s, int $nbCommunes, ?array $principale, bool $docobPresent = false): array
    {
        $type = strtoupper((string) ($s['type'] ?? 'SIC'));
        $faits = ['Site Natura 2000 ('.$type.') « '.$s['nom'].' » ('.$s['code'].')'];
        if (! empty($s['date_designation'])) {
            $faits[0] .= ', désigné le '.self::date($s['date_designation']);
        }
        $faits[0] .= '.';
        if (! empty($s['date_modif_geo'])) {
            $faits[] = 'Dernière mise à jour géométrique INPN le '.self::date($s['date_modif_geo']).'.';
        }
        if ($s['superficie_ha'] !== null) {
            $faits[] = 'Superficie : '.self::ha($s['superficie_ha'])
                .' — aire géométrique du périmètre officiel (écart de mesure ≈ ± 1 %).';
        }
        $n = $nbCommunes;
        $fait = 'Le site concerne '.$n.' commune'.($n > 1 ? 's' : '');
        if ($principale !== null && $principale['part_commune'] > 0) {
            $fait .= ', dont '.$principale['nom'].' pour '.self::pct($principale['part_commune']).' de son territoire';
        } else {
            $fait .= ', selon le croisement précalculé du portail';
        }
        $faits[] = $fait.'.';
        $faits[] = $docobPresent
            ? 'Habitats et espèces d\'intérêt communautaire du formulaire standard listés sur cette page ; document d\'objectifs (DOCOB) téléchargeable ci-dessous.'
            : 'Habitats et espèces d\'intérêt communautaire du formulaire standard listés sur cette page ; document d\'objectifs (DOCOB) consultable sur la fiche INPN.';

        return $faits;
    }

    /**
     * Chapeau d'une fiche d'aire protégée.
     *
     * @param  array{id: string, type_nom: ?string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, acte: ?string, gestionnaire: ?string, date_crea_sign: ?string, date_modif_geo: ?string}  $a
     * @param  int  $nbCommunes  total du périmètre (pas seulement la page affichée)
     * @param  array{nom: string, part_commune: float}|null  $principale  commune la plus couverte du périmètre entier
     */
    public static function aire(array $a, int $nbCommunes, ?array $principale): string
    {
        return implode(' ', self::aireFaits($a, $nbCommunes, $principale));
    }

    /**
     * Faits du chapeau d'aire protégée, ordonnés pour une lecture en liste.
     *
     * @param  array{id: string, type_nom: ?string, nom: string, superficie_ha: ?float, superficie_ref_ha: ?float, acte: ?string, gestionnaire: ?string, date_crea_sign: ?string, date_modif_geo: ?string}  $a
     * @param  array{nom: string, part_commune: float}|null  $principale
     * @return list<string>
     */
    public static function aireFaits(array $a, int $nbCommunes, ?array $principale): array
    {
        $faits = ['Aire protégée'.($a['type_nom'] !== null && $a['type_nom'] !== '' ? ' — '.$a['type_nom'] : '')
            .' « '.$a['nom'].' » ('.$a['id'].')'];
        if (! empty($a['date_crea_sign'])) {
            $faits[0] .= ', créée ou signée le '.self::date($a['date_crea_sign']);
        }
        $faits[0] .= '.';
        if (! empty($a['date_modif_geo'])) {
            $faits[] = 'Dernière mise à jour géométrique INPN le '.self::date($a['date_modif_geo']).'.';
        }
        if (! empty($a['acte'])) {
            $faits[] = 'Acte de classement : '.$a['acte'].'.';
        }
        if (! empty($a['gestionnaire'])) {
            $faits[] = 'Gestionnaire : '.$a['gestionnaire'].'.';
        }
        if ($a['superficie_ha'] !== null) {
            $faits[] = 'Périmètre de '.self::ha($a['superficie_ha'])
                .' — géométrie fine précalculée à ~5 m à l\'import (écart de mesure ≈ ± 1 %).';
        }
        $n = $nbCommunes;
        $fait = 'L\'aire concerne '.$n.' commune'.($n > 1 ? 's' : '').' du référentiel communal';
        if ($principale !== null && $principale['part_commune'] > 0) {
            $fait .= ', dont '.$principale['nom'].' couverte à '.self::pct($principale['part_commune']).' de son territoire';
        }
        $faits[] = $fait.'.';
        $faits[] = 'Les habitats d\'intérêt communautaire, sites Natura 2000 et zonages ZNIEFF recoupant l\'aire sont recensés ci-dessous (croisements précalculés à l\'import) ; les enjeux propres à l\'aire figurent sur la fiche INPN.';

        return $faits;
    }
}
