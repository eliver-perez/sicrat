"""Preparación local de paquetes versión 2 para prepare-geometries.py."""
import csv
import gzip
import hashlib
import json
import math
from pathlib import Path, PurePosixPath
import shutil
import tempfile
from urllib.parse import urlparse
from zipfile import ZipFile

from shapely import coverage_is_valid, coverage_simplify, get_num_coordinates, make_valid
from shapely.geometry import MultiPolygon, mapping, shape
from shapely.ops import transform

LAYERS = {
    'INEGI': {'estado', 'municipio', 'localidad'},
    'INE': {'estado', 'municipio_electoral', 'distrito_local', 'distrito_federal', 'seccion'},
}


def documents(path, options):
    if path.suffix.lower() in {'.json', '.geojson'}:
        data = json.loads(path.read_bytes())
        if data.get('type') == 'FeatureCollection':
            return 'EPSG:4326', ((f['properties'], f.get('geometry')) for f in data['features'])
        return None, ((row, None) for row in data[options.get('collection', 'datos')])
    if path.suffix.lower() == '.xlsx':
        from openpyxl import load_workbook

        def rows():
            book = load_workbook(path, read_only=True, data_only=True)
            try:
                sheet = book[options['sheet']]
                stream = sheet.iter_rows(min_row=options.get('header', 1), values_only=True)
                header = [str(value).strip() if value is not None else '' for value in next(stream)]
                for values in stream:
                    if any(value is not None for value in values):
                        yield dict(zip(header, values)), None
            finally:
                book.close()
        return None, rows()
    if path.suffix.lower() == '.csv':
        def records():
            with path.open(encoding=options.get('encoding', 'utf-8-sig'), newline='') as source:
                for row in csv.DictReader(source, delimiter=options.get('delimiter', ',')):
                    yield row, None
        return None, records()
    if path.suffix.lower() not in {'.zip', '.shp'}:
        raise ValueError(f'Formato no admitido: {path.name}')
    import shapefile

    if path.suffix.lower() == '.shp':
        raise ValueError('Empaqueta el Shapefile con sus archivos DBF, SHX, PRJ y CPG en un ZIP original.')
    if options.get('archive_member'):
        import py7zr
        from io import BytesIO
        with ZipFile(path) as outer, tempfile.TemporaryDirectory() as folder:
            with py7zr.SevenZipFile(BytesIO(outer.read(options['archive_member']))) as nested:
                names = nested.getnames()
                if any(PurePosixPath(n).is_absolute() or '..' in PurePosixPath(n).parts for n in names):
                    raise ValueError('Ruta inválida en el original 7z.')
                nested.extractall(folder)
            converted = Path(folder)/'original.zip'
            with ZipFile(converted, 'w') as target:
                for file in Path(folder).rglob('*'):
                    if file.is_file() and file != converted:
                        target.write(file, file.relative_to(folder))
            return documents(converted, {k:v for k,v in options.items() if k != 'archive_member'})
    if options.get('member', '').lower().endswith('.xlsx'):
        from openpyxl import load_workbook
        from io import BytesIO
        with ZipFile(path) as archive:
            book = load_workbook(BytesIO(archive.read(options['member'])), read_only=True, data_only=True)
        sheet = book[options.get('sheet', book.sheetnames[0])]
        stream = sheet.iter_rows(min_row=options.get('header', 1), values_only=True)
        header = [str(v).strip() if v is not None else '' for v in next(stream)]
        def records():
            try:
                for values in stream:
                    if any(v is not None for v in values):
                        yield dict(zip(header, values)), None
            finally:
                book.close()
        return None, records()
    member = PurePosixPath(options['member'])
    with ZipFile(path) as archive:
        if member.suffix.lower() == '.csv':
            lines = archive.read(str(member)).decode(options.get('encoding', 'utf-8-sig')).splitlines()
            records = csv.DictReader(lines[options.get('skip', 0):], delimiter=options.get('delimiter', ','))
            return None, ((row, None) for row in records)
        entries = {name.lower():name for name in archive.namelist()}
        def read(extension):
            return archive.read(entries[str(member.with_suffix(extension)).lower()])
        from io import BytesIO
        if member.suffix.lower() == '.dbf':
            reader = shapefile.Reader(dbf=BytesIO(read('.dbf')), encoding=options.get('encoding', 'utf-8'))
            return None, ((record.as_dict(), None) for record in reader.iterRecords())
        crs = read('.prj').decode('utf-8-sig')
        shp = BytesIO(read('.shp'))
        dbf = BytesIO(read('.dbf'))
        try:
            encoding = read('.cpg').decode().strip()
        except KeyError:
            encoding = 'utf-8'
    encoding = {'1252': 'cp1252', '65001': 'utf-8', '88591':'latin1', 'ISO 88591':'latin1'}.get(encoding, encoding)
    reader = shapefile.Reader(shp=shp, dbf=dbf, encoding=options.get('encoding', encoding))
    return crs, ((item.record.as_dict(), item.shape.__geo_interface__ if item.shape.shapeType else None)
                 for item in reader.iterShapeRecords())


def code(row, key, width=None):
    result = ''.join(str(row[field]).strip().zfill(size) for field, size in key) if isinstance(key, list) else str(row[key]).strip()
    return result.zfill(width) if width else result


def valid_geometry(geometry, label, allow_repair, repairs):
    if geometry.is_empty or geometry.geom_type not in {'Polygon', 'MultiPolygon', 'Point'}:
        raise ValueError(f'{label}: tipo no permitido o geometría vacía.')
    if geometry.is_valid:
        return geometry
    if not allow_repair:
        raise ValueError(f'{label}: geometría original inválida. Requiere revisión para autorizar una reparación.')
    fixed = make_valid(geometry)
    polygons = [piece for piece in getattr(fixed, 'geoms', [fixed]) if piece.geom_type == 'Polygon']
    fixed = MultiPolygon(polygons)
    if fixed.is_empty or not fixed.is_valid or abs(fixed.area - geometry.area) > max(fixed.area, geometry.area) * .005:
        raise ValueError(f'{label}: la reparación excede el cambio de área permitido.')
    repairs.append(label)
    return fixed


def optimize(items, tolerance):
    polygons = [item for item in items.values() if item['exact'].geom_type != 'Point']
    if not polygons or not tolerance:
        return 'original'
    exact = [item['exact'] for item in polygons]
    # Las capas con uniones defectuosas conservan su geometría. No se simplifican territorios por separado.
    if not coverage_is_valid(exact):
        return 'original: la fuente no forma una cobertura apta para simplificación conjunta'
    candidates = coverage_simplify(exact, tolerance)
    if not coverage_is_valid(candidates):
        return 'original: la simplificación no conserva la cobertura'
    def topology(geometry):
        return sorted(len(poly.interiors) for poly in getattr(geometry, 'geoms', [geometry]))
    for old, candidate in zip(exact, candidates):
        if (candidate.is_empty or not candidate.is_valid or topology(old) != topology(candidate)
                or old.hausdorff_distance(candidate) > 2*tolerance or abs(candidate.area/old.area-1) > .015):
            return 'original: la simplificación supera los límites de topología o área'
    for item, candidate in zip(polygons, candidates):
        item['geometry'] = candidate
    return 'simplificación conjunta de cobertura'


def prepare_package(spec, output):
    manifest = json.loads(spec.read_bytes())
    source, state = manifest['source'], manifest['state']
    if not isinstance(state, str) or len(state) != 2 or not state.isascii() or not state.isdigit() or not 1 <= int(state) <= 32:
        raise ValueError('Clave de entidad inválida.')
    if set(manifest['layers']) - LAYERS[source] or 'estado' not in manifest['layers']:
        raise ValueError('Capas incompatibles con la fuente o sin límite estatal.')
    assets = {}
    for name, url in manifest['originals'].items():
        domain = urlparse(url).hostname or ''
        domains = ('inegi.org.mx',) if source == 'INEGI' else ('ine.mx','ieepcnl.mx','ietam.org.mx')
        if Path(name).name != name or not any(domain == official or domain.endswith('.'+official) for official in domains) or not url.startswith('https://'):
            raise ValueError(f'Origen oficial inválido: {name}')
        path = spec.parent/name
        with path.open('rb') as original:
            fingerprint = hashlib.file_digest(original, 'sha256').hexdigest() if hasattr(hashlib, 'file_digest') else hashlib.sha256(original.read()).hexdigest()
        assets[name] = {'url':url, 'file':name if path.suffix == '.zip' else name+'.gz', 'original_sha256':fingerprint}

    all_layers, repairs, reports = {}, [], {}
    for layer, definition in manifest['layers'].items():
        items, systems = {}, set()
        for entry in definition['inputs']:
            asset = entry['file']
            if asset not in assets:
                raise ValueError(f'Archivo sin procedencia: {asset}')
            crs, records = documents(spec.parent/asset, entry)
            crs = entry.get('crs', crs)
            if not crs:
                raise ValueError(f'Falta sistema de coordenadas: {asset}')
            if crs != 'EPSG:4326':
                from pyproj import Transformer
                convert = Transformer.from_crs(crs, 'EPSG:4326', always_xy=True).transform
            systems.add(crs)
            for row, raw in records:
                if entry.get('state_field') and code(row, entry['state_field'], 2) != state:
                    if entry.get('national'):
                        continue
                    raise ValueError(f'Registro de otra entidad en {asset}')
                key = code(row, entry['key'], entry.get('width'))
                if source == 'INEGI' and not key.startswith(state):
                    raise ValueError(f'Clave fuera de entidad: {key}')
                if raw is None:
                    raise ValueError(f'Geometría vacía: {layer}/{key}')
                geometry = shape(raw)
                if crs != 'EPSG:4326':
                    geometry = transform(convert, geometry)
                geometry = valid_geometry(geometry, f'{layer}/{key}', entry.get('allow_repair', False), repairs)
                if geometry.has_z or geometry.geom_type == 'Point' and layer != 'localidad':
                    raise ValueError(f'Tipo incompatible: {layer}/{key}')
                if any(not math.isfinite(value) for value in geometry.bounds) or not (-180 <= geometry.bounds[0] <= geometry.bounds[2] <= 180 and -90 <= geometry.bounds[1] <= geometry.bounds[3] <= 90):
                    raise ValueError(f'Coordenadas fuera de WGS84: {layer}/{key}')
                if key in items:
                    if entry.get('point_fallback') and geometry.geom_type == 'Point' and items[key]['exact'].geom_type != 'Point':
                        continue
                    raise ValueError(f'Clave repetida: {layer}/{key}')
                name = str(row[entry['name']]).strip() if entry.get('name') else ''
                vector_links = {target:code(row, fields) for target,fields in entry.get('relations',{}).items()}
                items[key] = {'code':key,'name':name,'asset':asset,'exact':geometry,'geometry':geometry,'vector_links':vector_links}
        expected, official = set(), {}
        for entry in definition['catalogs']:
            if entry['file'] not in assets:
                raise ValueError('Catálogo sin procedencia oficial.')
            _, records = documents(spec.parent/entry['file'], entry)
            for record, _ in records:
                if entry.get('state_field') and code(record, entry['state_field'], 2) != state:
                    continue
                key = code(record, entry['key'], entry.get('width'))
                if key in expected and not entry.get('distinct'):
                    raise ValueError(f'Clave repetida en catálogo: {layer}/{key}')
                expected.add(key)
                official[key] = (record, entry)
        if not expected or expected != set(items):
            raise ValueError(f'{layer}: faltantes {sorted(expected-set(items))[:12]}; adicionales {sorted(set(items)-expected)[:12]}.')
        for key, item in items.items():
            record, entry = official[key]
            if entry.get('name'):
                item['name'] = str(record[entry['name']]).strip()
        all_layers[layer] = (items, official)
        reports[layer] = {'expected':len(expected),'count':len(items),'original_crs':sorted(systems),
                          'catalogs':sorted({entry['file'] for entry in definition['catalogs']})}

    boundary = all_layers['estado'][0][state]['exact']
    relations, exceptions = [], []
    official_exceptions = {}
    for layer, entry in manifest.get('boundary_exceptions', {}).items():
        if entry['file'] not in assets:
            raise ValueError('Excepción fronteriza sin procedencia oficial.')
        _, records = documents(spec.parent/entry['file'], entry)
        official_exceptions[layer] = {code(record,entry['key']):entry['member'] for record,_ in records}
    for layer, (items, official) in all_layers.items():
        for key, item in items.items():
            if layer != 'estado':
                exact = item['exact']
                if not boundary.covers(exact):
                    remainder = exact.difference(boundary.buffer(.00015))
                    if not remainder.is_empty and (not exact.area or remainder.area/exact.area > .002):
                        evidence = official_exceptions.get(layer, {}).get(key)
                        if evidence is None or not exact.intersects(boundary) or not exact.area:
                            raise ValueError(f'Territorio fuera de entidad: {layer}/{key}')
                        exceptions.append({'type':layer,'code':key,'fraction_outside':round(remainder.area/exact.area,5),'catalog':evidence})
                record, entry = official[key]
                relations.append([layer,key,'pertenece','estado',state,assets[entry['file']]['url'],True])
                catalog_links = {parent:code(record,fields) for parent,fields in entry.get('relations',{}).items()}
                for parent,target in (item['vector_links'] | catalog_links).items():
                    if item['vector_links'].get(parent,target) != catalog_links.get(parent,target):
                        raise ValueError(f'Relación distinta entre catálogo y vector: {layer}/{key}/{parent}')
                    verified = parent in all_layers and target in all_layers[parent][0]
                    link_source = entry['file'] if parent in catalog_links else item['asset']
                    relations.append([layer,key,'pertenece',parent,target,assets[link_source]['url'],verified])
        report = reports[layer]
        report['optimization'] = optimize(items, manifest['layers'][layer].get('tolerance', .00012))
        report['vertices'] = sum(int(get_num_coordinates(item['exact'])) for item in items.values())
        report['view_vertices'] = sum(int(get_num_coordinates(item['geometry'])) for item in items.values())
        report['points'] = sum(item['exact'].geom_type == 'Point' for item in items.values())

    output.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(dir=output.parent) as temporary:
        prepared = Path(temporary)/'package'
        prepared.mkdir()
        for name, entry in assets.items():
            source_path, target = spec.parent/name, prepared/entry['file']
            if name == entry['file']:
                shutil.copyfile(source_path,target)
            else:
                with source_path.open('rb') as raw, target.open('wb') as file, gzip.GzipFile(fileobj=file, mode='wb', mtime=0, filename='') as archived:
                    shutil.copyfileobj(raw, archived)
            entry['sha256'] = hashlib.sha256(target.read_bytes()).hexdigest()
            entry['bytes'] = target.stat().st_size
        for layer, (items, _) in all_layers.items():
            with (prepared/(layer+'.ndjson.gz')).open('wb') as file, gzip.GzipFile(fileobj=file, mode='wb', mtime=0, filename='') as archived:
                for key, item in sorted(items.items()):
                    payload = {key: item[key] for key in ('code','name','asset')} | {'exact':mapping(item['exact']),'geometry':mapping(item['geometry'])}
                    archived.write((json.dumps(payload, ensure_ascii=False, separators=(',',':'), allow_nan=False)+'\n').encode())
        (prepared/'relations.json.gz').write_bytes(gzip.compress(json.dumps(relations, ensure_ascii=False, separators=(',',':')).encode(),mtime=0))
        manifest['format'] = 2
        manifest['entity_name'] = all_layers['estado'][0][state]['name']
        manifest['originals'], manifest['layers'] = assets, reports
        manifest['validation'] = {'status':'verified','repairs':repairs,'boundary_exceptions':exceptions,'relations':len(relations),
                                  'pending':sum(not row[-1] for row in relations)}
        manifest['files'] = {path.name:hashlib.sha256(path.read_bytes()).hexdigest() for path in sorted(prepared.iterdir())}
        (prepared/'manifest.json').write_text(json.dumps(manifest, ensure_ascii=False, indent=2)+'\n')
        prepared.rename(output)
