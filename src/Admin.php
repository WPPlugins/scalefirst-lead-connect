<?php

namespace ScaleFirst\LeadConnect;

final class Admin {
	private const PAGE       = 'scalefirst-lead-connect';
	private const CAPABILITY = 'manage_options';

	public function __construct( private Registry $registry, private Salesforce $salesforce, private Queue $queue ) {}

	public function register(): void {
		add_action(
			'admin_menu',
			function (): void {
				$hook = add_menu_page( $this->name(), __( 'Lead Connect', 'scalefirst-lead-connect' ), self::CAPABILITY, self::PAGE, array( $this, 'render' ), self::asset_url( 'scalefirst-mark.png' ) );
				add_action( 'load-' . $hook, array( $this, 'handle' ) );
				add_action(
					'admin_enqueue_scripts',
					static function ( string $screen ) use ( $hook ): void {
						$root = dirname( __DIR__ );
						wp_enqueue_style(
							'sflc-menu',
							self::asset_url( 'menu.css' ),
							array(),
							(string) filemtime( $root . '/assets/menu.css' )
						);
						if ( $screen === $hook ) {
							wp_enqueue_style(
								'sflc-admin',
								self::asset_url( 'admin.css' ),
								array(),
								(string) filemtime( $root . '/assets/admin.css' )
							);
							wp_enqueue_script(
								'sflc-form-picker',
								self::asset_url( 'form-picker.js' ),
								array(),
								(string) filemtime( $root . '/assets/form-picker.js' ),
								true
							);
						}
					}
				);
			}
		);
	}

	private static function asset_url( string $file ): string {
		return plugins_url( 'assets/' . $file, dirname( __DIR__ ) . '/scalefirst-lead-connect.php' );
	}

	private function name(): string {
		return (string) apply_filters( 'sflc_product_name', __( 'ScaleFirst Lead Connect', 'scalefirst-lead-connect' ) );
	}

	private static function url( string $tab = 'setup' ): string {
		return add_query_arg(
			array(
				'page' => self::PAGE,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	private function source( string $value ): array {
		[ $key, $form ] = array_pad( explode( ':', $value, 2 ), 2, '' );
		$provider       = $this->registry->get( $key );
		if ( ! $provider || ! array_key_exists( $form, $provider->forms() ) ) {
			return array( '', '', array() );
		}
		return array( $key, $form, $provider->fields( $form ) );
	}

	private function notice( string $message, bool $error = false ): void {
		add_action(
			'admin_notices',
			static function () use ( $message, $error ): void {
				printf( '<div class="notice notice-%s"><p>%s</p></div>', $error ? 'error' : 'info', esc_html( $message ) );
			}
		);
	}

	public function handle(): void {
		if ( ! current_user_can( self::CAPABILITY ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return;
		}
		check_admin_referer( 'sflc_configure' );
		$config = get_option( 'sflc_integration', array() );
		$action = isset( $_POST['sflc_action'] ) && is_string( $_POST['sflc_action'] ) ? sanitize_key( wp_unslash( $_POST['sflc_action'] ) ) : '';
		try {
			if ( 'test' === $action ) {
				$confirmed = isset( $_POST['confirm'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['confirm'] ) );
				if ( ! $confirmed || ! $config ) {
					throw new \InvalidArgumentException();
				}
				$result  = $this->salesforce->send(
					$config,
					array(
						'last_name' => 'ScaleFirst Connection Test',
						'company'   => 'Synthetic Test Record',
					)
				);
				$message = sprintf(
					/* translators: 1: delivery status, 2: HTTP code. */
					__( 'Test result: %1$s (HTTP %2$d). Verify Lead creation in Salesforce.', 'scalefirst-lead-connect' ),
					$this->status( $result['status'] ),
					$result['http_code']
				);
				set_transient( 'sflc_test_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
				wp_safe_redirect( self::url() );
				exit;
			}
			if ( 'disable' === $action && $config ) {
				$config['active'] = false;
				update_option( 'sflc_integration', $config, false );
				$this->queue->discard_pending();
				$this->notice( __( 'Integration disabled.', 'scalefirst-lead-connect' ) );
			}
			if ( 'save' === $action ) {
				$form        = isset( $_POST['form'] ) && is_string( $_POST['form'] ) ? sanitize_text_field( wp_unslash( $_POST['form'] ) ) : '';
				$org         = isset( $_POST['org'] ) && is_string( $_POST['org'] ) ? sanitize_text_field( wp_unslash( $_POST['org'] ) ) : '';
				$environment = isset( $_POST['environment'] ) && is_string( $_POST['environment'] ) ? sanitize_key( wp_unslash( $_POST['environment'] ) ) : '';
				$captcha     = isset( $_POST['captcha'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['captcha'] ) );
				$active      = isset( $_POST['active'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['active'] ) );
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save() validates each target and source against their allowlists and sanitizes fallback text.
				$raw = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : array();
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Salesforce::import() parses inert HTML and validates the endpoint, org ID and field names. Raw markup is never rendered or stored.
				$html = isset( $_POST['html'] ) && is_string( $_POST['html'] ) ? wp_unslash( $_POST['html'] ) : '';
				$this->save( $config, compact( 'form', 'org', 'environment', 'captcha', 'active', 'raw', 'html' ) );
			}
		} catch ( \InvalidArgumentException $error ) {
			$this->notice( __( 'Check the organization ID, form, required mappings and test confirmation. CAPTCHA-required connections cannot send.', 'scalefirst-lead-connect' ), true );
		}
	}

	private ?array $draft = null;

	private function save( array $previous, array $input ): void {
		[ $provider, $form, $fields ] = $this->source( $input['form'] );
		$org                          = $input['org'];
		$environment                  = $input['environment'];
		$captcha                      = $input['captcha'];
		$active                       = $input['active'];
		$rules                        = array();
		foreach ( array_slice( $input['raw'], 0, 60 ) as $rule ) {
			if ( ! is_array( $rule ) || ! is_string( $rule['target'] ?? null ) || '' === $rule['target'] ) {
				continue;
			}
			$target   = $rule['target'];
			$source   = is_string( $rule['source'] ?? null ) ? $rule['source'] : '';
			$fallback = is_string( $rule['fallback'] ?? null ) ? sanitize_textarea_field( $rule['fallback'] ) : '';
			if ( ! Salesforce::valid_field( $target ) || isset( $rules[ $target ] ) || ( '' !== $source && ! array_key_exists( $source, $fields ) ) ) {
				throw new \InvalidArgumentException();
			}
			if ( '' !== $source || '' !== $fallback ) {
				$rules[ $target ] = compact( 'source', 'fallback' );
			}
		}
		$html = $input['html'];
		if ( '' !== trim( $html ) ) {
			$import      = Salesforce::import( $html );
			$org         = $import['org'];
			$environment = $import['environment'];
			$captcha     = $import['captcha'];
			foreach ( $import['fields'] as $target => $fallback ) {
				$rules[ $target ] ??= array(
					'source'   => '',
					'fallback' => sanitize_textarea_field( $fallback ),
				);
			}
			$active      = false;
			$this->draft = compact( 'provider', 'form', 'org', 'environment', 'captcha', 'rules', 'active' );
			$this->notice( __( 'HTML parsed. Review the imported fields and save the configuration.', 'scalefirst-lead-connect' ) );
			return;
		}
		if ( ! Salesforce::valid_org( $org ) || ! in_array( $environment, array( 'production', 'sandbox' ), true )
			|| ! $provider || ! $fields || array_diff( Salesforce::REQUIRED, array_keys( $rules ) )
			|| ( $captcha && $active ) ) {
			$this->draft = compact( 'provider', 'form', 'org', 'environment', 'captcha', 'rules', 'active' );
			throw new \InvalidArgumentException();
		}
		// Preserve the configuration version on repeated saves of identical data.
		$config = compact( 'provider', 'form', 'org', 'environment', 'captcha', 'rules', 'active' );
		if ( $config !== array_intersect_key( $previous, $config ) ) {
			$config['version'] = wp_generate_uuid4();
			update_option( 'sflc_integration', $config, false );
		}
		$this->notice( __( 'Configuration saved.', 'scalefirst-lead-connect' ) );
	}

	private function status( string $status ): string {
		$labels = array(
			'pending'    => __( 'Pending', 'scalefirst-lead-connect' ),
			'processing' => __( 'Processing', 'scalefirst-lead-connect' ),
			'delivered'  => __( 'Delivered', 'scalefirst-lead-connect' ),
			'failed'     => __( 'Failed', 'scalefirst-lead-connect' ),
			'uncertain'  => __( 'Delivery uncertain', 'scalefirst-lead-connect' ),
		);
		return $labels[ $status ] ?? $status;
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation uses an allowlisted tab.
		$tab    = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup';
		$tabs   = array(
			'setup' => __( 'Integration setup', 'scalefirst-lead-connect' ),
			'logs'  => __( 'Dashboard and logs', 'scalefirst-lead-connect' ),
			'docs'  => __( 'Documentation', 'scalefirst-lead-connect' ),
			'help'  => __( 'Help', 'scalefirst-lead-connect' ),
		);
		$tab    = isset( $tabs[ $tab ] ) ? $tab : 'setup';
		$icons  = array(
			'setup' => 'admin-settings',
			'logs'  => 'chart-bar',
			'docs'  => 'media-document',
			'help'  => 'editor-help',
		);
		$config = get_option( 'sflc_integration', array() );
		$active = ! empty( $config['active'] );
		$name   = $this->name();
		$title  = __( 'ScaleFirst Lead Connect', 'scalefirst-lead-connect' ) === $name
			? __( 'Lead Connect', 'scalefirst-lead-connect' )
			: $name;
		$state  = $active
			? __( 'Integration enabled', 'scalefirst-lead-connect' )
			: __( 'Integration disabled', 'scalefirst-lead-connect' );
		?>
		<div class="wrap sflc-app">
			<header class="sflc-hero">
				<div class="sflc-brand">
					<img class="sflc-wordmark" src="<?php echo esc_url( self::asset_url( 'scalefirst-wordmark.png' ) ); ?>" width="357" height="65" alt="">
					<div class="sflc-brand-title">
						<h1 aria-label="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $title ); ?></h1>
						<p><?php esc_html_e( 'Salesforce Web-to-Lead', 'scalefirst-lead-connect' ); ?></p>
					</div>
				</div>
				<span class="sflc-state <?php echo $active ? 'is-active' : ''; ?>"><?php echo esc_html( $state ); ?></span>
			</header>
			<nav class="sflc-nav" aria-label="<?php esc_attr_e( 'Lead Connect sections', 'scalefirst-lead-connect' ); ?>">
				<?php foreach ( $tabs as $id => $label ) : ?>
					<a href="<?php echo esc_url( self::url( $id ) ); ?>"
					<?php
					if ( $id === $tab ) {
						echo 'aria-current="page"'; }
					?>
					>
						<span class="dashicons dashicons-<?php echo esc_attr( $icons[ $id ] ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<hr class="wp-header-end">
			<div class="sflc-content">
				<?php
				if ( 'logs' === $tab ) {
					$this->logs();
				} elseif ( 'docs' === $tab ) {
					Documentation::render( self::url(), self::url( 'logs' ) );
				} elseif ( 'help' === $tab ) {
					$this->help();
				} else {
					$this->setup();
				}
				?>
			</div>
		</div>
		<?php
	}

	private function help(): void {
		?>
		<h2 class="sflc-page-title"><?php esc_html_e( 'Help', 'scalefirst-lead-connect' ); ?></h2>
		<div class="sflc-grid">
			<section class="sflc-card">
				<h3><?php esc_html_e( 'Connect your form', 'scalefirst-lead-connect' ); ?></h3>
				<p><?php esc_html_e( 'Find the setup steps for your form builder and check which Salesforce fields you need to map.', 'scalefirst-lead-connect' ); ?></p>
				<a class="button" href="<?php echo esc_url( self::url( 'docs' ) ); ?>"><?php esc_html_e( 'Open documentation', 'scalefirst-lead-connect' ); ?></a>
			</section>
			<section class="sflc-card">
				<h3><?php esc_html_e( 'Check pending submissions', 'scalefirst-lead-connect' ); ?></h3>
				<p><?php esc_html_e( 'WordPress Cron processes the delivery queue. If it runs infrequently or is disabled, run due events through WP-CLI on a server schedule.', 'scalefirst-lead-connect' ); ?></p>
				<a class="button" href="<?php echo esc_url( self::url( 'logs' ) ); ?>"><?php esc_html_e( 'Open dashboard and logs', 'scalefirst-lead-connect' ); ?></a>
			</section>
		</div>
		<?php
	}

	private function setup(): void {
		$saved   = get_option( 'sflc_integration', array() );
		$config  = $this->draft ?? $saved;
		$current = ( $config['provider'] ?? '' ) . ':' . ( $config['form'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only form discovery. source() checks the form against its registered provider.
		$selection               = isset( $_GET['source'] ) && is_string( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : $current;
		[ $key, $form, $fields ] = $this->source( $selection );
		if ( $selection !== $current ) {
			$config['rules']  = array();
			$config['active'] = false;
		}
		$result = get_transient( 'sflc_test_' . get_current_user_id() );
		if ( is_string( $result ) ) {
			delete_transient( 'sflc_test_' . get_current_user_id() );
			echo '<div class="notice notice-info inline"><p>' . esc_html( $result ) . '</p></div>';
		}
		?>
		<h2 class="sflc-page-title"><?php esc_html_e( 'Integration setup', 'scalefirst-lead-connect' ); ?></h2>
		<section class="sflc-card">
			<h3 id="sflc-form-picker-title"><?php esc_html_e( 'Choose an existing form', 'scalefirst-lead-connect' ); ?></h3>
			<form method="get" class="sflc-form-picker">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<div class="sflc-field sflc-picker-fallback">
					<label for="sflc-source"><?php esc_html_e( 'Existing form', 'scalefirst-lead-connect' ); ?></label>
					<select id="sflc-source" name="source" required>
						<option value=""><?php esc_html_e( 'Select a form', 'scalefirst-lead-connect' ); ?></option>
						<?php foreach ( $this->registry->all() as $provider ) : ?>
							<optgroup label="<?php echo esc_attr( $provider->label() ); ?>">
							<?php foreach ( $provider->forms() as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $provider->key() . ':' . $id ); ?>" <?php selected( $selection, $provider->key() . ':' . $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="sflc-picker" hidden>
					<div class="sflc-picker-search">
						<label for="sflc-form-search"><?php esc_html_e( 'Search forms', 'scalefirst-lead-connect' ); ?></label>
						<div class="sflc-picker-searchbox">
							<span class="dashicons dashicons-search" aria-hidden="true"></span>
							<input type="search" id="sflc-form-search" autocomplete="off" placeholder="<?php esc_attr_e( 'Search by form name or builder', 'scalefirst-lead-connect' ); ?>">
						</div>
					</div>
					<div class="sflc-picker-options" role="radiogroup" aria-labelledby="sflc-form-picker-title"></div>
					<div class="sflc-picker-feedback" role="status">
						<p class="sflc-picker-nomatch" hidden><?php esc_html_e( 'No forms match your search.', 'scalefirst-lead-connect' ); ?></p>
						<p class="sflc-picker-empty" hidden><?php esc_html_e( 'No forms available. Publish a form in a supported builder, then return here.', 'scalefirst-lead-connect' ); ?></p>
					</div>
				</div>
				<?php submit_button( __( 'Load fields', 'scalefirst-lead-connect' ), 'secondary', 'load_fields', false ); ?>
			</form>

		<?php if ( 'elementor' === $key && str_starts_with( $form, 'atomic.' ) ) : ?>
			<div class="sflc-callout">
			<p><?php esc_html_e( 'In the Elementor editor, add Webhook under Actions after submit for this Atomic Form. Paste the address below into Webhook URL and publish. This address is handled locally by the connector. If the form already uses an external webhook, this setup would replace it.', 'scalefirst-lead-connect' ); ?></p>
			<p><label for="sflc-atomic-url"><?php esc_html_e( 'Atomic Form webhook URL', 'scalefirst-lead-connect' ); ?></label>
				<input id="sflc-atomic-url" class="regular-text code" type="text" readonly value="<?php echo esc_attr( ElementorAtomic::WEBHOOK_URL ); ?>"></p>
			</div>
		<?php endif; ?>
		</section>

		<form method="post" class="sflc-stack" action="<?php echo esc_url( self::url() ); ?>">
			<?php wp_nonce_field( 'sflc_configure' ); ?>
			<input type="hidden" name="sflc_action" value="save">
			<input type="hidden" name="form" value="<?php echo esc_attr( $key . ':' . $form ); ?>">
			<div class="sflc-grid">
			<section class="sflc-card">
			<h3><?php esc_html_e( 'Salesforce connection', 'scalefirst-lead-connect' ); ?></h3>
			<p class="sflc-field"><label for="sflc-org"><?php esc_html_e( 'Organization ID', 'scalefirst-lead-connect' ); ?></label>
				<input id="sflc-org" name="org" value="<?php echo esc_attr( $config['org'] ?? '' ); ?>" maxlength="18"></p>
			<p class="sflc-field"><label for="sflc-environment"><?php esc_html_e( 'Environment', 'scalefirst-lead-connect' ); ?></label>
				<select id="sflc-environment" name="environment">
					<option value="production"><?php esc_html_e( 'Production', 'scalefirst-lead-connect' ); ?></option>
					<option value="sandbox" <?php selected( $config['environment'] ?? '', 'sandbox' ); ?>><?php esc_html_e( 'Sandbox', 'scalefirst-lead-connect' ); ?></option>
				</select></p>
			<p><label><input type="checkbox" name="captcha" value="yes" <?php checked( ! empty( $config['captcha'] ) ); ?>> <?php esc_html_e( 'This Salesforce connection requires CAPTCHA and cannot be activated for server-side delivery.', 'scalefirst-lead-connect' ); ?></label></p>
			</section>
			<section class="sflc-card">
			<h3><?php esc_html_e( 'Import from Salesforce', 'scalefirst-lead-connect' ); ?></h3>
			<p class="sflc-field"><label for="sflc-html"><?php esc_html_e( 'Import Salesforce-generated Web-to-Lead HTML', 'scalefirst-lead-connect' ); ?></label><br>
				<textarea id="sflc-html" name="html" class="large-text code" rows="4"></textarea></p>
			<p><?php esc_html_e( 'Saving with HTML in this box loads a draft for review. Clear the box and save again to apply the draft.', 'scalefirst-lead-connect' ); ?></p>
			</section>
			</div>
			<section class="sflc-card">
			<h3 id="sflc-mapping-title"><?php esc_html_e( 'Field mapping', 'scalefirst-lead-connect' ); ?></h3>
			<p><?php esc_html_e( 'Use a static value by leaving the source blank. A fallback is used when the source is empty. Use field names and picklist values from your Salesforce HTML.', 'scalefirst-lead-connect' ); ?></p>
			<div class="sflc-table-wrap sflc-mapping" role="region" aria-labelledby="sflc-mapping-title" tabindex="0"><table class="sflc-table"><thead><tr>
				<th scope="col"><?php esc_html_e( 'Salesforce field', 'scalefirst-lead-connect' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Source field', 'scalefirst-lead-connect' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Static value or fallback', 'scalefirst-lead-connect' ); ?></th>
			</tr></thead><tbody>
			<?php
			$rules   = $config['rules'] ?? array();
			$targets = array_unique( array_merge( Salesforce::FIELDS, array_keys( $rules ) ) );
			$targets = array_merge( $targets, array_fill( 0, max( 0, min( 5, 60 - count( $targets ) ) ), '' ) );
			foreach ( $targets as $index => $target ) {
				$rule = $rules[ $target ] ?? array();
				$this->mapping_row( $index, $target, $rule, $fields, $config );
			}
			?>
			</tbody></table></div>
			</section>
			<section class="sflc-card">
			<h3><?php esc_html_e( 'Activation', 'scalefirst-lead-connect' ); ?></h3>
			<p><label><input type="checkbox" name="active" value="yes" <?php checked( ! empty( $config['active'] ) ); ?>> <?php esc_html_e( 'Send mapped fields from this form to the configured Salesforce organization.', 'scalefirst-lead-connect' ); ?></label></p>
			<?php submit_button( __( 'Save configuration', 'scalefirst-lead-connect' ), 'primary', 'submit', false ); ?>
			</section>
		</form>
		<?php if ( ! empty( $saved ) ) : ?>
			<section class="sflc-card">
			<h3><?php esc_html_e( 'Test saved connection', 'scalefirst-lead-connect' ); ?></h3>
			<p><?php esc_html_e( 'This sends a synthetic name and company to the saved connection. It may create a Lead in that organization. To test form mappings, submit the actual form in your sandbox.', 'scalefirst-lead-connect' ); ?></p>
			<form method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'sflc_configure' ); ?>
				<input type="hidden" name="sflc_action" value="test">
				<label><input type="checkbox" name="confirm" value="yes" required> <?php esc_html_e( 'I confirm this test may create a Salesforce Lead.', 'scalefirst-lead-connect' ); ?></label>
				<?php submit_button( __( 'Send test', 'scalefirst-lead-connect' ), 'secondary' ); ?>
			</form>
			<?php if ( ! empty( $saved['active'] ) ) : ?>
			<form method="post" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( 'sflc_configure' ); ?>
				<input type="hidden" name="sflc_action" value="disable">
				<?php submit_button( __( 'Disable integration and discard pending payloads', 'scalefirst-lead-connect' ), 'secondary' ); ?>
			</form>
			<?php endif; ?>
			</section>
			<?php
		endif;
	}

	private function mapping_row( int $index, string $target, array $rule, array $fields, array $config ): void {
		$standard = in_array( $target, Salesforce::FIELDS, true );
		$label    = $target ?: __( 'Custom Salesforce field ID', 'scalefirst-lead-connect' );
		if ( in_array( $target, Salesforce::REQUIRED, true ) ) {
			$label .= ' (' . __( 'required', 'scalefirst-lead-connect' ) . ')';
		}
		$source = $rule['source'] ?? '';
		if ( ! isset( $config['version'] ) && '' === $source && '' !== $target && empty( $rule['fallback'] ) ) {
			foreach ( $fields as $id => $field_label ) {
				$normalized = str_replace( '-', '_', sanitize_title( $field_label ) );
				if ( in_array( $normalized, array( strtolower( $target ), 'your_' . strtolower( $target ) ), true ) ) {
					$source = (string) $id;
					break;
				}
			}
		}
		?>
		<tr><th scope="row">
			<?php if ( $standard ) : ?>
				<?php echo esc_html( $label ); ?>
				<input type="hidden" name="rules[<?php echo esc_attr( (string) $index ); ?>][target]" value="<?php echo esc_attr( $target ); ?>">
			<?php else : ?>
				<input type="text" aria-label="<?php echo esc_attr( $label ); ?>" placeholder="00N…" name="rules[<?php echo esc_attr( (string) $index ); ?>][target]" value="<?php echo esc_attr( $target ); ?>">
			<?php endif; ?>
			</th><td>
			<select aria-label="<?php echo esc_attr( $label . ' — ' . __( 'Source', 'scalefirst-lead-connect' ) ); ?>" name="rules[<?php echo esc_attr( (string) $index ); ?>][source]">
				<option value=""><?php esc_html_e( 'None', 'scalefirst-lead-connect' ); ?></option>
				<?php foreach ( $fields as $id => $field_label ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $source, (string) $id ); ?>><?php echo esc_html( $field_label ); ?></option>
				<?php endforeach; ?>
			</select>
			</td><td><input type="text" aria-label="<?php echo esc_attr( $label . ' — ' . __( 'Fallback', 'scalefirst-lead-connect' ) ); ?>" name="rules[<?php echo esc_attr( (string) $index ); ?>][fallback]" value="<?php echo esc_attr( $rule['fallback'] ?? '' ); ?>"></td>
		</tr>
		<?php
	}

	private function logs(): void {
		$counts    = $this->queue->counts();
		$rows      = $this->queue->recent();
		$total     = array_sum( array_map( static fn ( $row ) => (int) $row->total, $counts ) );
		$delivered = (int) ( $counts['delivered']->total ?? 0 );
		$completed = $delivered + (int) ( $counts['failed']->total ?? 0 ) + (int) ( $counts['uncertain']->total ?? 0 );
		$metrics   = array(
			'total'     => array( __( 'Total submissions', 'scalefirst-lead-connect' ), $total, 'email-alt' ),
			'delivered' => array( $this->status( 'delivered' ), $delivered, 'yes-alt' ),
			'pending'   => array( $this->status( 'pending' ), (int) ( $counts['pending']->total ?? 0 ), 'clock' ),
			'failed'    => array( $this->status( 'failed' ), (int) ( $counts['failed']->total ?? 0 ), 'warning' ),
		);
		?>
		<h2 class="sflc-page-title"><?php esc_html_e( 'Delivery activity', 'scalefirst-lead-connect' ); ?></h2>
		<dl class="sflc-metrics">
			<?php foreach ( $metrics as $key => [ $label, $value, $icon ] ) : ?>
				<div class="sflc-metric sflc-metric--<?php echo esc_attr( $key ); ?>">
					<dt><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $value ) ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<dl class="sflc-summary">
			<?php foreach ( array( 'processing', 'uncertain' ) as $status ) : ?>
				<div><dt><?php echo esc_html( $this->status( $status ) ); ?></dt><dd><?php echo esc_html( number_format_i18n( (int) ( $counts[ $status ]->total ?? 0 ) ) ); ?></dd></div>
			<?php endforeach; ?>
			<?php if ( $completed ) : ?>
				<div><dt><?php esc_html_e( 'HTTP delivery rate (completed jobs)', 'scalefirst-lead-connect' ); ?></dt><dd><?php echo esc_html( number_format_i18n( 100 * $delivered / $completed, 1 ) . '%' ); ?></dd></div>
			<?php endif; ?>
		</dl>

		<section class="sflc-card">
			<h3 id="sflc-delivery-title"><?php esc_html_e( 'Recent submissions', 'scalefirst-lead-connect' ); ?></h3>
			<p><?php esc_html_e( 'Delivered means Salesforce returned HTTP 2xx. Check Salesforce to confirm that a Lead exists.', 'scalefirst-lead-connect' ); ?></p>
			<?php if ( ! $rows ) : ?>
				<div class="sflc-empty">
					<span class="dashicons dashicons-email" aria-hidden="true"></span>
					<strong><?php esc_html_e( 'No delivery activity yet', 'scalefirst-lead-connect' ); ?></strong>
					<p><?php esc_html_e( 'Submissions from your enabled integration will appear here.', 'scalefirst-lead-connect' ); ?></p>
					<a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Open integration setup', 'scalefirst-lead-connect' ); ?></a>
				</div>
			<?php else : ?>
				<div class="sflc-table-wrap" role="region" aria-labelledby="sflc-delivery-title" tabindex="0">
					<table class="sflc-table"><thead><tr>
					<?php
					foreach ( array(
						__( 'Time (UTC)', 'scalefirst-lead-connect' ),
						__( 'Builder', 'scalefirst-lead-connect' ),
						__( 'Form ID', 'scalefirst-lead-connect' ),
						__( 'Configuration', 'scalefirst-lead-connect' ),
						__( 'Status', 'scalefirst-lead-connect' ),
						__( 'HTTP', 'scalefirst-lead-connect' ),
						__( 'Error', 'scalefirst-lead-connect' ),
						__( 'Duration (ms)', 'scalefirst-lead-connect' ),
					) as $column ) :
						?>
						<th scope="col"><?php echo esc_html( $column ); ?></th>
					<?php endforeach; ?>
					</tr></thead><tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
						<?php foreach ( $row as $column => $value ) : ?>
							<td>
								<?php if ( 'status' === $column ) : ?>
									<span class="sflc-pill sflc-pill--<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $this->status( $value ) ); ?></span>
								<?php elseif ( 'config_version' === $column && strlen( $value ) > 8 ) : ?>
									<abbr title="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( substr( $value, 0, 8 ) ); ?></abbr>
								<?php else : ?>
									<?php echo esc_html( '' === $value ? '—' : (string) $value ); ?>
								<?php endif; ?>
							</td>
						<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}
}
