# McNutt Legacy — AWS setup in CloudShell (copy/paste)

Open **AWS CloudShell**: sign in to the AWS console as an administrator, set the region (top right) to **US East (N. Virginia)**, and click the CloudShell icon (`>_`) in the top bar. The AWS CLI is already installed there.

Paste each block in order. Every block is safe to run again. Nothing here prints or stores secrets.

---

## Block 1: settings

```bash
export AWS_DEFAULT_REGION=us-east-1
export REGION=us-east-1
export INSTANCE=i-0fba9eaac563c6a7c
export ROLE=mcnutt-legacy-server
export ACCT=$(aws sts get-caller-identity --query Account --output text)
export BUCKET=mcnutt-legacy-backups-$ACCT
echo "Account $ACCT  bucket $BUCKET"
```

## Block 2: server role, instance profile, attach to the server, IMDSv2 only

```bash
aws iam get-role --role-name $ROLE >/dev/null 2>&1 || aws iam create-role --role-name $ROLE \
  --description "McNutt Legacy server: KMS key custody and S3 snapshots" \
  --assume-role-policy-document '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Service":"ec2.amazonaws.com"},"Action":"sts:AssumeRole"}]}'

aws iam get-instance-profile --instance-profile-name $ROLE >/dev/null 2>&1 || {
  aws iam create-instance-profile --instance-profile-name $ROLE
  aws iam add-role-to-instance-profile --instance-profile-name $ROLE --role-name $ROLE
}
sleep 15

CURRENT=$(aws ec2 describe-iam-instance-profile-associations --filters Name=instance-id,Values=$INSTANCE \
  --query 'IamInstanceProfileAssociations[0].IamInstanceProfile.Arn' --output text)
if [ "$CURRENT" = "None" ]; then
  aws ec2 associate-iam-instance-profile --instance-id $INSTANCE --iam-instance-profile Name=$ROLE
else
  echo "Instance already has profile: $CURRENT  (tell me if this is not $ROLE)"
fi

aws ec2 modify-instance-metadata-options --instance-id $INSTANCE \
  --http-tokens required --http-put-response-hop-limit 1 --http-endpoint enabled
```

## Block 3: KMS key (only the server role can use it; rotated yearly)

```bash
cat > /tmp/key-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "AccountAdministration", "Effect": "Allow",
      "Principal": { "AWS": "arn:aws:iam::${ACCT}:root" },
      "Action": ["kms:Create*","kms:Describe*","kms:Enable*","kms:List*","kms:Put*","kms:Update*","kms:Revoke*","kms:Disable*","kms:Get*","kms:Delete*","kms:TagResource","kms:UntagResource","kms:ScheduleKeyDeletion","kms:CancelKeyDeletion"],
      "Resource": "*" },
    { "Sid": "ServerKeyringAndSnapshotKeys", "Effect": "Allow",
      "Principal": { "AWS": "arn:aws:iam::${ACCT}:role/${ROLE}" },
      "Action": ["kms:Encrypt","kms:Decrypt","kms:GenerateDataKey"], "Resource": "*",
      "Condition": { "StringEquals": { "kms:EncryptionContext:app": "mcnutt-legacy" } } },
    { "Sid": "ServerViaS3", "Effect": "Allow",
      "Principal": { "AWS": "arn:aws:iam::${ACCT}:role/${ROLE}" },
      "Action": ["kms:Decrypt","kms:GenerateDataKey"], "Resource": "*",
      "Condition": { "StringEquals": { "kms:ViaService": "s3.${REGION}.amazonaws.com" } } }
  ]
}
EOF

export KEY_ARN=$(aws kms describe-key --key-id alias/mcnutt-legacy --query KeyMetadata.Arn --output text 2>/dev/null)
if [ -z "$KEY_ARN" ]; then
  export KEY_ARN=$(aws kms create-key --description "McNutt Legacy key custody and backups" \
    --key-usage ENCRYPT_DECRYPT --key-spec SYMMETRIC_DEFAULT \
    --policy file:///tmp/key-policy.json --query KeyMetadata.Arn --output text)
  aws kms create-alias --alias-name alias/mcnutt-legacy --target-key-id $KEY_ARN
fi
aws kms enable-key-rotation --key-id $KEY_ARN
echo "KEY_ARN=$KEY_ARN"
```

## Block 4: bucket (versioned, Object Lock compliance for 30 days, private, KMS-encrypted, TLS only)

```bash
aws s3api head-bucket --bucket $BUCKET 2>/dev/null || aws s3api create-bucket --bucket $BUCKET --object-lock-enabled-for-bucket

aws s3api put-public-access-block --bucket $BUCKET \
  --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-ownership-controls --bucket $BUCKET --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'
aws s3api put-bucket-versioning --bucket $BUCKET --versioning-configuration Status=Enabled
aws s3api put-object-lock-configuration --bucket $BUCKET \
  --object-lock-configuration '{"ObjectLockEnabled":"Enabled","Rule":{"DefaultRetention":{"Mode":"COMPLIANCE","Days":30}}}'
aws s3api put-bucket-encryption --bucket $BUCKET --server-side-encryption-configuration \
  "{\"Rules\":[{\"ApplyServerSideEncryptionByDefault\":{\"SSEAlgorithm\":\"aws:kms\",\"KMSMasterKeyID\":\"$KEY_ARN\"},\"BucketKeyEnabled\":true}]}"

cat > /tmp/bucket-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "DenyInsecureTransport", "Effect": "Deny", "Principal": "*", "Action": "s3:*",
      "Resource": ["arn:aws:s3:::${BUCKET}", "arn:aws:s3:::${BUCKET}/*"],
      "Condition": { "Bool": { "aws:SecureTransport": "false" } } },
    { "Sid": "DenyUploadsWithoutTheKmsKey", "Effect": "Deny", "Principal": "*", "Action": "s3:PutObject",
      "Resource": "arn:aws:s3:::${BUCKET}/*",
      "Condition": { "StringNotEqualsIfExists": { "s3:x-amz-server-side-encryption-aws-kms-key-id": "${KEY_ARN}" } } },
    { "Sid": "ServerRoleCannotDelete", "Effect": "Deny",
      "Principal": { "AWS": "arn:aws:iam::${ACCT}:role/${ROLE}" },
      "Action": ["s3:DeleteObject","s3:DeleteObjectVersion","s3:PutLifecycleConfiguration","s3:PutBucketPolicy","s3:PutObjectRetention","s3:BypassGovernanceRetention"],
      "Resource": ["arn:aws:s3:::${BUCKET}", "arn:aws:s3:::${BUCKET}/*"] }
  ]
}
EOF
aws s3api put-bucket-policy --bucket $BUCKET --policy file:///tmp/bucket-policy.json
```

## Block 5: lifecycle (hourly 3 days, daily 90 days, monthly 7 years; document files never expire)

```bash
cat > /tmp/lifecycle.json <<'EOF'
{
  "Rules": [
    { "ID": "hourly-snapshots-3-days", "Status": "Enabled", "Filter": { "Prefix": "mcnutt-legacy/snapshots/hourly/" },
      "Expiration": { "Days": 3 }, "NoncurrentVersionExpiration": { "NoncurrentDays": 31 } },
    { "ID": "daily-snapshots-90-days", "Status": "Enabled", "Filter": { "Prefix": "mcnutt-legacy/snapshots/daily/" },
      "Expiration": { "Days": 90 }, "NoncurrentVersionExpiration": { "NoncurrentDays": 31 } },
    { "ID": "monthly-snapshots-7-years-cold", "Status": "Enabled", "Filter": { "Prefix": "mcnutt-legacy/snapshots/monthly/" },
      "Transitions": [{ "Days": 30, "StorageClass": "GLACIER_IR" }],
      "Expiration": { "Days": 2557 }, "NoncurrentVersionExpiration": { "NoncurrentDays": 31 } },
    { "ID": "vault-ciphertext-infrequent-access", "Status": "Enabled", "Filter": { "Prefix": "mcnutt-legacy/vault/" },
      "Transitions": [{ "Days": 30, "StorageClass": "STANDARD_IA" }], "NoncurrentVersionExpiration": { "NoncurrentDays": 31 } },
    { "ID": "cleanup", "Status": "Enabled", "Filter": { "Prefix": "" },
      "AbortIncompleteMultipartUpload": { "DaysAfterInitiation": 1 }, "Expiration": { "ExpiredObjectDeleteMarker": true } }
  ]
}
EOF
aws s3api put-bucket-lifecycle-configuration --bucket $BUCKET --lifecycle-configuration file:///tmp/lifecycle.json
```

## Block 6: role permissions (use the key; write/read/list backups; no delete)

```bash
cat > /tmp/role-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "UseTheKeyringKey", "Effect": "Allow",
      "Action": ["kms:Encrypt","kms:Decrypt","kms:GenerateDataKey","kms:DescribeKey"], "Resource": "${KEY_ARN}" },
    { "Sid": "WriteAndReadSnapshotsNoDelete", "Effect": "Allow",
      "Action": ["s3:PutObject","s3:GetObject","s3:GetObjectVersion","s3:GetObjectAttributes"],
      "Resource": "arn:aws:s3:::${BUCKET}/mcnutt-legacy/*" },
    { "Sid": "ListOwnPrefix", "Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::${BUCKET}",
      "Condition": { "StringLike": { "s3:prefix": ["mcnutt-legacy/*"] } } }
  ]
}
EOF
aws iam put-role-policy --role-name $ROLE --policy-name mcnutt-legacy --policy-document file:///tmp/role-policy.json
```

## Block 7: check and print what to send back

```bash
export REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 INSTANCE=i-0fba9eaac563c6a7c ROLE=mcnutt-legacy-server
export ACCT=$(aws sts get-caller-identity --query Account --output text)
export BUCKET=mcnutt-legacy-backups-$ACCT
export KEY_ARN=$(aws kms describe-key --key-id alias/mcnutt-legacy --query KeyMetadata.Arn --output text)
echo "----- PASTE EVERYTHING BELOW THIS LINE BACK TO COPILOT -----"
echo "ACCOUNT_ID=$ACCT"
echo "AWS_DEFAULT_REGION=$REGION"
echo "KMS_KEY_ID=$KEY_ARN"
echo "BACKUP_S3_BUCKET=$BUCKET"
echo "INSTANCE_PROFILE=$(aws ec2 describe-iam-instance-profile-associations --filters Name=instance-id,Values=$INSTANCE --query 'IamInstanceProfileAssociations[0].[IamInstanceProfile.Arn,State]' --output text)"
echo "IMDS=$(aws ec2 describe-instances --instance-ids $INSTANCE --query 'Reservations[0].Instances[0].MetadataOptions.[HttpTokens,HttpPutResponseHopLimit]' --output text)"
echo "KEY_ROTATION=$(aws kms get-key-rotation-status --key-id $KEY_ARN --query KeyRotationEnabled --output text)"
echo "OBJECT_LOCK=$(aws s3api get-object-lock-configuration --bucket $BUCKET --query 'ObjectLockConfiguration.Rule.DefaultRetention.[Mode,Days]' --output text)"
echo "VERSIONING=$(aws s3api get-bucket-versioning --bucket $BUCKET --query Status --output text)"
echo "ENCRYPTION=$(aws s3api get-bucket-encryption --bucket $BUCKET --query 'ServerSideEncryptionConfiguration.Rules[0].ApplyServerSideEncryptionByDefault.SSEAlgorithm' --output text)"
echo "LIFECYCLE_RULES=$(aws s3api get-bucket-lifecycle-configuration --bucket $BUCKET --query 'length(Rules)' --output text)"
echo "ROLE_POLICY=$(aws iam get-role-policy --role-name $ROLE --policy-name mcnutt-legacy --query PolicyName --output text)"
echo "----- END -----"
```

---

## What to paste back to Copilot

Paste the whole output of **Block 7**, everything between the two `-----` lines. It contains only names and IDs, no secrets. It should look like this:

```
ACCOUNT_ID=123456789012
AWS_DEFAULT_REGION=us-east-1
KMS_KEY_ID=arn:aws:kms:us-east-1:123456789012:key/…
BACKUP_S3_BUCKET=mcnutt-legacy-backups-123456789012
INSTANCE_PROFILE=arn:aws:iam::123456789012:instance-profile/mcnutt-legacy-server  associated
IMDS=required  1
KEY_ROTATION=True
OBJECT_LOCK=COMPLIANCE  30
VERSIONING=Enabled
ENCRYPTION=aws:kms
LIFECYCLE_RULES=5
ROLE_POLICY=mcnutt-legacy
```

Also paste any red error text from Blocks 2–6.

**Afterwards:**
- I add these values to the server, confirm the server can reach KMS and S3, and run the first backup, verification and restore drill.
- You then run the key sealing on the server yourself: `sudo /usr/local/sbin/mcnutt-legacy-kms-seal --escrow /root/legacy-keys.escrow`.
  - It asks for an escrow passphrase. Type it only in that terminal and never send it to me.
  - Keep the escrow file and the passphrase in separate offline places.
