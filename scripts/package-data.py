#!/usr/bin/env python3
"""Create a private, data-only migration bundle; never deploy it as a website ZIP."""
import os
from pathlib import Path
import json
import shutil
import subprocess
import tarfile
import tempfile

ROOT=Path(__file__).resolve().parents[1]
os.umask(0o077)
destination=ROOT/'.local/dist/habita-dados-locais.tar.gz'
destination.parent.mkdir(parents=True,exist_ok=True)
with tempfile.TemporaryDirectory(prefix='habita-transfer-') as name:
    bundle=Path(name)
    subprocess.run(['php','-d',f'mysqli.default_socket={ROOT}/.local/mysql.sock',str(ROOT/'scripts/transfer-data.php'),'export',str(bundle/'data.json')],check=True,cwd=ROOT)
    data=json.loads((bundle/'data.json').read_text())
    (bundle/'photos').mkdir()
    for filename in data['photos']:
        shutil.copyfile(ROOT/'app/images'/filename,bundle/'photos'/filename)
    shutil.copyfile(ROOT/'scripts/transfer-data.php',bundle/'transfer-data.php')
    with tarfile.open(destination,'w:gz') as archive:
        for path in sorted(bundle.rglob('*')):
            if path.is_file(): archive.add(path,arcname=str(path.relative_to(bundle)),recursive=False)
destination.chmod(0o600)
print(f'Pacote privado: {destination} ({destination.stat().st_size/1024/1024:.1f} MiB).')
