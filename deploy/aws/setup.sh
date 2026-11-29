#!/usr/bin/env bash
# McNutt Legacy — one-time AWS setup for KMS key custody and S3 offsite snapshots. Run from your Mac with the AWS CLI
# signed in as an administrator of the account that owns the server (brew install awscli && aws configure).
# Idempotent: existing resources are reused. Prints the legacy.env lines to add at the end.
#   ./deploy/aws/setup.sh [--region us-east-1] [--instance i-0fba9eaac563c6a7c] [--bucket mcnutt-legacy-backups-<acct>]
set -euo pipefail

REGION="us-east-1"
INSTANCE="i-0fba9eaac563c6a7c"
BUCKET=""
ROLE="mcnutt-legacy-server"
ALIAS="alias/mcnutt-legacy"
RETENTION_DAYS=30
while [ $# -gt 0 ]; do
  case "$1" in
    --region) REGION="$2"; shift 2 ;;
    --instance) INSTANCE="$2"; shift 2 ;;
    --bucket) BUCKET="$2"; shift 2 ;;
    --retention-days) RETENTION_DAYS="$2"; shift 2 ;;
    *) echo "Unknown option $1" >&2; exit 2 ;;
  esac
done
command -v aws >/dev/null || { echo "Install the AWS CLI first: brew install awscli" >&2; exit 1; }
export AWS_DEFAULT_REGION="$REGION"
ACCT="$(aws sts get-caller-identity --query Account --output text)"
BUCKET="${BUCKET:-mcnutt-legacy-backups-${ACCT}}"
HERE="$(cd "$(dirname "$0")" && pwd)"
sub() { sed -e "s|@@ACCOUNT@@|${ACCT}|g" -e "s|@@REGION@@|${REGION}|g" -e "s|@@ROLE@@|${ROLE}|g" -e "s|@@BUCKET@@|${BUCKET}|g" -e "s|@@KEY_ARN@@|${KEY_ARN:-}|g" "$1"; }
echo "Account ${ACCT} · region ${REGION} · instance ${INSTANCE} · bucket ${BUCKET}"

# 1. Instance role (no access keys anywhere: the server gets short-lived credentials from IMDSv2).
if ! aws iam get-role --role-name "$ROLE" >/dev/null 2>&1; then
  aws iam create-role --role-name "$ROLE" --description "McNutt Legacy server: KMS key custody and S3 snapshots" \
    --assume-role-policy-document '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Service":"ec2.amazonaws.com"},"Action":"sts:AssumeRole"}]}' >/dev/null
  echo "Created role ${ROLE}"
fi
aws iam get-instance-profile --instance-profile-name "$ROLE" >/dev/null 2>&1 || {
  aws iam create-instance-profile --instance-profile-name "$ROLE" >/dev/null
  aws iam add-role-to-instance-profile --instance-profile-name "$ROLE" --role-name "$ROLE"
  sleep 10
}
CURRENT_PROFILE="$(aws ec2 describe-iam-instance-profile-associations --filters "Name=instance-id,Values=${INSTANCE}" --query 'IamInstanceProfileAssociations[0].IamInstanceProfile.Arn' --output text)"
if [ "$CURRENT_PROFILE" = "None" ]; then
  aws ec2 associate-iam-instance-profile --instance-id "$INSTANCE" --iam-instance-profile "Name=${ROLE}" >/dev/null
  echo "Attached instance profile ${ROLE} to ${INSTANCE}"
elif [[ "$CURRENT_PROFILE" != *"/${ROLE}" ]]; then
  echo "NOTE: ${INSTANCE} already has instance profile ${CURRENT_PROFILE}. Add the policies below to that profile's role instead." >&2
fi
# IMDSv2 only, one hop (containers on the host cannot reach the role's credentials).
aws ec2 modify-instance-metadata-options --instance-id "$INSTANCE" --http-tokens required --http-put-response-hop-limit 1 --http-endpoint enabled >/dev/null

# 2. KMS key: symmetric, automatic yearly rotation, deletion needs a 30-day wait; only this role may use it.
KEY_ARN="$(aws kms describe-key --key-id "$ALIAS" --query KeyMetadata.Arn --output text 2>/dev/null || true)"
if [ -z "$KEY_ARN" ] || [ "$KEY_ARN" = "None" ]; then
  KEY_ARN="$(aws kms create-key --description "McNutt Legacy key custody and backups" --key-usage ENCRYPT_DECRYPT --key-spec SYMMETRIC_DEFAULT \
    --policy "$(sub "$HERE/kms-key-policy.json")" --query KeyMetadata.Arn --output text)"
  aws kms create-alias --alias-name "$ALIAS" --target-key-id "$KEY_ARN"
  echo "Created KMS key ${KEY_ARN}"
fi
aws kms enable-key-rotation --key-id "$KEY_ARN"

# 3. Bucket: versioned, Object Lock (compliance mode default retention), public access blocked, ACLs disabled,
#    SSE-KMS by default, TLS-only and KMS-only bucket policy, lifecycle for hourly/daily/monthly snapshots.
if ! aws s3api head-bucket --bucket "$BUCKET" 2>/dev/null; then
  if [ "$REGION" = "us-east-1" ]; then
    aws s3api create-bucket --bucket "$BUCKET" --object-lock-enabled-for-bucket >/dev/null
  else
    aws s3api create-bucket --bucket "$BUCKET" --object-lock-enabled-for-bucket --create-bucket-configuration "LocationConstraint=${REGION}" >/dev/null
  fi
  echo "Created bucket ${BUCKET} (Object Lock enabled)"
fi
aws s3api put-public-access-block --bucket "$BUCKET" --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-ownership-controls --bucket "$BUCKET" --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'
aws s3api put-bucket-versioning --bucket "$BUCKET" --versioning-configuration Status=Enabled
aws s3api put-object-lock-configuration --bucket "$BUCKET" --object-lock-configuration \
  "{\"ObjectLockEnabled\":\"Enabled\",\"Rule\":{\"DefaultRetention\":{\"Mode\":\"COMPLIANCE\",\"Days\":${RETENTION_DAYS}}}}"
aws s3api put-bucket-encryption --bucket "$BUCKET" --server-side-encryption-configuration \
  "{\"Rules\":[{\"ApplyServerSideEncryptionByDefault\":{\"SSEAlgorithm\":\"aws:kms\",\"KMSMasterKeyID\":\"${KEY_ARN}\"},\"BucketKeyEnabled\":true}]}"
aws s3api put-bucket-policy --bucket "$BUCKET" --policy "$(sub "$HERE/s3-bucket-policy.json")"
aws s3api put-bucket-lifecycle-configuration --bucket "$BUCKET" --lifecycle-configuration "file://${HERE}/s3-lifecycle.json"

# 4. Role permissions: write/read/list only (no delete), and the key only for our encryption contexts or via S3.
aws iam put-role-policy --role-name "$ROLE" --policy-name mcnutt-legacy --policy-document "$(sub "$HERE/instance-role-policy.json")"

cat <<EOF

Done. Add these to /etc/mcnutt-legacy/legacy.env on the server (sudo nano), then run:
  sudo /usr/local/sbin/mcnutt-legacy-kms-seal --escrow /root/legacy-keys.escrow

AWS_DEFAULT_REGION=${REGION}
KMS_KEY_ID=${KEY_ARN}
BACKUP_S3_BUCKET=${BUCKET}
BACKUP_S3_PREFIX=mcnutt-legacy
EOF
