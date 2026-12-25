=== Изпрати.БГ Shipping for WooCommerce ===
Contributors: tasselchof
Tags: shipping, fulfillment, labels, pickup points, couriers
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.7.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Connect WooCommerce to Изпрати.БГ for carrier rates, pickup points, order synchronization, and shipping labels.

== Description ==

Изпрати.БГ Shipping for WooCommerce connects a WooCommerce store to the Изпрати.БГ shipping platform.

Supported carriers include:

* Bulgaria: Speedy (DPD Bulgaria), Econt, BoxNow, Sameday, Pigeon Express, Europat (Европът), and Bulgarian Posts (Български пощи);
* Romania: Sameday Romania and DPD Romania;
* Greece: ELTA Courier, ACS Courier, Geniki Taxydromiki, BoxNow Greece, and Speedex;
* international and cross-border deliveries: FedEx, UPS, and DHL.

Exact carrier and service availability depends on your Изпрати.БГ account, carrier agreements, origin, destination, and enabled configuration.

Merchants can:

* connect their store securely to an existing or new Изпрати.БГ account;
* synchronize WooCommerce orders with Изпрати.БГ;
* calculate carrier delivery options during checkout;
* let customers choose supported offices and lockers;
* create and download shipping labels from WooCommerce order screens;
* use both classic order storage and WooCommerce High-Performance Order Storage (HPOS);
* use the classic checkout and WooCommerce Cart and Checkout blocks.

An active Изпрати.БГ account and applicable carrier agreements are required. Service plans and carrier charges are managed separately through Изпрати.БГ.

Documentation: https://izprati.bg/docs/
Privacy: https://izprati.bg/privacy-policy/
Terms: https://izprati.bg/terms-conditions/

== External service and data disclosure ==

This plugin relies on the hosted Изпрати.БГ shipping service. The service website is https://izprati.bg/ and its API is hosted at https://api.izprati.bg/. The plugin cannot calculate connected carrier options, synchronize orders, manage shipments, or create labels without communicating with this service.

The following data is transmitted or made available to Изпрати.БГ when the corresponding feature is used:

* When a store administrator connects the plugin or refreshes its connection, the store URL, store name, and WordPress administrator email address are sent. If an existing WooCommerce REST connection is available, a public key suffix and cryptographic signature may be sent to match that connection; the WooCommerce consumer secret is not transmitted.
* When the connected store calculates delivery options, destination locality information such as country, city, and postcode is sent together with package weight, order-value estimate, selected sender, and configured carrier identifiers.
* When automatic synchronization is enabled, or an administrator manually synchronizes an order, the connected service retrieves the WooCommerce order through the authorized WooCommerce REST connection. This can include order identifiers and status, products, quantities, prices and totals, billing and shipping names, addresses, email address, phone number, and the selected carrier office or locker.
* When an administrator manages a shipment or creates a label, shipment identifiers, parcel dimensions and weight, sender, carrier, service point, and related fulfillment instructions are sent. Generated shipping labels are returned by the service.

Communication occurs after a store administrator connects the plugin and then when storefront delivery calculation, enabled order synchronization, or an administrator-requested shipment action requires it.

Use of the service is subject to the Изпрати.БГ [Terms and Conditions](https://izprati.bg/terms-conditions/) and [Privacy Policy](https://izprati.bg/privacy-policy/).

The optional pickup-point map uses OpenStreetMap tiles from https://tile.openstreetmap.org/. Tiles are requested only when the customer opens the map. The tile server receives the customer's IP address, browser request information, and requested map area. See the [OpenStreetMap Foundation Privacy Policy](https://osmfoundation.org/wiki/Privacy_Policy) and [Tile Usage Policy](https://operations.osmfoundation.org/policies/tiles/). Leaflet JavaScript, styles, and marker images are bundled locally with the plugin.

The "Near me" action requests browser location permission. If granted, latitude and longitude are sent to the connected shipping service to find nearby pickup points. The map may also show that location.

== Installation ==

1. Install and activate the extension.
2. Go to WooCommerce > Settings > Integrations > Изпрати.БГ.
3. Select Connect to Изпрати.БГ and complete the secure account connection.
4. Configure order synchronization, carrier mapping, checkout delivery, and label settings.
5. Place a test order before enabling the integration on a live checkout.

== Frequently Asked Questions ==

= Do I need an Изпрати.БГ account? =

Yes. The extension connects WooCommerce to the Изпрати.БГ service. You also need active agreements for the carriers you use.

= Does the extension support HPOS? =

Yes. The extension declares compatibility with WooCommerce High-Performance Order Storage.

= Does it support Cart and Checkout blocks? =

Yes. The extension supports both classic checkout and WooCommerce Cart and Checkout blocks.

= Where can I get help? =

Use the support channel where you obtained the plugin: its WordPress.org support forum or the WooCommerce Marketplace support channel. General Изпрати.БГ documentation is available at https://izprati.bg/docs/.

== Changelog ==

= 1.7.5 - 2026-12-25 =
* Block label generation when a non-COD order (for example paid with "Other") still has cash on delivery waiting in Изпрати.БГ, and keep the follow-up sync when an order is switched away from cash on delivery while an import is running.
* Open the Изпрати.БГ panel with single-use login tickets from the admin buttons.

= 1.7.4 - 2026-12-23 =
* Send the connection notice as Connect finishes, even when WordPress cron is inactive. Store manager visits also retry pending connection notices when due.

= 1.7.3 - 2026-12-23 =
* Request one optional welcome email in Bulgarian with setup tips. You can change your choice in the reporting settings.

= 1.7.2 - 2026-12-21 =
* Sign in or create an Изпрати.БГ account during Connect, approve the store, and return to WooCommerce to finish shipping setup.
* If Connect fails, the plugin shows the server’s error message when available.

= 1.7.1 - 2026-12-20 =
* Stores that opt in to Quotes v2 can update prices for selected shipping options while keeping their pickup points. Other stores keep their existing checkout prices.

= 1.6.8 - 2026-12-18 =
* Fix label creation for on-hold cash on delivery orders with an automatic payment date at checkout. Conflicting amounts and confirmed payments still block new labels.

= 1.6.7 - 2026-12-17 =
* Check cash on delivery amounts before creating labels. If the shipment amount or override conflicts with the order, a warning explains what to check.
* Sync changes to COD totals and items even when an order was just saved.
* Exclude orders with failed label creation from the combined print batch.

= 1.6.6 - 2026-11-14 =
* Added a clear first-setup store registration choice with automatic delivery after consent; continuing without optional reporting remains available. Successful service connections also register the store automatically after the disclosed connection step.

= 1.6.5 - 2026-11-13 =
* Corrected the optional installation reporting privacy link to the published Изпрати.БГ privacy policy.

= 1.6.4 - 2026-11-13 =
* Added optional installation reporting to AccountPortal with explicit consent, durable retries, withdrawal and clone isolation. Shipping remains independent of reporting.

= 1.6.3 - 2026-10-09 =

* Bundled Leaflet locally and documented optional OpenStreetMap tile and browser-location use.
* Made checkout attribution an explicit merchant opt-in that is disabled by default.
* Corrected WordPress.org compatibility metadata and translation packaging.
* Verified compatibility metadata against WooCommerce 11.2.
* Aligned the text domain and package directory with the requested izprati-bulgaria-shipping slug.

= 1.6.2 - 2026-10-07 =

* Added the external-service and data-transfer disclosure required for WordPress.org publication.
* Added channel-neutral support guidance and WordPress.org publication packaging safeguards.

= 1.6.1 - 2026-10-02 =

* Fixed QIT security findings for request sanitization, output handling, prepared SQL, label file paths, and catalog loading.
* Added WordPress and WooCommerce tested-version headers required by Marketplace validation.

= 1.6.0 - 2026-10-02 =

* Added Изпрати.БГ Marketplace branding and first-run connection defaults.
* Added explicit HPOS and Cart and Checkout blocks compatibility declarations.
* Changed the extension license to GPL-2.0-or-later.
* Added Marketplace-ready packaging and version validation.

== Optional installation reporting ==

A separate unchecked option lets you request one setup email in Bulgarian. Enter your contact address and select the option. AccountPortal receives your choice and its timestamp. Staff review a masked address in Telegram through n8n. Only after approval does the mail service receive the address to send the email. You can clear the option in reporting settings to withdraw a pending request once the change reaches AccountPortal. Sharing an address alone does not request the email.

Settings > Izprati reporting provides an optional, unchecked installation-reporting choice. No report is sent before an administrator opts in. All local features remain available without reporting.

When Connect returns a short-lived account approval ticket, your browser submits it to https://account.izprati.bg/woocommerce/connect. Sign in or create an account and approve this store. During approval the plugin makes only the SHA-256 hash of the ticket publicly readable at the store's home URL with ?octavawms_link_proof=1 for up to 15 minutes. On return the plugin verifies the ticket with https://account.izprati.bg/api/v1/woocommerce-link-status. Shipping credentials are saved independently. Resume pending approval from the integration screen or select Connect again if it expires.

On the first Plugins/setup-screen visit, administrators can register and share store details or continue without reporting. No contact email is preselected. This choice is remembered per site, and a copied site must make a fresh choice. The Connect to OctavaWMS action also discloses service registration: a successful authenticated connection durably queues registration even if optional reporting was previously declined. Failed connections and manually copied API keys do not enroll the store. The plugin attempts delivery as Connect finishes. WordPress cron and later store-manager admin visits retry pending connection reports when due. When enabled, the plugin sends the site URL, store name, an optional administrator-supplied contact email, software versions (plugin, WordPress, WooCommerce and PHP), locale, store country/currency, connection state, consent version/time, and event identifiers/times to https://account.tagontrack.app/api/v1/wordpress-installations. It reports after opt-in, on connection/version changes, and approximately daily when WordPress cron runs. No orders, products, credentials for shipping, passwords or customer records are included.

AccountPortal records an unverified site observation and may notify internal staff through n8n. Reporting does not create a login, subscription, marketing consent, or access to an existing customer account. Account creation is a separate explicit flow. Disabling stops observations, removes queued reports and the local contact email, and attempts a minimal withdrawal notice. A silent site cannot be confirmed as uninstalled. Existing observations are subject to the service privacy policy.

Service: https://account.tagontrack.app/
Privacy: https://izprati.bg/privacy-policy/
Terms: https://tagontrack.app/terms
