"""Descarga los originales oficiales de una especificación territorial revisada."""
import argparse
import hashlib
import json
from pathlib import Path
from urllib.parse import urlparse
from urllib.request import urlopen

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('spec', type=Path)
parser.add_argument('output', type=Path)
args = parser.parse_args()
spec = json.loads(args.spec.read_bytes())
args.output.mkdir(parents=True, exist_ok=False)
for name, url in spec['originals'].items():
    domain = urlparse(url).hostname or ''
    if Path(name).name != name or not url.startswith('https://') or not (domain == 'ine.mx' or domain.endswith('.ine.mx')):
        raise ValueError('Fuente o nombre inválido')
    with urlopen(url, timeout=120) as response:
        content = response.read(100 * 1024 * 1024 + 1)
    if len(content) > 100 * 1024 * 1024:
        raise ValueError('El original supera 100 MB')
    expected = spec['download_sha256'][name]
    if hashlib.sha256(content).hexdigest() != expected:
        raise ValueError(f'{name}: cambió el original publicado. Revisar la edición antes de preparar el paquete.')
    (args.output/name).write_bytes(content)
(args.output/'spec.json').write_text(json.dumps(spec, ensure_ascii=False, indent=2)+'\n')
print(args.output/'spec.json')
