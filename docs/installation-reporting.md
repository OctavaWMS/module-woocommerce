# Optional Izprati installation reporting

Enabled only by an administrator under Settings > Izprati reporting. The checkbox is off on a fresh installation. Contact email is optional and explicitly submitted. Registering a site never creates a person, password, membership or subscription, and does not link to an existing customer by domain/email. The existing AccountPortal registration/login link is a separate explicit action.

The reporter uses the public AccountPortal version-1 WordPress installation endpoint, a locally generated site UUID and 256-bit site credential. No internal portal/n8n/service token is included. Events are persisted before sending and removed only on a matching acknowledgement. WordPress cron retries network failures with backoff. Connection events also have the delivery path described below. Manual save/retry attempts delivery immediately. Disabled reporting never participates in local shipping/inventory decisions.

Disabling clears the local contact and queued observations, then attempts a minimal withdrawal (which also covers an ambiguous first registration response). No products, orders or stock are transmitted or modified. Site-address changes disable inherited reporting; fresh consent generates a new identity so a clone cannot report as or withdraw the original site. Plugin removal cannot guarantee a network notification, and a missed heartbeat is not an uninstall.

Run composer check. The new subprocess harness exercises disabled operation, outages, malformed acknowledgements, exact retry payloads, withdrawal, re-consent and clone isolation. It uses only synthetic data and WordPress doubles. The AccountPortal repository contains the database-backed and cross-repository runner in scripts/verify-wordpress-integration.ts, plus docs/wordpress-installations.md for rollout and rollback.

Release/deployment are separate from implementation. Publish only after AccountPortal admission, the database migration, n8n receipts, a hosted privacy-policy review and controlled WordPress acceptance are approved and verified. The ZIP built from this branch is a review artifact at the existing version, not a new published release.


## First setup registration (14 November 2026)

On the Plugins page and the plugin’s own setup screen, administrators see explicit Register and share store details / Continue without reporting actions. The request is POST-only, nonce-checked and requires manage_options. Neither viewing nor declining sends a request. The choice is scoped to the current site URL; clones require fresh consent. The existing Settings reporting page remains available for later changes. Optional contact email is never prefilled. Registration immediately attempts delivery; matching acknowledgements and durable cron retries remain unchanged.

The existing Connect action discloses automatic AccountPortal registration. Only a successful 2xx connect response accepted by the credential client fires the local service-connected hook. It persists a per-site intent and queues registration, including after an earlier optional-reporting decline. It does not implicitly share admin email. The connection handler queues the observation before returning success. Queue contention retains the intent; clones cannot consume it. Existing copied/manual API keys do not silently enroll a site. A later explicit withdrawal cancels pending service registration. Successful service registration does not create a person/login or grant account access.

## Connection delivery and troubleshooting

After a successful Connect, the plugin tries to deliver the queued registration or connection at WordPress shutdown. On FastCGI it finishes the AJAX response first. On other hosts response buffering may add time. Each shutdown request has a two-second timeout. If an earlier registration or heartbeat must be acknowledged first, the plugin can make one more request for the connection. Checkout does not run this delivery path.

If delivery fails, the original event ID and timestamp remain queued. WordPress cron and later store-manager admin requests can retry due connection work. Both respect the same queue lock, acknowledgement and backoff. Keep cron enabled for unattended retries and daily observations. If cron is unavailable and nobody visits the admin after a failure, pending reports can still be delayed.

For a late alert, compare the UTC observation time with AccountPortal's receipt, outbox attempts and send time, then the n8n receipt. A gap before receipt alone does not distinguish an inactive scheduler from failed outbound HTTPS. Check Settings → Izprati reporting for pending events and the last acknowledgement, then check the host's cron run history and outbound connectivity. Never replay a delivered Telegram alert as a retry.

## Optional setup email

The setup notice and reporting settings offer a separate, default-off choice for one welcome email in Bulgarian. Supply a valid contact address manually and select the option to request it. Leaving the option clear shares no welcome permission, even if a contact is supplied. Clear the choice and save, or disable reporting, to withdraw a pending request. This takes effect when the new observation reaches AccountPortal. An email already approved for dispatch cannot be recalled.

The plugin persists the original welcomeConsentAt only while opted in. A contact or consent change replaces obsolete queued snapshots with a newer sequence. No mail is sent by WordPress. AccountPortal and the staff approval workflow handle the address and decision. Existing reporting choices are not upgraded to opt-ins. Release only after the compatible AccountPortal schema and privacy disclosure have been verified.
