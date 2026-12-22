import test from 'node:test';
import assert from 'node:assert/strict';

import { deptsDuTerritoire } from '../../resources/js/map/territoire.js';

// Référentiel minimal « présent en base » (props departements / regions
// de la page /carte) : l'Eure et la Seine-Maritime en Normandie, la
// Corse-du-Sud, la Guadeloupe.
const departements = {
    27: 'Eure',
    76: 'Seine-Maritime',
    '2A': 'Corse-du-Sud',
    971: 'Guadeloupe',
};
const regions = {
    28: { code: '28', nom: 'Normandie', depts: ['27', '76'] },
    '01': { code: '01', nom: 'Guadeloupe', depts: ['971'] },
};

test('sélecteur vide → vue France, aucune surcouche', () => {
    assert.deepEqual(deptsDuTerritoire('', regions, departements), []);
});

test('valeurs non textuelles ou absentes → aucune surcouche', () => {
    assert.deepEqual(deptsDuTerritoire(null, regions, departements), []);
    assert.deepEqual(deptsDuTerritoire(undefined, regions, departements), []);
    assert.deepEqual(deptsDuTerritoire(42, regions, departements), []);
    assert.deepEqual(deptsDuTerritoire(['dept-27'], regions, departements), []);
});

test('dept-XX → le seul département, casse normalisée', () => {
    assert.deepEqual(deptsDuTerritoire('dept-27', regions, departements), ['27']);
    assert.deepEqual(deptsDuTerritoire('dept-2a', regions, departements), ['2A']);
    assert.deepEqual(deptsDuTerritoire('dept-971', regions, departements), ['971']);
});

test('département absent du référentiel → rien (jamais de fetch sauvage)', () => {
    assert.deepEqual(deptsDuTerritoire('dept-99', regions, departements), []);
    assert.deepEqual(deptsDuTerritoire('dept-', regions, departements), []);
});

test('region-XX → tous les départements de la région présents en base', () => {
    assert.deepEqual(deptsDuTerritoire('region-28', regions, departements), ['27', '76']);
    assert.deepEqual(deptsDuTerritoire('region-01', regions, departements), ['971']);
});

test('région inconnue → rien', () => {
    assert.deepEqual(deptsDuTerritoire('region-99', regions, departements), []);
});

test('valeur inconnue → rien', () => {
    assert.deepEqual(deptsDuTerritoire('bogus', regions, departements), []);
    assert.deepEqual(deptsDuTerritoire('dept', regions, departements), []);
});

test('le tableau rendu est une copie : la prop regions n est jamais mutée', () => {
    const resultat = deptsDuTerritoire('region-28', regions, departements);
    assert.notStrictEqual(resultat, regions['28'].depts);
    resultat.push('99');
    assert.deepEqual(regions['28'].depts, ['27', '76']);
});

test('référentiels absents → rien, sans erreur', () => {
    assert.deepEqual(deptsDuTerritoire('dept-27', null, null), []);
    assert.deepEqual(deptsDuTerritoire('region-28', null, departements), []);
});
