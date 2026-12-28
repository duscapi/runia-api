#!/usr/bin/env bash
set -euo pipefail
# Never place a bearer secret in process arguments, history, query strings or log files.
base=${1:-}; dest=${2:-runia-package.tar}
if [[ ! "$base" =~ ^https://[A-Za-z0-9.:-]+$ && ! "$base" =~ ^http://(localhost|127\.0\.0\.1)(:[0-9]+)?$ ]]; then echo 'Uso: bash tools/download-package.sh https://api.example.com [archivo.tar]' >&2; exit 2; fi
if [[ -e "$dest" ]]; then echo 'El archivo destino ya existe.' >&2; exit 2; fi
read -r -s -p 'Código de descarga: ' token; echo
if [[ ! "$token" =~ ^runia_dl_[a-f0-9]{64}$ ]]; then echo 'Código inválido.' >&2; exit 2; fi
umask 077
tmp=$(mktemp "${dest}.part.XXXXXXXX"); trap 'rm -f -- "$tmp"' EXIT
printf 'header = "Authorization: Bearer %s"\n' "$token" | curl --config - --fail --silent --show-error --request POST --header 'Accept: application/x-tar' --output "$tmp" "$base/api/v1/distribution/download"
unset token
# Validate the outer archive before offering it, then verify the signature separately.
tar -tf "$tmp" >/dev/null
mv -n -- "$tmp" "$dest"
[[ ! -e "$tmp" ]] || { echo 'El destino fue creado por otro proceso.' >&2; exit 1; }
echo "Paquete descargado: $dest. Verifica su manifiesto antes de instalar."
