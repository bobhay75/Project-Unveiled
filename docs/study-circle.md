# Project Unveiled Study Circle (pilot)
A review candidate, not a live offer. The complete public reader is free. Proposed identical-access monthly contributions are $9, $19, $33 (USD). No group sessions promised yet. Never equate group membership to speculative retail value. No live payments or API purchases authorized by these changes.

## Activate only in a protected development environment
1. Start from PR #62's verified-book checkout branch; do not displace existing PayPal flows. Use PHP 8.1+ with PDO SQLite, cURL and mbstring. Create a 0700 private directory outside public_html and the repository; copy docs/members-config.example.php outside both, chmod 0600. Supply absolute BOBSOME1-independent PU_MEMBERS_CONFIG in Apache/PHP and CLI. Store all secrets privately. A separate protected HTTPS test hostname must have cPanel Directory Privacy and a vhost/root rewrite policy permitting that hostname (the production root .htaccess redirects other hosts). Verify sandbox host authorization before enabling.
2. In the authorized merchant's PayPal Sandbox create one product and three ACTIVE billing plans with one unlimited REGULAR monthly cycle, prices 9.00 / 19.00 / 33.00 USD, no setup fees, no trial, no taxes and no quantity changes. Configure exact plan IDs and seller sandbox credentials. Set origin and enabled true only on protected sandbox. No PayPal cards are collected. The server creates a subscription, stores its ID against the signed-in member, and verifies ACTIVE status, plan ID, custom_id, amount, dates, and a matching COMPLETED transaction before each member request. No client-side return is accepted as payment. No webhook is required for the pilot: verification is on demand; provider unavailability denies access. Verify actual refund/reversal behaviour in sandbox before live. Cancel immediately ends pilot access, a policy requiring owner review before launch; users can also cancel directly at PayPal. No refund guarantee is advertised.
3. Configure a separate OpenAI project key with a provider budget/alerts and an approved model only if owner accepts usage cost. No key means no AI API calls. The companion is a bounded chapter Q&A (not an impersonation or a trained clone), with per-user 3/day and default shared 20/day attempt limits, max 100/day in this pilot, output max 600 tokens. Only a chapter excerpt and submitted question are sent; response and question are not stored by the site. store=false is not a guarantee of provider zero retention. Do not include sensitive data. 
4. Execute php tests/members/contract.php, full Site safety, and a browser test on authorized sandbox: register, log out/in, recover, verify unpaid denial, approve synthetic buyer payment, verify active member, post pending reflection, moderate via php scripts/member-moderate.php list/approve ID, confirm second member sees only approved posts, test malicious text rendered inert, AI response source links/limits, cancel, failed/expired/refunded payment denial, wrong-plan and account isolation. Test provider outage, aborted approval, ambiguous request, and mobile keyboard accessibility. If any live provider behavior differs, hold release.
5. First pilot is capped at 1,000 accounts and 10,000 posts. Owner moderation CLI is private; install PHP CLI access outside public_html. Before public launch, add owner-operated account deletion/data-retention workflow, audit of private backups, a durable subscription event/reconciliation ledger with verified PayPal webhooks, seller refunds/support process, renewal/support communications, and a reviewed cancellation/access policy. Stale checkout or cancelled account re-enrollment needs owner reconciliation; never create a second subscription to bypass this.
6. Run full site deployment review. No production changes by merging or uploading until separately authorized, and do not switch to live merely because tests pass.

## Read-only sandbox acceptance command
On the authorized protected PHP host, run from the private checkout (not public_html). Set `PU_MEMBERS_CONFIG` to the absolute private config path in the host shell or securely provisioned environment, never in repository content, chat, or a command that displays credentials.

```sh
php scripts/member-sandbox-acceptance.php
php scripts/member-sandbox-acceptance.php --account=pu_test_buyer --expect=unpaid
# Complete the actual sandbox buyer approval in the protected website.
php scripts/member-sandbox-acceptance.php --account=pu_test_buyer --expect=paid
# After testing cancellation or an actual sandbox refund/reversal:
php scripts/member-sandbox-acceptance.php --account=pu_test_buyer --expect=unpaid
```

The program refuses live mode before provider requests and validates each configured plan against the PayPal sandbox API. Account checks use a pre-existing test user and a read-only database query; no subscription creation, charge, cancellation, refund, or credential output occurs. Exit 0 means the specified read-only checks passed; 1 indicates a mismatch; 2 means blocked or invalid setup. Never interpret local fixtures or missing credentials as a real PayPal pass. Preserve redacted output and separately record the hosted browser flow, approval, failed checkout/recovery, payment entitlement, cancellation, refund/reversal, and renewal. Do not publish sandbox credentials, buyer identity, or transaction identifiers. Deployment remains disabled until the full acceptance gate is reviewed.


### Optional GitHub-hosted plan preflight (no hosted member or payment changes)
Use the existing Site safety checks workflow's manual dispatch on `feature/study-circle-membership-pilot`. The preflight job is skipped on ordinary PR runs. It requires the dedicated GitHub Actions environment `pu-paypal-sandbox`. Before dispatch, the repository owner must configure that environment, restrict deployments to this reviewed pilot branch, and require owner review where supported. Inspect the exact branch and workflow before granting environment access. Never place production credentials in this environment.

- Environment secrets: `PU_SANDBOX_CLIENT_ID`, `PU_SANDBOX_CLIENT_SECRET` from the authorized PayPal Sandbox REST app.
- Environment variables: `PU_SANDBOX_PLAN_9`, `PU_SANDBOX_PLAN_19`, `PU_SANDBOX_PLAN_33` — matching active USD monthly sandbox plan IDs.
- Run Site safety checks manually on the exact pilot branch and approve the protected environment job. Missing settings fail (not pass). The job generates a temporary, private mode-0600 config with sandbox mode forced and deletes it on exit. It calls the read-only plan acceptance command; it does not create plans, subscriptions, payments, refunds or member accounts.
- Successful preflight provides API/plan evidence only. It is not a hosted browser payment acceptance or permission to merge/deploy. Do not expose or transfer credentials in PR comments or chat.

## Monetization
- Public reader and free Journey -> $7 study bundle -> $9/$19/$33 membership -> $125 script service for buyers with a defined need.
- Pilot targets: 25, 100, 250 members at illustrative $15 weighted monthly contribution = $375, $1,500, $3,750 gross monthly recurring revenue (before PayPal fees, churn, refunds, hosting, AI and labor). Not forecasts.
- Track qualified landing visits, verified payments, renewals, churn, contribution mix, AI cost/member, moderation time, and actual net margin. Never count PayPal clicks as revenue.
- Start with an opt-in email and existing educational posts; test organic conversion first; use revenue to fund cost-capped AI and later weekly study calls. No ad spend without approval.
