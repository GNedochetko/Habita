#!/usr/bin/env python3
"""Build an allowlisted ZIP for Azure ZIP deployment, excluding local state and secrets."""
import argparse
from pathlib import Path
import zipfile

ROOT=Path(__file__).resolve().parents[1]

def build(destination):
    paths=[ROOT/'LICENSE']
    for folder in ['app','scripts','deploy/azure']:
        for path in sorted((ROOT/folder).rglob('*')):
            relative=path.relative_to(ROOT)
            if path.is_symlink() or not path.is_file(): continue
            if any(relative.is_relative_to(prefix) for prefix in map(Path,['app/images','app/rand','app/plugins','app/admin/backups'])): continue
            if any(part in {'__pycache__','.git','.local'} for part in relative.parts): continue
            if path.name in {'config.php','incConfig.php','setup.md5'} or path.name.endswith('.bak.php') or path.suffix.lower() in {'.bak','.cache','.log','.sql','.zip','.pyc','.env','.pem','.key','.cnf'}: continue
            if folder=='scripts' and path.name not in {'bootstrap.php','install.php','prepare.php','cloud-prepare.php','seed-sample.php','migrate-listings.php','retire-demo.php'}: continue
            if folder=='deploy/azure' and path.name not in {'nginx.conf','startup.sh','.user.ini'}: continue
            paths.append(path)
    destination=Path(destination).resolve()
    destination.parent.mkdir(parents=True,exist_ok=True)
    with zipfile.ZipFile(destination,'w',zipfile.ZIP_DEFLATED) as archive:
        for path in paths: archive.write(path,path.relative_to(ROOT).as_posix())
        archive.write(ROOT/'deploy/azure/.user.ini','app/.user.ini')
    return len(paths)+1

if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output',type=Path,default=ROOT/'.local/dist/habita-azure.zip')
    args=parser.parse_args()
    count=build(args.output)
    print(f'Pacote gerado: {args.output.resolve()} ({count} arquivos).')
