# McNutt Legacy: emailed imports on AWS (CloudShell copy/paste)

This sets up receiving for `*@legacy.mcnutt.cloud` (for example `robert+mcnutt+family@legacy.mcnutt.cloud`):

```
sender ──SMTP/TLS──▶ SES (spam + virus scan, SPF/DKIM/DMARC)
                      ├─▶ S3  mcnutt-legacy-inbound-<account>/inbound/<id>   raw message, private, encrypted, deleted after 7 days
                      └─▶ SNS mcnutt-legacy-inbound (KMS-encrypted) ─▶ SQS mcnutt-legacy-inbound (encrypted, dead-letter queue)
server (instance role) ◀── polls SQS every minute, reads the raw message from S3, parses it in the sandboxed runner,
                           holds attachments in the vault until you file them in Imports › Email
```

Nothing here needs editing. Every block is safe to run again. Nothing prints or stores secrets: the server uses its instance role, so there are no access keys.

**How to run it**
1. Sign in to the AWS console as an administrator.
2. Set the region (top right) to **US East (N. Virginia)**.
3. Open **CloudShell** (the `>_` icon in the top bar).
4. Paste the blocks below in order.

If CloudShell restarts between blocks, run Block 1 again first.

---

## Block 1: settings

```bash
export AWS_DEFAULT_REGION=us-east-1
export REGION=us-east-1
export INSTANCE=i-0fba9eaac563c6a7c
export ROLE=mcnutt-legacy-server
export DOMAIN=legacy.mcnutt.cloud
export PARENT_ZONE=mcnutt.cloud
export ACCT=$(aws sts get-caller-identity --query Account --output text)
export BUCKET=mcnutt-legacy-inbound-$ACCT
export TOPIC=mcnutt-legacy-inbound
export QUEUE=mcnutt-legacy-inbound
export DLQ=mcnutt-legacy-inbound-dlq
export KEY_ALIAS=alias/mcnutt-legacy-inbound
export RULE=mcnutt-legacy-inbound
export ZONE_ID=$(aws route53 list-hosted-zones-by-name --dns-name $PARENT_ZONE --query "HostedZones[?Name=='$PARENT_ZONE.'].Id | [0]" --output text | sed 's#/hostedzone/##')
echo "Account $ACCT · bucket $BUCKET · Route 53 zone ${ZONE_ID:-NOT FOUND}"
```

## Block 2: server role on the instance (skips anything that already exists)

```bash
aws iam get-role --role-name $ROLE >/dev/null 2>&1 || aws iam create-role --role-name $ROLE \
  --description "McNutt Legacy server: KMS key custody, S3 snapshots, emailed imports" \
  --assume-role-policy-document '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Service":"ec2.amazonaws.com"},"Action":"sts:AssumeRole"}]}'

aws iam get-instance-profile --instance-profile-name $ROLE >/dev/null 2>&1 || {
  aws iam create-instance-profile --instance-profile-name $ROLE
  aws iam add-role-to-instance-profile --instance-profile-name $ROLE --role-name $ROLE
  sleep 15
}

CURRENT=$(aws ec2 describe-iam-instance-profile-associations --filters Name=instance-id,Values=$INSTANCE \
  --query 'IamInstanceProfileAssociations[0].IamInstanceProfile.Arn' --output text)
if [ "$CURRENT" = "None" ]; then
  aws ec2 associate-iam-instance-profile --instance-id $INSTANCE --iam-instance-profile Name=$ROLE
else
  echo "Instance profile: $CURRENT"
fi

aws ec2 modify-instance-metadata-options --instance-id $INSTANCE \
  --http-tokens required --http-put-response-hop-limit 1 --http-endpoint enabled >/dev/null
```

## Block 3: KMS key for the notification topic

Only SES (to publish) and SNS (to deliver) can use this key. The key is rotated yearly.

```bash
cat > /tmp/inbound-key-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "AccountAdministration", "Effect": "Allow", "Principal": { "AWS": "arn:aws:iam::${ACCT}:root" },
      "Action": "kms:*", "Resource": "*" },
    { "Sid": "SesPublishesEncryptedNotifications", "Effect": "Allow", "Principal": { "Service": "ses.amazonaws.com" },
      "Action": ["kms:GenerateDataKey*", "kms:Decrypt"], "Resource": "*" },
    { "Sid": "SnsDeliversToTheQueue", "Effect": "Allow", "Principal": { "Service": "sns.amazonaws.com" },
      "Action": ["kms:GenerateDataKey*", "kms:Decrypt"], "Resource": "*" }
  ]
}
EOF

export KEY_ARN=$(aws kms describe-key --key-id $KEY_ALIAS --query KeyMetadata.Arn --output text 2>/dev/null)
if [ -z "$KEY_ARN" ]; then
  export KEY_ARN=$(aws kms create-key --description "McNutt Legacy emailed-imports notifications" \
    --key-usage ENCRYPT_DECRYPT --key-spec SYMMETRIC_DEFAULT \
    --policy file:///tmp/inbound-key-policy.json --query KeyMetadata.Arn --output text)
  aws kms create-alias --alias-name $KEY_ALIAS --target-key-id $KEY_ARN
else
  aws kms put-key-policy --key-id $KEY_ARN --policy-name default --policy file:///tmp/inbound-key-policy.json
fi
aws kms enable-key-rotation --key-id $KEY_ARN
echo "KEY_ARN=$KEY_ARN"
```

## Block 4: raw-message bucket

The bucket is private and encrypted, accepts TLS connections only, and only SES in this account can write to it. Messages are deleted after 7 days.

```bash
aws s3api head-bucket --bucket $BUCKET 2>/dev/null || aws s3api create-bucket --bucket $BUCKET

aws s3api put-public-access-block --bucket $BUCKET \
  --public-access-block-configuration BlockPublicAcls=true,IgnorePublicAcls=true,BlockPublicPolicy=true,RestrictPublicBuckets=true
aws s3api put-bucket-ownership-controls --bucket $BUCKET --ownership-controls 'Rules=[{ObjectOwnership=BucketOwnerEnforced}]'
aws s3api put-bucket-encryption --bucket $BUCKET --server-side-encryption-configuration \
  '{"Rules":[{"ApplyServerSideEncryptionByDefault":{"SSEAlgorithm":"AES256"},"BucketKeyEnabled":true}]}'

cat > /tmp/inbound-lifecycle.json <<'EOF'
{ "Rules": [
  { "ID": "raw-mail-7-days", "Status": "Enabled", "Filter": { "Prefix": "" }, "Expiration": { "Days": 7 },
    "AbortIncompleteMultipartUpload": { "DaysAfterInitiation": 1 } }
] }
EOF
aws s3api put-bucket-lifecycle-configuration --bucket $BUCKET --lifecycle-configuration file:///tmp/inbound-lifecycle.json

cat > /tmp/inbound-bucket-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "DenyInsecureTransport", "Effect": "Deny", "Principal": "*", "Action": "s3:*",
      "Resource": ["arn:aws:s3:::${BUCKET}", "arn:aws:s3:::${BUCKET}/*"],
      "Condition": { "Bool": { "aws:SecureTransport": "false" } } },
    { "Sid": "SesWritesIncomingMail", "Effect": "Allow", "Principal": { "Service": "ses.amazonaws.com" },
      "Action": "s3:PutObject", "Resource": "arn:aws:s3:::${BUCKET}/*",
      "Condition": { "StringEquals": { "aws:SourceAccount": "${ACCT}" },
                     "ArnLike": { "aws:SourceArn": "arn:aws:ses:${REGION}:${ACCT}:receipt-rule-set/*" } } }
  ]
}
EOF
aws s3api put-bucket-policy --bucket $BUCKET --policy file:///tmp/inbound-bucket-policy.json
```

## Block 5: notification topic and queue (with a dead-letter queue)

```bash
export TOPIC_ARN=$(aws sns create-topic --name $TOPIC --query TopicArn --output text)
aws sns set-topic-attributes --topic-arn $TOPIC_ARN --attribute-name KmsMasterKeyId --attribute-value $KEY_ARN

cat > /tmp/inbound-topic-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "SesPublishes", "Effect": "Allow", "Principal": { "Service": "ses.amazonaws.com" },
      "Action": "sns:Publish", "Resource": "${TOPIC_ARN}",
      "Condition": { "StringEquals": { "aws:SourceAccount": "${ACCT}" },
                     "ArnLike": { "aws:SourceArn": "arn:aws:ses:${REGION}:${ACCT}:receipt-rule-set/*" } } }
  ]
}
EOF
aws sns set-topic-attributes --topic-arn $TOPIC_ARN --attribute-name Policy --attribute-value file:///tmp/inbound-topic-policy.json

export DLQ_URL=$(aws sqs create-queue --queue-name $DLQ --attributes SqsManagedSseEnabled=true --query QueueUrl --output text)
aws sqs set-queue-attributes --queue-url $DLQ_URL --attributes MessageRetentionPeriod=1209600,SqsManagedSseEnabled=true
export DLQ_ARN=$(aws sqs get-queue-attributes --queue-url $DLQ_URL --attribute-names QueueArn --query Attributes.QueueArn --output text)

export QUEUE_URL=$(aws sqs create-queue --queue-name $QUEUE --attributes SqsManagedSseEnabled=true --query QueueUrl --output text)
export QUEUE_ARN=$(aws sqs get-queue-attributes --queue-url $QUEUE_URL --attribute-names QueueArn --query Attributes.QueueArn --output text)

python3 - <<EOF > /tmp/inbound-queue-attributes.json
import json
policy = {"Version": "2012-10-17", "Statement": [{"Sid": "TopicDelivers", "Effect": "Allow", "Principal": {"Service": "sns.amazonaws.com"},
    "Action": "sqs:SendMessage", "Resource": "$QUEUE_ARN", "Condition": {"ArnEquals": {"aws:SourceArn": "$TOPIC_ARN"}}}]}
print(json.dumps({
    "Policy": json.dumps(policy),
    "RedrivePolicy": json.dumps({"deadLetterTargetArn": "$DLQ_ARN", "maxReceiveCount": "5"}),
    "VisibilityTimeout": "300", "MessageRetentionPeriod": "1209600", "ReceiveMessageWaitTimeSeconds": "10", "SqsManagedSseEnabled": "true"}))
EOF
aws sqs set-queue-attributes --queue-url $QUEUE_URL --attributes file:///tmp/inbound-queue-attributes.json

aws sns subscribe --topic-arn $TOPIC_ARN --protocol sqs --notification-endpoint $QUEUE_ARN \
  --attributes RawMessageDelivery=true --return-subscription-arn
```

## Block 6: verify the domain with SES and publish the DNS records (MX + DKIM)

If `mcnutt.cloud` is hosted in Route 53 in this account, the records are created automatically. Otherwise, the block prints the exact records to add at your DNS host.

```bash
aws sesv2 get-email-identity --email-identity $DOMAIN >/dev/null 2>&1 || aws sesv2 create-email-identity --email-identity $DOMAIN >/dev/null
TOKENS=$(aws sesv2 get-email-identity --email-identity $DOMAIN --query 'DkimAttributes.Tokens' --output text)

python3 - "$DOMAIN" "$REGION" $TOKENS <<'EOF' > /tmp/inbound-dns.json
import json, sys
domain, region, tokens = sys.argv[1], sys.argv[2], sys.argv[3:]
changes = [{"Action": "UPSERT", "ResourceRecordSet": {"Name": domain, "Type": "MX", "TTL": 300,
            "ResourceRecords": [{"Value": f"10 inbound-smtp.{region}.amazonaws.com"}]}}]
for t in tokens:
    changes.append({"Action": "UPSERT", "ResourceRecordSet": {"Name": f"{t}._domainkey.{domain}", "Type": "CNAME", "TTL": 1800,
                    "ResourceRecords": [{"Value": f"{t}.dkim.amazonses.com"}]}})
print(json.dumps({"Comment": "McNutt Legacy emailed imports", "Changes": changes}))
EOF

if [ -n "$ZONE_ID" ] && [ "$ZONE_ID" != "None" ]; then
  aws route53 change-resource-record-sets --hosted-zone-id $ZONE_ID --change-batch file:///tmp/inbound-dns.json --query ChangeInfo.Status --output text
else
  echo "mcnutt.cloud is not in Route 53 in this account. Add these records at your DNS host:"
  python3 -c "import json; [print(c['ResourceRecordSet']['Type'], c['ResourceRecordSet']['Name'], c['ResourceRecordSet']['ResourceRecords'][0]['Value']) for c in json.load(open('/tmp/inbound-dns.json'))['Changes']]"
fi
```

## Block 7: receiving rule

SES writes each message to S3 and notifies the queue. Spam and virus scanning are on. Senders must use TLS.

If the account already has an active receipt rule set (for another app), the rule is **added** to it. Otherwise a new set is created and activated. Existing rules are never changed.

```bash
ACTIVE=$(aws ses describe-active-receipt-rule-set --query Metadata.Name --output text 2>/dev/null)
if [ -z "$ACTIVE" ] || [ "$ACTIVE" = "None" ]; then
  aws ses create-receipt-rule-set --rule-set-name mcnutt-inbound 2>/dev/null || true
  aws ses set-active-receipt-rule-set --rule-set-name mcnutt-inbound
  ACTIVE=mcnutt-inbound
fi
export ACTIVE

cat > /tmp/inbound-rule.json <<EOF
{ "Name": "${RULE}", "Enabled": true, "TlsPolicy": "Require", "ScanEnabled": true, "Recipients": ["${DOMAIN}"],
  "Actions": [ { "S3Action": { "BucketName": "${BUCKET}", "ObjectKeyPrefix": "inbound/", "TopicArn": "${TOPIC_ARN}" } } ] }
EOF

if aws ses describe-receipt-rule --rule-set-name $ACTIVE --rule-name $RULE >/dev/null 2>&1; then
  aws ses update-receipt-rule --rule-set-name $ACTIVE --rule file:///tmp/inbound-rule.json
else
  aws ses create-receipt-rule --rule-set-name $ACTIVE --rule file:///tmp/inbound-rule.json
fi
```

## Block 8: let the server read the queue and the raw messages (nothing else)

This adds a separate inline policy. It does not touch the backup policy (`mcnutt-legacy`).

```bash
cat > /tmp/inbound-role-policy.json <<EOF
{
  "Version": "2012-10-17",
  "Statement": [
    { "Sid": "ReadInboundQueue", "Effect": "Allow",
      "Action": ["sqs:ReceiveMessage", "sqs:DeleteMessage", "sqs:ChangeMessageVisibility", "sqs:GetQueueAttributes"],
      "Resource": "${QUEUE_ARN}" },
    { "Sid": "ReadRawMessages", "Effect": "Allow", "Action": "s3:GetObject", "Resource": "arn:aws:s3:::${BUCKET}/inbound/*" }
  ]
}
EOF
aws iam put-role-policy --role-name $ROLE --policy-name mcnutt-legacy-inbound --policy-document file:///tmp/inbound-role-policy.json
```

## Block 9: check and print what to send back

DKIM verification usually completes within a few minutes of Block 6. If `DKIM_STATUS` is `PENDING`, wait 5 minutes and run this block again.

```bash
export REGION=us-east-1 AWS_DEFAULT_REGION=us-east-1 INSTANCE=i-0fba9eaac563c6a7c ROLE=mcnutt-legacy-server DOMAIN=legacy.mcnutt.cloud
export ACCT=$(aws sts get-caller-identity --query Account --output text)
export BUCKET=mcnutt-legacy-inbound-$ACCT
QUEUE_URL=$(aws sqs get-queue-url --queue-name mcnutt-legacy-inbound --query QueueUrl --output text)
DLQ_URL=$(aws sqs get-queue-url --queue-name mcnutt-legacy-inbound-dlq --query QueueUrl --output text)
TOPIC_ARN=arn:aws:sns:$REGION:$ACCT:mcnutt-legacy-inbound
ACTIVE=$(aws ses describe-active-receipt-rule-set --query Metadata.Name --output text)
ZONE_ID=$(aws route53 list-hosted-zones-by-name --dns-name mcnutt.cloud --query "HostedZones[?Name=='mcnutt.cloud.'].Id | [0]" --output text | sed 's#/hostedzone/##')
echo "----- PASTE EVERYTHING BELOW THIS LINE BACK TO COPILOT -----"
echo "INBOUND_MAIL_QUEUE_URL=$QUEUE_URL"
echo "INBOUND_MAIL_BUCKET=$BUCKET"
echo "INBOUND_MAIL_DOMAIN=$DOMAIN"
echo "INBOUND_MAIL_REGION=$REGION"
echo "DLQ_URL=$DLQ_URL"
echo "IDENTITY=$(aws sesv2 get-email-identity --email-identity $DOMAIN --query '[VerifiedForSendingStatus,DkimAttributes.Status]' --output text)"
echo "MX=$(aws route53 list-resource-record-sets --hosted-zone-id $ZONE_ID --query "ResourceRecordSets[?Name=='$DOMAIN.' && Type=='MX'].ResourceRecords[].Value" --output text 2>/dev/null)"
echo "RULE_SET=$ACTIVE"
echo "RULE=$(aws ses describe-receipt-rule --rule-set-name $ACTIVE --rule-name mcnutt-legacy-inbound --query 'Rule.[Enabled,TlsPolicy,ScanEnabled,Recipients[0],Actions[0].S3Action.BucketName]' --output text)"
echo "TOPIC_KMS=$(aws sns get-topic-attributes --topic-arn $TOPIC_ARN --query Attributes.KmsMasterKeyId --output text)"
echo "SUBSCRIPTION=$(aws sns list-subscriptions-by-topic --topic-arn $TOPIC_ARN --query 'Subscriptions[0].[Protocol,Endpoint]' --output text)"
echo "QUEUE=$(aws sqs get-queue-attributes --queue-url $QUEUE_URL --attribute-names SqsManagedSseEnabled VisibilityTimeout RedrivePolicy --query 'Attributes.[SqsManagedSseEnabled,VisibilityTimeout]' --output text)"
echo "BUCKET_ENCRYPTION=$(aws s3api get-bucket-encryption --bucket $BUCKET --query 'ServerSideEncryptionConfiguration.Rules[0].ApplyServerSideEncryptionByDefault.SSEAlgorithm' --output text)"
echo "INSTANCE_PROFILE=$(aws ec2 describe-iam-instance-profile-associations --filters Name=instance-id,Values=$INSTANCE --query 'IamInstanceProfileAssociations[0].[IamInstanceProfile.Arn,State]' --output text)"
echo "ROLE_POLICIES=$(aws iam list-role-policies --role-name $ROLE --query PolicyNames --output text)"
echo "----- END -----"
```

---

## What to paste back to Copilot

Paste everything between the two `-----` lines from **Block 9**. It contains only names and URLs, no secrets. Also paste any red error text from Blocks 2–8.

**What happens next**
- I add `INBOUND_MAIL_*` to `/etc/mcnutt-legacy/legacy.env`. These are configuration, not secrets, and the server authenticates with its instance role.
- I check that the server can read the queue and the bucket.
- I send a test message and confirm it appears in **Imports › Email**.

**Notes**
- **Addresses** are created for you in **Imports › Email**, one per privacy scope you can file to, for example `robert+mcnutt+family@legacy.mcnutt.cloud`. Mail to any other address on the domain is dropped.
- **Held mail.** Your own email address is accepted from the start. Mail from other senders, or mail that fails DMARC (or fails both SPF and DKIM), is **held**. Use "It's genuine" to release it and, optionally, to always accept that sender. Mail that SES's virus scan flags is dropped.
- **Size limit.** SES accepts messages up to 40 MB. Attachments are stored up to the vault limit (25 MB each). Formats the vault does not accept (for example `.docx`) are listed but not stored.
- **Cost.** About $0.10 per 1,000 messages plus $0.09 per 1,000 incoming 256 KB chunks for SES receiving, $1/month for the KMS key, and pennies for S3, SNS and SQS.
- **To undo**, in this order:
  1. Delete the receipt rule: `aws ses delete-receipt-rule --rule-set-name <set> --rule-name mcnutt-legacy-inbound`.
  2. Remove the MX and DKIM records.
  3. Delete the role policy `mcnutt-legacy-inbound`.
  4. Delete the queue, the topic, the bucket and the key.
