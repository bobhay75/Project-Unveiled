# Proof-stage hosting recovery (NC-BWN-1597)

## Verified support finding (2026-12-25)

Namecheap Hosting Support confirmed account ownership and identified the Passenger startup file for the isolated staging application as mode `0600`; it recommended `0644` followed by an application restart. Support also noted a possible conflict between the root and staging `.htaccess` files. This is a provider-reported diagnosis, not evidence of a successful repair. The production proof-stage route has not been validated by this change.

## Safe staging-only procedure

1. In cPanel File Manager, locate `/home/bobsome1/apps/trustworthy-proof-stage/passenger_wsgi.py`. Confirm this is the application startup wrapper and not a credential/configuration file, and that it contains no embedded secrets. Keep all actual secrets and private configuration outside the public document root with their existing restrictive permissions.
2. Record the original permission and confirm the file is a regular file owned by the application account. If using cPanel Terminal, run `stat -c '%a %U %F' /home/bobsome1/apps/trustworthy-proof-stage/passenger_wsgi.py` and check the result before making a change.
3. Apply `0644` to this one startup wrapper only, using File Manager's Change Permissions dialog or `chmod 0644 /home/bobsome1/apps/trustworthy-proof-stage/passenger_wsgi.py`. Never apply recursive chmod. Recheck the mode and restart only the staging app in Setup Python App.
4. Request `https://bobsome1.com/proof-stage/` with a normal browser and record the status, final URL, timestamp and visible result. A response from an unrelated page, redirect, or error page is not a pass. Do not send private research inputs or make paid API calls for this route check.
5. If HTTP 404 persists, provide Namecheap ticket NC-BWN-1597 with the sanitized result and ask for a staging-specific Passenger mapping/rewrite correction. Do not rename or disable the entire `public_html/.htaccess` on the live site as a first-line test: it may protect unrelated services and checkout routes. Request a staging-only test or an approved, reversible maintenance window if root changes are unavoidable.

## Acceptance and rollback

A pass requires the actual staging route to load the intended application after the restart; document what was verified, and keep live provider and payment claims separate. Also recheck the site's homepage, store and services for unintended impact. If the permission change introduces an adverse effect, restore the recorded original mode and restart the same isolated staging app. Do not change PayPal, API billing, credentials, or the existing production deployment policy as part of this procedure.
