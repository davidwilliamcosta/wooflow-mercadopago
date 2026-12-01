#!/usr/bin/env bash
# Gera release/wooflow-mercadopago-<versão>.zip. Confere que o cabeçalho e WFMP_VERSION batem
# e que nenhum sidecar ._* (SMB/macOS) entra no zip.
set -euo pipefail
cd "$(dirname "$0")/.."

header=$(grep -m1 -E '^\s*\*\s*Version:' wooflow-mercadopago.php | sed -E 's/.*Version:[[:space:]]*//; s/[[:space:]]+$//')
const=$(grep -m1 "define( 'WFMP_VERSION'" wooflow-mercadopago.php | sed -E "s/.*'WFMP_VERSION', '([^']+)'.*/\1/")
if [ "$header" != "$const" ]; then
	echo "Versão no cabeçalho ($header) difere de WFMP_VERSION ($const)." >&2
	exit 1
fi

for t in scripts/test-*.php; do
	php "$t" | tail -1 | grep -q ' 0 falhas' || { echo "Teste falhou: $t" >&2; exit 1; }
done

stable=$(grep -m1 -E '^Stable tag:' readme.txt | sed -E 's/Stable tag:[[:space:]]*//; s/[[:space:]]+$//')
if [ "$stable" != "$header" ]; then
	echo "Stable tag do readme.txt ($stable) difere de Version ($header)." >&2
	exit 1
fi

stage=$(mktemp -d)
trap 'rm -rf "$stage"' EXIT
mkdir -p "$stage/wooflow-mercadopago" release
rsync -a \
	--exclude='.git' --exclude='.gitignore' --exclude='.DS_Store' --exclude='._*' \
	--exclude='/README.md' --exclude='/freemius/.git' --exclude='/release/' --exclude='/scripts/' --exclude='/docs/' --exclude='node_modules/' \
	./ "$stage/wooflow-mercadopago/"

out="release/wooflow-mercadopago-$header.zip"
rm -f "$out"
(cd "$stage" && COPYFILE_DISABLE=1 zip -qr -X "$OLDPWD/$out" wooflow-mercadopago -x '*/._*' -x '*/.DS_Store')

if unzip -l "$out" | grep -q '/\._'; then
	echo "Sidecar ._* dentro do zip." >&2
	exit 1
fi
echo "$out ($(unzip -l "$out" | tail -1 | awk '{print $2}') arquivos)"
