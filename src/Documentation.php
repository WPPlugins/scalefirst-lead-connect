<?php
/**
 * In-app documentation for the Lead Connect integration.
 *
 * @package ScaleFirst\LeadConnect
 */

namespace ScaleFirst\LeadConnect;

final class Documentation {
	public static function render( string $setup_url, string $logs_url ): void {
		$sections = array(
			'sflc-docs-start'      => __( 'Getting started', 'scalefirst-lead-connect' ),
			'sflc-docs-cf7'        => __( 'Contact Form 7', 'scalefirst-lead-connect' ),
			'sflc-docs-wpforms'    => __( 'WPForms', 'scalefirst-lead-connect' ),
			'sflc-docs-elementor'  => __( 'Elementor Pro Forms', 'scalefirst-lead-connect' ),
			'sflc-docs-atomic'     => __( 'Elementor Atomic Forms', 'scalefirst-lead-connect' ),
			'sflc-docs-salesforce' => __( 'Salesforce configuration', 'scalefirst-lead-connect' ),
			'sflc-docs-test'       => __( 'Test delivery', 'scalefirst-lead-connect' ),
		);
		?>
		<h2 class="sflc-page-title"><?php esc_html_e( 'Documentation', 'scalefirst-lead-connect' ); ?></h2>
		<nav class="sflc-docs-index" aria-label="<?php esc_attr_e( 'On this page', 'scalefirst-lead-connect' ); ?>">
			<?php foreach ( $sections as $id => $label ) : ?>
				<a href="#<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>

		<section class="sflc-card sflc-docs-card" id="sflc-docs-start" aria-labelledby="sflc-docs-start-title">
			<h3 id="sflc-docs-start-title"><?php echo esc_html( $sections['sflc-docs-start'] ); ?></h3>
			<ol>
				<li><?php esc_html_e( 'Enable a supported form builder and publish a page containing the form you want to connect.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'Follow the instructions for your form builder below, then pick the form in Integration setup and click Load fields.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'Configure Salesforce Web-to-Lead, map your fields, and test with synthetic data in a sandbox before using a production connection.', 'scalefirst-lead-connect' ); ?></li>
			</ol>
			<a class="button" href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Open integration setup', 'scalefirst-lead-connect' ); ?></a>
		</section>

		<div class="sflc-grid sflc-docs-grid">
			<section class="sflc-card sflc-docs-card" id="sflc-docs-cf7" aria-labelledby="sflc-docs-cf7-title">
				<h3 id="sflc-docs-cf7-title"><?php echo esc_html( $sections['sflc-docs-cf7'] ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Create the form under Contact → Contact Forms, add it to a page, and publish the page.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'In Integration setup, choose the form labeled Contact Form 7 and load its fields. Map the available form tags to your Salesforce fields.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'Check the Mail settings and submit as a visitor. Lead Connect queues the submission after Contact Form 7 reports successful mail handling. If mail fails, fix the form’s mail configuration and test again.', 'scalefirst-lead-connect' ); ?></li>
				</ol>
			</section>
			<section class="sflc-card sflc-docs-card" id="sflc-docs-wpforms" aria-labelledby="sflc-docs-wpforms-title">
				<h3 id="sflc-docs-wpforms-title"><?php echo esc_html( $sections['sflc-docs-wpforms'] ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Create and save a form in WPForms, embed it in a page, and publish the page.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'Choose the form labeled WPForms and load its fields. Compound fields are passed as one formatted value. Use a dedicated Last Name field if you need to map the surname separately.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'Save and enable your mapping, then submit the published form as a visitor to create a test delivery.', 'scalefirst-lead-connect' ); ?></li>
				</ol>
			</section>
			<section class="sflc-card sflc-docs-card" id="sflc-docs-elementor" aria-labelledby="sflc-docs-elementor-title">
				<h3 id="sflc-docs-elementor-title"><?php echo esc_html( $sections['sflc-docs-elementor'] ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Add the classic Form widget to an Elementor Pro page or template and publish it.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'In Integration setup, find the form by its name and document. Load its fields and keep the current Actions After Submit in Elementor.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'Keep the Elementor field IDs stable after mapping. If you move or duplicate the form, select the new form and review its mappings.', 'scalefirst-lead-connect' ); ?></li>
				</ol>
			</section>
			<section class="sflc-card sflc-docs-card" id="sflc-docs-atomic" aria-labelledby="sflc-docs-atomic-title">
				<h3 id="sflc-docs-atomic-title"><?php echo esc_html( $sections['sflc-docs-atomic'] ); ?></h3>
				<ol>
					<li><?php esc_html_e( 'Use Elementor and Elementor Pro 4.1 or newer with Atomic Forms enabled. Publish the form directly on a page or template, outside Elementor Components.', 'scalefirst-lead-connect' ); ?></li>
					<li><?php esc_html_e( 'Choose the entry prefixed Atomic Form and load its fields. In Elementor, add Webhook under Actions after submit and paste this address into Webhook URL. Publish the form again.', 'scalefirst-lead-connect' ); ?></li>
				</ol>
				<p class="sflc-field">
					<label for="sflc-docs-webhook-url"><?php esc_html_e( 'Atomic Form webhook URL', 'scalefirst-lead-connect' ); ?></label>
					<input id="sflc-docs-webhook-url" class="code" type="text" readonly value="<?php echo esc_attr( ElementorAtomic::WEBHOOK_URL ); ?>">
				</p>
				<p><?php esc_html_e( 'WordPress handles this address locally. If the form already uses an external webhook, use a separate form for Lead Connect to preserve that destination.', 'scalefirst-lead-connect' ); ?></p>
			</section>
		</div>

		<section class="sflc-card sflc-docs-card" id="sflc-docs-salesforce" aria-labelledby="sflc-docs-salesforce-title">
			<h3 id="sflc-docs-salesforce-title"><?php echo esc_html( $sections['sflc-docs-salesforce'] ); ?></h3>
			<ol>
				<li><?php esc_html_e( 'In Salesforce, enable Web-to-Lead and generate HTML for the fields your organization requires. Use a sandbox for setup. Keep the connector disabled if Salesforce requires CAPTCHA.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'In Integration setup, enter your Organization ID and environment, or paste the generated HTML and click Save configuration to load a draft. Review the detected connection and fields before saving again.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'Map Last Name, Company and any other required fields. Use the field IDs and picklist values from the Salesforce HTML. Leave the source blank to use a static value, or enter a fallback for an empty source.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'Save with Activation unchecked until you are ready for a sandbox submission.', 'scalefirst-lead-connect' ); ?></li>
			</ol>
		</section>

		<section class="sflc-card sflc-docs-card" id="sflc-docs-test" aria-labelledby="sflc-docs-test-title">
			<h3 id="sflc-docs-test-title"><?php echo esc_html( $sections['sflc-docs-test'] ); ?></h3>
			<ol>
				<li><?php esc_html_e( 'Enable the sandbox integration, then submit the published form as a visitor with a distinctive synthetic name and company.', 'scalefirst-lead-connect' ); ?></li>
				<li><?php esc_html_e( 'Check Dashboard and logs. Pending means the job is waiting for WordPress Cron. Delivered means Salesforce returned HTTP 2xx. Look up the Lead in Salesforce to confirm creation and verify the mapped values.', 'scalefirst-lead-connect' ); ?></li>
			</ol>
			<a class="button" href="<?php echo esc_url( $logs_url ); ?>"><?php esc_html_e( 'Open dashboard and logs', 'scalefirst-lead-connect' ); ?></a>
		</section>
		<?php
	}
}
