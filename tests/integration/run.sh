set -euo pipefail
version=$1
case "$version" in
  2.8.8) digest=e2eca7e39406a379ae337ccc552d56c69eec0b37697218226a0bbfef50d072a0 ;;
  3.2.4) digest=2f594240d58c1c003de89eb5f50f615ee177ec624f48d8494476197048b7adc2 ;;
  *) exit 2 ;;
esac
php -v
php tests/public-access.php
php tests/tv-security-test.php
work=$(mktemp -d)
root="$work/modx-$version-pl"
curl -fsSL --retry 3 "https://modx.com/download/direct/modx-$version-pl.zip" -o "$work/modx.zip"
echo "$digest  $work/modx.zip" | sha256sum -c -
unzip -q "$work/modx.zip" -d "$work"
python3 tests/integration/configure.py "$root"
(cd "$root/setup" && php index.php --installmode=new --core_path="$root/core/" --config="$root/setup/config.xml")
test -s "$root/core/config/config.inc.php"
php tests/integration/smoke.php "$root" | tee "$work/smoke.log"
grep -Fx 'PASS integration' "$work/smoke.log"
