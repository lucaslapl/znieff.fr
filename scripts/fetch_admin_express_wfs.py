#!/usr/bin/env python3
"""Télécharge le COG-CARTO communal officiel IGN en GeoJSON WFS 2.0.

Le service GeoPF limite les réponses à 5 000 features : le script suit la
pagination, vérifie le total et l'unicité des codes INSEE, puis publie le
fichier par renommage atomique. Aucun fichier existant n'est écrasé sans
--force. Dépendances : Python 3, bibliothèque standard uniquement.
"""

import argparse
import http.client
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

WFS_URL = "https://data.geopf.fr/wfs/ows"
TYPE_NAME = "ADMINEXPRESS-COG-CARTO.LATEST:commune"


def fetch_page(start: int, count: int, timeout: int) -> dict:
    params = {
        "SERVICE": "WFS",
        "VERSION": "2.0.0",
        "REQUEST": "GetFeature",
        "TYPENAMES": TYPE_NAME,
        "COUNT": count,
        "STARTINDEX": start,
        "OUTPUTFORMAT": "application/json",
    }
    request = urllib.request.Request(
        WFS_URL + "?" + urllib.parse.urlencode(params),
        headers={"User-Agent": "znieff.fr-AdminExpress-Import/1.0"},
    )
    for attempt in range(3):
        try:
            with urllib.request.urlopen(request, timeout=timeout) as response:
                return json.load(response)
        except (urllib.error.URLError, TimeoutError, http.client.HTTPException, ValueError) as error:
            if attempt == 2:
                raise RuntimeError(f"Échec WFS à l'index {start} après 3 essais : {error}") from error
            time.sleep(2 ** attempt)
    raise RuntimeError(f"Échec WFS à l'index {start}")


def download(total_expected: int, page_size: int, timeout: int, verbose: bool) -> tuple[list[dict], dict | None]:
    features: list[dict] = []
    crs = None
    total = total_expected if total_expected > 0 else None
    while total is None or len(features) < total:
        page = fetch_page(len(features), page_size, timeout)
        matched = int(page.get("numberMatched", -1))
        if matched <= 0:
            raise RuntimeError(f"numberMatched invalide à l'index {len(features)} : {matched}")
        if total is None:
            total = matched
        elif total != matched:
            raise RuntimeError(f"Le total WFS change pendant le téléchargement : {total} puis {matched}")
        rows = page.get("features", [])
        if not rows:
            raise RuntimeError(f"Page vide à l'index {len(features)} alors que {total} communes sont annoncées")
        if len(rows) != int(page.get("numberReturned", -1)):
            raise RuntimeError(f"numberReturned incohérent à l'index {len(features)}")
        features.extend(rows)
        crs = crs or page.get("crs")
        if verbose:
            print(f"{len(features)}/{total} communes", file=sys.stderr)
    if total is None or len(features) != total:
        raise RuntimeError(f"Téléchargement incomplet : {len(features)} features pour {total} annoncées")
    return features, crs


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", required=True, help="GeoJSON national à créer")
    parser.add_argument("--page-size", type=int, default=5000)
    parser.add_argument("--timeout", type=int, default=120, help="Timeout HTTP par page, en secondes")
    parser.add_argument("--force", action="store_true", help="Remplace la cible après validation complète")
    parser.add_argument("--quiet", action="store_true")
    args = parser.parse_args()
    if args.page_size < 1 or args.page_size > 5000:
        parser.error("--page-size doit être entre 1 et 5000 (limite GeoPF)")

    output = os.path.abspath(args.output)
    temporary = output + ".tmp"
    if os.path.exists(temporary):
        raise RuntimeError(f"Fichier temporaire déjà présent : {temporary}")
    if os.path.exists(output) and not args.force:
        raise RuntimeError(f"Cible déjà existante : {output} (utiliser --force pour la remplacer)")

    features, crs = download(0, args.page_size, args.timeout, not args.quiet)
    codes = [str(feature.get("properties", {}).get("code_insee", "")) for feature in features]
    if "" in codes or len(set(codes)) != len(codes):
        raise RuntimeError("Codes INSEE vides ou dupliqués dans la réponse WFS")

    result = {
        "type": "FeatureCollection",
        "features": features,
        "crs": crs,
        "numberMatched": len(features),
        "numberReturned": len(features),
        "source": f"IGN GeoPF WFS {TYPE_NAME}",
    }
    os.makedirs(os.path.dirname(output), exist_ok=True)
    try:
        with open(temporary, "w", encoding="utf-8") as handle:
            json.dump(result, handle, ensure_ascii=False, separators=(",", ":"))
        os.replace(temporary, output)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)
    if not args.quiet:
        print(f"{output} : {len(features)} communes, {os.path.getsize(output)} octets")
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except (OSError, RuntimeError, ValueError) as error:
        print(f"Erreur : {error}", file=sys.stderr)
        raise SystemExit(1)
