import test from 'node:test';
import assert from 'node:assert/strict';

import {
    FAMSTYLE,
    FAMLABEL,
    PLAN_IGN_URL,
    basemaps,
    communePopup,
    deptSurcouches,
    echapHtml,
    ficheHref,
    styleCommune,
    styleOf,
    zonePopup,
} from '../../resources/js/map/constants.js';

test('plan IGN v2 : WMTS libres de la Géoplateforme, sans clé', () => {
    assert.match(PLAN_IGN_URL, /^https:\/\/data\.geopf\.fr\/wmts\?/);
    assert.match(PLAN_IGN_URL, /Layer=GEOGRAPHICALGRIDSYSTEMS\.PLANIGNV2/);
    assert.match(PLAN_IGN_URL, /TILEMATRIXSET=PM/);
    assert.match(PLAN_IGN_URL, /TILEMATRIX=\{z\}&TILEROW=\{y\}&TILECOL=\{x\}/);
    assert.ok(!PLAN_IGN_URL.includes('key'), 'jamais de clé dans l’URL');
});

test('palette herbier conforme à la maquette', () => {
    assert.deepEqual(FAMSTYLE.z1, ['#c9963e', '#8a6415']);
    assert.deepEqual(FAMSTYLE.z2, ['#3d6b4a', '#24422e']);
    assert.deepEqual(FAMSTYLE.nat, ['#3a7ca5', '#234e6b']);
    assert.deepEqual(FAMSTYLE.ap, ['#7b4fa0', '#4a2d63']);
    assert.equal(FAMLABEL.z1, 'ZNIEFF I');
    assert.equal(FAMLABEL.nat, 'Natura 2000');
});

test('style Leaflet par famille', () => {
    assert.equal(styleOf('z2').color, '#24422e');
    assert.equal(styleOf('z2').fillColor, '#3d6b4a');
    assert.equal(styleOf('z1').weight, 1.6);
    assert.equal(styleCommune().color, '#41704f');
});

test('popup zone : libellé de famille + lien vers la fiche du portail', () => {
    const html = zonePopup({ famille: 'z2', id: '230009093', nom: 'Forêt de Louviers' });
    assert.ok(html.includes('<b>Forêt de Louviers</b>'));
    assert.ok(html.includes('ZNIEFF II 230009093'));
    assert.ok(html.includes('href="/znieff/230009093"'));
});

test('popup commune : lien vers la fiche de la commune', () => {
    const html = communePopup({ nom: 'Acquigny', slug: 'acquigny' });
    assert.ok(html.includes('<b>Acquigny</b>'));
    assert.ok(html.includes('href="/commune/acquigny"'));
});

test('popup zone : nom vide → pas de gras vide (bug INPG, nom absent du GeoJSON avant correctif export)', () => {
    const html = zonePopup({ famille: 'inpg', id: 'NAQ0004', nom: '' });
    assert.ok(!html.includes('<b>'), 'aucun <b> vide');
    assert.ok(html.includes('Site géologique (INPG) NAQ0004'));
    assert.ok(html.includes('href="/geologie/NAQ0004"'));
});

test('popup zone : le nom est échappé — HTML brut interdit dans bindPopup', () => {
    const html = zonePopup({ famille: 'z1', id: '230030467', nom: 'Étang <script>alert(1)</script> & "cotes"' });
    assert.ok(!html.includes('<script>'), 'jamais de balise injectée depuis une donnée');
    assert.ok(html.includes('&lt;script&gt;'));
    assert.ok(html.includes('&amp;'));
    assert.ok(html.includes('&quot;cotes&quot;'));
});

test('popup commune : nom échappé, nom vide masqué', () => {
    assert.ok(!communePopup({ nom: '', slug: 'acquigny' }).includes('<b>'));
    assert.ok(communePopup({ nom: '<i>Acquigny</i>', slug: 'acquigny' }).includes('&lt;i&gt;Acquigny&lt;/i&gt;'));
});

test('echapHtml : caractères dangereux et valeurs nulles', () => {
    assert.equal(echapHtml('<a href="x">&\'</a>'), '&lt;a href=&quot;x&quot;&gt;&amp;&#39;&lt;/a&gt;');
    assert.equal(echapHtml(null), '');
    assert.equal(echapHtml(undefined), '');
    assert.equal(echapHtml('Forêt de Louviers'), 'Forêt de Louviers');
});

test('ficheHref : route par famille', () => {
    assert.equal(ficheHref('z1', '230030467'), '/znieff/230030467');
    assert.equal(ficheHref('nat', 'FR2300128'), '/natura/FR2300128');
    assert.equal(ficheHref('ap', 'FR3800583'), '/ap/FR3800583');
    assert.equal(ficheHref('inpg', 'NAQ0004'), '/geologie/NAQ0004');
});

test('surcouches d’un département : 6 couches, fichiers précalculés', () => {
    const c = deptSurcouches('27');
    assert.equal(c.length, 6);
    assert.deepEqual(
        c.map(x => x.url),
        [
            '/geo/dept-27/communes.geojson',
            '/geo/dept-27/znieff-z2.geojson',
            '/geo/dept-27/znieff-z1.geojson',
            '/geo/dept-27/natura.geojson',
            '/geo/dept-27/ap.geojson',
            '/geo/dept-27/inpg.geojson',
        ],
    );
    assert.equal(c.find(x => x.famille === 'commune').label, 'Contours communaux');
    assert.equal(c.find(x => x.famille === 'nat').label, 'Natura 2000');
    assert.equal(c.find(x => x.famille === 'inpg').label, 'Site géologique (INPG)');
});

test('basemaps : OSM et Plan IGN', () => {
    const fonds = basemaps();
    assert.ok(fonds.OpenStreetMap.url.includes('openstreetmap.org'));
    assert.ok(fonds['Plan IGN (Géoportail)'].url.includes('PLANIGNV2'));
    assert.ok(fonds['Plan IGN (Géoportail)'].options.attribution.includes('Géoplateforme'));
});
