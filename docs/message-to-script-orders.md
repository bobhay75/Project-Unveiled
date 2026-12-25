# Message-to-Script Starter orders

The public $125 offer collects a brief. Robert confirms the scope and delivery date in writing before sending a PayPal invoice. The agreed service includes one 60–90 second script with an opening hook, a call to action, and one revision. The private project page shows invoice status and provides a download when the script is ready.

## Private cPanel configuration

The production document root is `/home/bobsome1/public_html`. Use the approved checkout matching the deployed runtime. Create `/home/bobsome1/site-private/message-to-script` with mode `0700` and put `config.php` there with mode `0600`. When a private config already exists, preserve it and the order ledger. Configure it with the keys below. Enter credentials through a private cPanel editor.

```php
<?php
return [
    'enabled' => false,
    'mode' => 'live',
    'client_id' => '',
    'client_secret' => '',
    'seller_email' => '',
    'admin_email' => '',
    'link_key' => '',
    'private_dir' => '/home/bobsome1/site-private/message-to-script',
];
```

Use the authorized PayPal seller's REST application with permission to read invoices. Set `seller_email` to the email that appears on invoices and belongs to that PayPal profile. Generate `link_key` from 32 random bytes represented as 64 lowercase hexadecimal characters. Keep it in the private config. Replacing it revokes every active customer link. Configure the existing cPanel SMTP mailbox as documented in `DEPLOYMENT.md`. Private order files will be created beside the config. Include that directory in the private backup and retain the ledger while reconciling invoices and payments.

Keep `enabled` false until the separate sandbox and production hosting gates pass. The private status route only accepts HTTPS on the configured origin.

## Approve and fulfill an order

Set the CLI path in cPanel Terminal.

```sh
SCRIPT_ORDERS=/home/bobsome1/repositories/Project-Unveiled/scripts/message-to-script-order.php
/usr/local/bin/php -q "$SCRIPT_ORDERS" list-briefs
```

1. Read the matching brief in the protected owner inbox. Confirm the scope and delivery date with the customer.
2. In the authorized PayPal seller account, create and send an invoice to the brief's email. Set the invoice reference to `PU-SCRIPT-` followed by the full brief ID, and explicitly set the seller email on the invoice. Use one line item named `Message-to-Script Starter`, quantity 1, $125.00 USD. Keep the final amount exactly $125.00 USD, with partial payments, tips, and additional recipients disabled.
3. Register the sent invoice with the actual brief ID and PayPal invoice ID. Replace the example placeholders below. The site verifies the seller, recipient, reference, line item, and total before accepting it. PayPal sends the invoice. The site emails the status link.
4. Watch the PayPal notification or run `sync`. Once the site confirms the completed PayPal payment, it records the payment and sends customer and administrator confirmation.
5. Save the script as a UTF-8 plain-text file of at most 32 KiB outside every public root and the Git checkout, with mode `0600`. Run `publish` with its absolute private path. The site verifies the payment before releasing the file and emailing the link. The customer downloads from the HTTPS status page. The same command can publish the included revision.

```sh
/usr/local/bin/php -q "$SCRIPT_ORDERS" register BRIEF_ID PAYPAL_INVOICE_ID
/usr/local/bin/php -q "$SCRIPT_ORDERS" sync BRIEF_ID
/usr/local/bin/php -q "$SCRIPT_ORDERS" publish BRIEF_ID /absolute/private/script.txt
```

Each link has a 30-day lifetime from registration or renewal. Emails state the exact UTC expiration. If a link is expired or about to expire, verify the customer's identity through the initial correspondence and run `renew BRIEF_ID`. The command revokes the previous link and sends a replacement to the brief's saved email. Downloads recheck PayPal for a qualifying paid invoice before serving the text.

Use the command below in cPanel Cron Jobs to reconcile up to five invoices per run and deliver queued notices. Verify the account's PHP and flock paths first. Keep the log and lock under the mode-`0700` private order directory.

```cron
7,37 * * * * /usr/bin/flock -n /home/bobsome1/site-private/message-to-script/sync.lock /usr/local/bin/php -q /home/bobsome1/repositories/Project-Unveiled/scripts/message-to-script-order.php sync-all >>/home/bobsome1/site-private/message-to-script/sync.log 2>&1
```

Review cron failures. A clear SMTP rejection remains pending. An interrupted or ambiguous send stays claimed to prevent a duplicate. Check cPanel Track Delivery and wait for any in-flight process before resetting a claim. Only after confirming the message failed, run `reset-notice BRIEF_ID NOTICE` followed by `sync BRIEF_ID`. Notice names are `invite`, `paid_customer`, `paid_admin`, and `delivery`.

## Isolated acceptance test

Use a separate HTTPS staging hostname with Apache authentication on the entire site and an isolated document root. Keep production browse, intake, checkout, and email data outside the staging copy. Configure staging so it stays on its own origin. Set private config `mode` to `sandbox`, `sandbox_origin` to that HTTPS origin, `sandbox_email` to a controlled test inbox, and use an independent runtime directory and signing key. Use sandbox seller credentials and seller email. Sandbox notices go to the one configured mailbox. The PHP route rejects sandbox mode on production or without Apache's authenticated identity.

For staging CLI commands, set `BOBSOME1_SCRIPT_PUBLIC_ROOT` to the staging document root and `BOBSOME1_SCRIPT_ORDER_CONFIG` to its private config. Seed a synthetic `content-script` intake record in the sandbox private directory's `leads.json`, with that same controlled email and valid intake timestamps. The sandbox CLI reads leads from that directory. Use the sandbox PayPal buyer and seller to register and pay a $125 invoice, check both notifications in the test inbox, publish a synthetic script, and verify the status and download with the staging access link. Check pending, cancelled, wrong amount/currency, duplicate, expired-link, renewal, and refund outcomes with sandbox or synthetic fixtures as appropriate.

```sh
php tests/services/script-order-contract.php
python3 tests/services/script-order-http.py
```

The local fixtures use synthetic invoices, a synthetic mail transport and PHP with cURL execution disabled for the browser route test. Actual PayPal and SMTP acceptance depend on the protected staging test.
