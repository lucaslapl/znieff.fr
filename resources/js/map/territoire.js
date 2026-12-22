/**
 * Correspondance « valeur du sélecteur de territoire » → codes
 * départements dont la carte doit charger les surcouches.
 *
 * Module pur (aucun accès navigateur) : importable en SSR et testable
 * avec node --test (tests/js/territoire.test.mjs).
 *
 * - '' → [] : vue France, aucune surcouche ;
 * - 'dept-XX' → ['XX'] (casse normalisée, 2a → 2A) si le département
 *   est présent dans le référentiel de la page, sinon [] ;
 * - 'region-XX' → les départements de la région présents en base ;
 * - toute autre valeur → [] : jamais de chargement sur une valeur
 *   inconnue (le serveur, lui, répond 404 sur ?territoire=invalide).
 *
 * La sélection d'un territoire depuis le sélecteur de /carte recharge
 * UNIQUEMENT la carte (fetch des GeoJSON statiques) sans navigation :
 * c'est la page qui appelle cette fonction puis met à jour la prop
 * `depts` de CarteInteractive.
 */

/**
 * @param {string} valeur valeur du <select> ('' | 'dept-XX' | 'region-XX')
 * @param {Object<string, {depts: string[]}>|null} regions régions présentes en base (prop `regions`)
 * @param {Object<string, string>|null} departements départements présents en base (prop `departements`)
 * @returns {string[]} codes départements à charger (nouveau tableau, jamais la prop elle-même)
 */
export function deptsDuTerritoire(valeur, regions, departements) {
    if (typeof valeur !== 'string' || valeur === '') {
        return [];
    }
    if (valeur.startsWith('dept-')) {
        const code = valeur.slice(5).toUpperCase();
        if (code === '' || !Object.prototype.hasOwnProperty.call(departements ?? {}, code)) {
            return [];
        }
        return [code];
    }
    if (valeur.startsWith('region-')) {
        const code = valeur.slice(7).toUpperCase();
        const region = regions?.[code];
        return region && Array.isArray(region.depts) ? [...region.depts] : [];
    }
    return [];
}
