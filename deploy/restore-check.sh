#!/usr/bin/env bash
# Verify a backup on an ISOLATED PostgreSQL server, never the live database.
set -Eeuo pipefail
umask 077
[[ $# == 2 ]] || { echo 'Uso: bash restore-check.sh archivo.tar.age /ruta/identidad-age'; exit 1; }
[[ ${RUNIA_RESTORE_ISOLATED:-} == YES ]] || { echo 'Configura PGHOST/PGPORT/PGUSER/PGPASSFILE de pruebas y RUNIA_RESTORE_ISOLATED=YES'; exit 1; }
[[ -n ${PGHOST:-} && -n ${PGUSER:-} ]] || { echo 'PGHOST y PGUSER explícitos son obligatorios'; exit 1; }
TMP=$(mktemp -d); DB="runia_restore_check_$(date +%s)_$(openssl rand -hex 4)"; MADE=0
cleanup(){ if ((MADE)); then dropdb --if-exists -- "$DB" || echo "No se pudo eliminar BD temporal $DB" >&2; fi; rm -rf -- "$TMP"; }
trap cleanup EXIT
age -d -i "$2" -o "$TMP/bundle.tar" "$1"
# Only accept our regular-file archive layout, no links, devices, traversal or repeated paths.
python3 - "$TMP" <<'PY'
import sys,tarfile,pathlib,os,shutil
root=pathlib.Path(sys.argv[1]); output=root/'unpacked';output.mkdir(mode=0o700)
with tarfile.open(root/'bundle.tar','r:') as t:
 seen=set()
 for m in t:
  p=pathlib.PurePosixPath(m.name)
  if not p.parts: continue
  if p.is_absolute() or '..' in p.parts or p in seen or not (m.isfile() or m.isdir()): raise SystemExit('Archivo inseguro')
  seen.add(p)
  if p.parts[0] not in {'database.dump','app.env','signing.key','signing.key.next','artifacts','metadata.json'} and not p.parts[0].startswith('runia-signing.key.public-'): raise SystemExit('Entrada desconocida')
  if len(p.parts)>1 and (p.parts[0]!='artifacts' or len(p.parts)>2): raise SystemExit('Ruta no permitida')
  dest=output.joinpath(*p.parts)
  if m.isdir(): dest.mkdir(mode=0o700,parents=True,exist_ok=True)
  else:
   dest.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
   with t.extractfile(m) as src, dest.open('xb') as dst: shutil.copyfileobj(src,dst)
 for name in ('database.dump','app.env','signing.key','metadata.json'):
  if not (output/name).is_file(): raise SystemExit('Backup incompleto')
PY
pg_restore --list "$TMP/unpacked/database.dump" >/dev/null
createdb -- "$DB"; MADE=1
pg_restore --exit-on-error --no-owner --no-acl --dbname="$DB" "$TMP/unpacked/database.dump"
psql -XAt -v ON_ERROR_STOP=1 -d "$DB" -c "SELECT release_id::text || ' ' || sha256 || ' ' || size_bytes FROM distribution.artifacts" > "$TMP/artifacts.txt"
python3 - "$TMP" <<'PY'
import pathlib,sys,hashlib,base64,json
r=pathlib.Path(sys.argv[1]);u=r/'unpacked'
key=base64.b64decode((u/'signing.key').read_text().strip(),validate=True)
if len(key)!=64:raise SystemExit('Clave de firma inválida')
for line in (r/'artifacts.txt').read_text().splitlines():
 uid,h,size=line.split();p=u/'artifacts'/(uid+'.zip')
 if not p.is_file() or p.stat().st_size!=int(size):raise SystemExit('Artefacto faltante o tamaño inválido')
 with p.open('rb') as f:
  if hashlib.file_digest(f,'sha256').hexdigest()!=h:raise SystemExit('Hash incorrecto de artefacto')
print('Manifiestos de almacenamiento y clave presentes; hashes de artefactos correctos.')
PY
psql -XAt -v ON_ERROR_STOP=1 -d "$DB" -c "SELECT count(*) FROM public.users WHERE is_owner" | grep -qx 1
psql -XAt -v ON_ERROR_STOP=1 -d "$DB" -c "SELECT count(*) FROM security.owner_mfa" | grep -qx 1
printf 'Restauración de prueba aprobada: %s (se eliminará). No se modificó la BD original.\n' "$DB"
