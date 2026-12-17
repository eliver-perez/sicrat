#!/usr/bin/env python3
"""Prepara polígonos GeoJSON de INEGI en WGS84. Requiere Shapely 2 como herramienta local."""
import argparse
import gzip
import hashlib
import json
from pathlib import Path
import re
import sys
from importlib import import_module

from shapely.geometry import mapping, shape


def prepare(path, source, tolerance):
    original = path.read_bytes()
    payload = json.loads(original)
    if payload.get("type") != "FeatureCollection":
        raise ValueError("El origen debe ser una colección GeoJSON oficial.")
    if not re.fullmatch(r"https://gaia\.inegi\.org\.mx/wscatgeo/v2/geo/(mgee|mgem)/\d{2,5}", source):
        raise ValueError("Se requiere una URL del servicio oficial de geometrías INEGI.")
    for feature in payload["features"]:
        props = feature["properties"]
        code = str(props["cvegeo"])
        state = str(props["cve_ent"])
        if not re.fullmatch(r"(0[1-9]|[12][0-9]|3[0-2])", state) or code not in [state, state + str(props.get("cve_mun", ""))]:
            raise ValueError(f"Clave geográfica inconsistente: {code}")
        geom = shape(feature["geometry"])
        if geom.is_empty or not geom.is_valid or geom.geom_type not in ("Polygon", "MultiPolygon"):
            raise ValueError(f"Polígono original inválido: {code}")
        west, south, east, north = geom.bounds
        if not (-180 <= west <= east <= 180 and -90 <= south <= north <= 90):
            raise ValueError(f"Coordenadas fuera de WGS84: {code}")
        optimized = geom.simplify(tolerance, preserve_topology=True)
        if not optimized.is_valid or optimized.is_empty or abs(optimized.area / geom.area - 1) > .01:
            optimized = geom
        yield {
            "code": code, "state": state, "name": props["nomgeo"], "source": source,
            "original": path.name + ".gz", "original_sha256": hashlib.sha256(original).hexdigest(),
            "public_population": {key: int(props[key]) for key in
                ("pob_total", "pob_femenina", "pob_masculina") if str(props.get(key, "")).isdigit()},
            "geometry": mapping(optimized),
        }


def main():
    if '--spec' in sys.argv:
        parser = argparse.ArgumentParser(description='Prepara un paquete territorial versionado a partir de fuentes oficiales.')
        parser.add_argument('--spec', type=Path, required=True)
        parser.add_argument('--output', type=Path, required=True)
        args = parser.parse_args()
        import_module('territorial-package').prepare_package(args.spec, args.output)
        return
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--version", required=True)
    parser.add_argument("--date", required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--input", action="append", required=True, nargs=2, metavar=("ARCHIVO", "URL"))
    args = parser.parse_args()
    features = []
    originals = []
    for filename, source in args.input:
        path = Path(filename)
        features.extend(prepare(path, source, 0.00045))
        originals.append(path)
    codes = [feature["code"] for feature in features]
    if len(set(codes)) != len(codes):
        raise ValueError("Hay claves oficiales repetidas.")
    args.output.mkdir(parents=True, exist_ok=True)
    for original in originals:
        (args.output / (original.name + ".gz")).write_bytes(gzip.compress(original.read_bytes(), mtime=0))
    bundle = {"version": args.version, "date": args.date, "features": sorted(features, key=lambda item: item["code"])}
    (args.output / "catalogo.json.gz").write_bytes(gzip.compress(json.dumps(bundle, ensure_ascii=False, separators=(",", ":")).encode(), mtime=0))


if __name__ == "__main__":
    main()
