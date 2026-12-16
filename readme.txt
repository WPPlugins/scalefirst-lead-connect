=== ScaleFirst Lead Connect ===
Contributors: scalefirst
Tags: salesforce, web to lead, contact form 7, wpforms, crm
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.3.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WordPress form submissions to Salesforce Web-to-Lead and track delivery.

== Description ==

Choose an existing form, map fields and queue submissions for Salesforce. Supports one connection and one integration, standard and custom fields, static values, fallback values and Salesforce HTML import.

ScaleFirst Lead Connect is an independent product. Salesforce is a trademark of Salesforce, Inc.

= External service =

When an administrator enables an integration, mapped visitor form fields and the configured Salesforce organization ID are transmitted to Salesforce Web-to-Lead via HTTPS. The confirmed connection test sends the organization ID with a synthetic name and company and may create a Lead. Salesforce stores and processes the resulting data according to the organization's configuration and Salesforce terms.

* Service: https://www.salesforce.com/
* Privacy: https://www.salesforce.com/company/privacy/
* Terms: https://www.salesforce.com/company/legal/

== Installation ==

1. Install and activate Contact Form 7, WPForms or Elementor Pro and create a form. For Elementor Pro, publish a page or template containing a classic or Atomic Form. For Atomic Forms, use Elementor and Elementor Pro 4.1 or later and add the Webhook action using the address shown in Integration setup.
2. Upload the plugin ZIP through Plugins > Add New Plugin > Upload Plugin, then activate it.
3. Open Lead Connect in the WordPress sidebar, select a form and load its fields.
4. Enter an Organization ID and environment, or import the generated Web-to-Lead HTML.
5. Map Last Name and Company plus any fields your organization requires. Save the disabled integration before attempting a sandbox test.
6. Follow the sandbox testing steps below before enabling a production connection.

== Testing on staging ==

1. Use a staging WordPress site and a Salesforce sandbox with Web-to-Lead enabled. Use synthetic data. Create a published test form with separate Last Name and Company fields.
2. In the connector's Integration setup, select the test form and click Load fields. For Elementor Atomic Forms, select the Atomic Form entry and copy the webhook URL shown there. In Elementor, add Webhook under Actions after submit, paste the URL into Webhook URL, and publish. This address is handled by WordPress on the same site. If an existing form already sends to an external webhook, use a separate form for testing.
3. Choose Sandbox, enter the sandbox Organization ID, and map `last_name`, `company` and any other required fields. Leave Activation unchecked and save the configuration.
4. Optionally use Test saved connection. Confirm that it may create a sandbox Lead, then click Send test. Search for Last Name `ScaleFirst Connection Test` and Company `Synthetic Test Record`. The connection test sends only these two fields.
5. To test the mappings, enable Activation, save, and submit the published form as a visitor using a distinctive synthetic name and company. Open Dashboard and logs. If the submission is Pending, give WP-Cron time to run or use `wp cron event run sflc_process_queue` on your staging site.
6. If the submission is Delivered, check Salesforce for the Lead and verify its mapped values. Delivered means HTTP 2xx. If the result is Delivery uncertain, check Salesforce before submitting again. Disable the integration when testing is complete.

== Frequently Asked Questions ==

= Does Delivered confirm a Lead was created? =

Delivered records an HTTP 2xx response. Verify the Lead in Salesforce. Ambiguous responses are recorded without replay to limit duplicate Leads.

= Can I use CAPTCHA-required Salesforce Web-to-Lead HTML? =

The importer flags CAPTCHA fields. The connector blocks delivery for configurations marked as requiring CAPTCHA. The WordPress site's own spam protection remains independent.

= How is personal data retained? =

The queue temporarily retains only mapped fields. The worker clears them before attempting delivery and expires pending deliveries after one hour. Cleanup depends on the scheduled worker running. Logs contain operational metadata and are normally deleted after 30 days. Deleting the plugin removes its database table and settings. Salesforce and the form builder may retain their own copies.

= What if WP-Cron is disabled or the site has little traffic? =

Schedule `wp cron event run --due-only --path=/path/to/wordpress` each minute as the site user. Monitor the cron worker and logs. A job that waits longer than one hour expires.

== Changelog ==

= 0.3.8 =
* Tightens admin input handling and documents checks that require live queries against the delivery queue.

= 0.3.7 =
* Updates the WordPress.org readme metadata and records WordPress 7.2 compatibility.

= 0.3.6 =
* Adds in-app setup and configuration guides for Contact Form 7, WPForms, and classic and Atomic Elementor Forms.

= 0.3.5 =
* Adds the ScaleFirst wordmark, sidebar icon and navy, amber and coral palette to the WordPress admin screens.

= 0.3.4 =
* Adds a searchable form picker with builder labels and keyboard selection.

= 0.3.3 =
* Refreshes the setup, delivery dashboard and help screens with a responsive WordPress admin layout.

= 0.3.2 =
* Renames the plugin to ScaleFirst Lead Connect and shortens its WordPress sidebar label to Lead Connect.

= 0.3.1 =
* Adds PHP 8.2 compatibility and tests installation on the minimum PHP version.

= 0.3.0 =
* Adds Editor V4 Atomic Forms through the local Elementor Webhook action.

= 0.2.0 =
* Adds the classic Elementor Pro Form widget adapter.

= 0.1.0 =
* Initial development release with Contact Form 7 and WPForms adapters, configuration import, mapping, asynchronous delivery and activity logs.
