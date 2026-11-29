#!/usr/bin/env bash
# McNutt Legacy — move APP_KEY and VAULT_ROOT_KEY into an AWS KMS-encrypted keyring (KMS_SECRETS), blank them in
# legacy.env, rebuild the config cache and reload PHP-FPM. Requires KMS_KEY_ID in legacy.env and an instance role
# allowed to kms:Encrypt/Decrypt on that key. Safe to re-run (a sealed install is left as is).
#   sudo /usr/local/sbin/mcnutt-legacy-kms-seal [--escrow /root/legacy-keys.escrow] [--rewrap]
set -euo pipefail
umask 077
. /usr/local/sbin/mcnutt-legacy-common.sh
require_root

[ -n "$(env_get KMS_KEY_ID)" ] || die "Set KMS_KEY_ID (and AWS_DEFAULT_REGION) in ${ENV_FILE} first."
cp -a "$ENV_FILE" "${ENV_FILE}.pre-kms"
chmod 600 "${ENV_FILE}.pre-kms"
log "Saved ${ENV_FILE}.pre-kms (contains the plaintext keys; shred it once the app is verified)."

cd "$CURRENT_LINK"
"/usr/bin/php${PHP_VERSION}" artisan config:clear >/dev/null
"/usr/bin/php${PHP_VERSION}" artisan legacy:kms-seal "$@"
as_app "/usr/bin/php${PHP_VERSION}" artisan config:cache >/dev/null
"/usr/sbin/php-fpm${PHP_VERSION}" -t >/dev/null 2>&1 || die "PHP-FPM config test failed; not reloading."
systemctl reload "php${PHP_VERSION}-fpm"
as_app "/usr/bin/php${PHP_VERSION}" artisan legacy:preflight --no-network || true
if grep -qE '^(APP_KEY|VAULT_ROOT_KEY)=.+' "$ENV_FILE"; then
  die "Plaintext keys are still present in ${ENV_FILE}."
fi
log "Done. Check https://${DOMAIN}/health, then: shred -u ${ENV_FILE}.pre-kms"
