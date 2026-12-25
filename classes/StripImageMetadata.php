<?php

namespace mvbplugins\stripmetadata;

if ( ! \defined( 'ABSPATH' ) ) { exit; }

/**
 * Main plugin class file.
 *
 * @package StripImageMetadata
 */
final class StripImageMetadata {

	/**
	 * Image file types to strip metadata from.
	 * Modify types with the 'wp_strip_image_metadata_image_file_types' filter hook.
	 *
	 * @var array<string>
	 */
	private array $image_file_types = [
		'image/jpg',
		'image/jpeg',
	];

	/**
	 * empty placeholder for the PHP version
	 *
	 * @var string
	 */
	private string $versionString = '';

	/**
	 * Log messages collected during the current REST request.
	 *
	 * @var array<string>
	 */
	private array $rest_log_messages = [];

	/**
	 * Initialize plugin hooks and resources.
	 *
	 * @return void
	 */
	public function init() :void {
		add_filter( 'image_strip_meta', [$this, 'control_wp_image_strip_meta'] );
		add_action( 'admin_menu', [$this, 'menu_init'] );
		add_action( 'admin_init', [$this, 'settings_init'] );
		add_action( 'admin_enqueue_scripts', [$this, 'enqueue_media_admin_script'] );
		add_action( 'rest_api_init', [$this, 'register_rest_routes'] );
		add_action( 'wp_rest_mediacat_upload', [$this, 'strip_meta_after_rest_mediacat'], 10, 2 );
		add_filter( 'wp_generate_attachment_metadata', [$this, 'strip_meta_after_generate_attachment_metadata'], 10, 3 );
		add_filter( 'bulk_actions-upload', [$this, 'register_bulk_strip_action'] );
		add_filter( 'handle_bulk_actions-upload', [$this, 'handle_bulk_strip_action'], 10, 3 );
		$this->admin_notices();
	}

	/**
	 * Preserve image metadata during WordPress image processing
	 * when metadata stripping is controlled by this plugin.
	 */
	public function control_wp_image_strip_meta( bool $strip_meta ): bool {
		$settings = $this->get_plugin_settings();

		if ( $settings['strip_active'] === 'disabled' ) {
			return $strip_meta;
		}

		return false;
	}

	/**
	 * Enqueue the JavaScript for the media list bulk action.
	 *
	 * @param string $hook_suffix Current WordPress admin page.
	 *
	 * @return void
	 */
	public function enqueue_media_admin_script( string $hook_suffix ) :void {
		if ( $hook_suffix !== 'upload.php' ) {
			return;
		}

		$script_handle = 'wp-strip-image-metadata-admin-bulk';

		wp_enqueue_script(
			$script_handle,
			WP_STRIP_IMAGE_METADATA_URL . 'src/admin-bulk.js',
			[],
			WP_STRIP_IMAGE_METADATA_VERSION,
			true
		);

		wp_localize_script(
			$script_handle,
			'wpStripImageMetadata',
			[
				'restUrl' => esc_url_raw(
					rest_url( 'wp-strip-image-metadata/v1/strip' )
				),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			]
		);
	}

	/**
	 * Register the REST API routes.
	 *
	 * @return void
	 */
	public function register_rest_routes() :void {
		register_rest_route(
			'wp-strip-image-metadata/v1',
			'/strip',
			array(
				'methods'             => \WP_REST_Server::CREATABLE, // equals to 'POST'.
				'callback'            => array(
					$this,
					'handle_rest_strip_image_metadata',
				),
				'permission_callback' => array(
					$this,
					'permission_rest_strip_image_metadata',
				),
				'args'                => array(
					'attachment_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
						'validate_callback' => static function (
							mixed $value
						) :bool {
							return is_numeric( $value ) && absint( $value ) > 0;
						},
					),
				),
			)
		);
	}

	/**
	 * Check whether the current user may process the attachment.
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return bool|\WP_Error
	 */
	public function permission_rest_strip_image_metadata( \WP_REST_Request $request ) :bool|\WP_Error {

		if ( ! current_user_can( 'manage_options' ) ) 
		{
			return new \WP_Error(
				'wp_strip_image_metadata_forbidden',
				__( 
					'You are not allowed to strip image metadata.',
					'wp-strip-image-metadata'
				),
				['status' => 403]
			);
		}

		$attachment_id = absint( $request->get_param( 'attachment_id' ) );

		if ( $attachment_id === 0 || ! current_user_can( 'edit_post', $attachment_id ) ) 
		{
			return new \WP_Error(
				'wp_strip_image_metadata_attachment_forbidden',
				__(
					'You are not allowed to modify this attachment.',
					'wp-strip-image-metadata'
				),
				['status' => 403]
			);
		}

		return true;
	}

	/**
	 * Strip metadata from one attachment.
	 *
	 * @param \WP_REST_Request $request REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_rest_strip_image_metadata( \WP_REST_Request $request ) :\WP_REST_Response|\WP_Error {
		$this->rest_log_messages = [];

		$attachment_id = absint( $request->get_param( 'attachment_id' ) );

		if ( get_post_type( $attachment_id ) !== 'attachment' || ! wp_attachment_is_image( $attachment_id ) ) {
			return new \WP_Error(
				'wp_strip_image_metadata_invalid_attachment',
				__(
					'The supplied ID is not an image attachment.',
					'wp-strip-image-metadata'
				),
				['status' => 400, 'attachment_id' => $attachment_id]
			);
		}

		$paths = $this->get_all_paths_for_image( $attachment_id );

		if ( $paths === [] ) {
			return new \WP_Error(
				'wp_strip_image_metadata_no_paths',
				__(
					'No image files were found for this attachment.',
					'wp-strip-image-metadata'
				),
				['status' => 404, 'attachment_id' => $attachment_id]
			);
		}

		$processed_paths = 0;
		$failed_paths    = 0;

		foreach ( $paths as $path ) {
			if ( ! is_file( $path ) ) {
				$this->logger( 'WP Strip Image Metadata: image file not found: ' . $path	);

				++$failed_paths;
				continue;
			}

			$success = $this->strip_image_metadata( $path );

			if ( $success ) {
				++$processed_paths;
			} else {
				// increment failed_paths only if the last message in $this->rest_log_messages does NOT contain 'skipped'
				if ( empty( $this->rest_log_messages ) || ! strpos( end( $this->rest_log_messages ), 'skipped' ) ) {
					++$failed_paths;
				} else {
					array_pop( $this->rest_log_messages );
				}
			}
		}

		$success = $failed_paths === 0;

		return new \WP_REST_Response(
			[
			'success'         => $success,
			'attachment_id'   => $attachment_id,
			'filename'        => get_the_title( $attachment_id ),
			'total_paths'     => count( $paths ),
			'processed_paths' => $processed_paths,
			'failed_paths'    => $failed_paths,
			'messages'        => $this->rest_log_messages,
			'message'         => $success
				? __(
					'The image metadata was stripped successfully including all subsizes.',
					'wp-strip-image-metadata'
				)
				: __(
					'Metadata could not be stripped from all image files.',
					'wp-strip-image-metadata'
				),
			],
			$success ? 200 : 422
		);
	}

	// ----------------------------------------------------------------------
	/**
	 * Register the submenu plugin item under WP Admin Settings.
	 *
	 * @return void
	 */
	public function menu_init() :void {
		add_options_page(
			__( 'Strip Image Metadata', 'wp-strip-image-metadata' ),
			__( 'Strip Image Metadata', 'wp-strip-image-metadata' ),
			'manage_options',
			'wp_strip_image_metadata',
			array( $this, 'plugin_settings_page' ),
		);
	}

	/**
	 * The plugin settings page contents.
	 *
	 * @return void
	 */
	public function plugin_settings_page() :void {
		$image_lib = $this->has_supported_image_library();

		$plugin_root = dirname(__DIR__);
		$pathToCopyrightFile_jpg = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.jpg';
		$pathToCopyrightFile_webp = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.webp';
		$pathToCopyrightFile_avif = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.avif';

		$extractor = new \mvbplugins\Extractors\MetadataExtractor();
		$exif_jpg = \is_file( $pathToCopyrightFile_jpg) ? $extractor->getMetadata( $pathToCopyrightFile_jpg) : [];
		$exif_webp = \is_file( $pathToCopyrightFile_webp) ? $extractor->getMetadata( $pathToCopyrightFile_webp) : [];
		$exif_avif = \is_file( $pathToCopyrightFile_avif) ? $extractor->getMetadata( $pathToCopyrightFile_avif) : [];

		$exif_to_print = ['artist', 'copyright', 'credit'];

		?>
		<div id="wp_strip_image_metadata" class="wrap">
			<h1><?php esc_html_e( 'Strip Image Metadata', 'wp-strip-image-metadata' ); ?></h1>

			<form action="options.php" method="post">
				<?php
					settings_fields( 'wp_strip_image_metadata_settings' );
					do_settings_sections( 'wp_strip_image_metadata' );
					submit_button( __( 'Save settings', 'wp-strip-image-metadata' ), 'primary' );
				?>
			</form>
			<br>
			<h1><?php esc_html_e( 'Plugin Information', 'wp-strip-image-metadata' ); ?></h1>
			<?php
			if ( ! empty($image_lib) ) {
				echo esc_html(
					sprintf(
					/* translators: %s is the image processing library name and version active on the site */
						__( 'Compatible image processing library active: %s. PHP-Library is: %s', 'wp-strip-image-metadata' ),
						$image_lib . ' ' . phpversion( $image_lib ), $this->versionString
					)
				);
				$this->image_file_types = array_unique( $this->image_file_types );
				$formats = implode_all(', ', $this->image_file_types);
				$formats = str_replace( 'image/', '', $formats );
				$formats = strtoupper( $formats );
				?>
				<br>
				<?php
				esc_html_e( 'Supported image formats: ', 'wp-strip-image-metadata' );
				/* translators: The $formats string is a list of supported image formats and therefore not to translate. */
				echo esc_html( $formats );
				
			} else {
				esc_html_e( 'WP Strip Image Metadata: compatible image processing library not found. This plugin requires the "Imagick" or "Gmagick" PHP extension to function - please ask your webhost or system administrator if either can be enabled.', 'wp-strip-image-metadata' );
			}
			?>

			<h2><?php esc_html_e( 'Copyright Information of available Files', 'wp-strip-image-metadata' ); ?></h2>
			<h4><?php esc_html_e( '- in copyright.jpg', 'wp-strip-image-metadata' ); ?></h4>

			<p>
			<?php
			if ( \is_file( $pathToCopyrightFile_jpg) ) {
				echo \esc_attr( 'Path: ' . $pathToCopyrightFile_jpg);
			} else {
				esc_html_e( 'File copyright.jpg not found', 'wp-strip-image-metadata' );
			}
			?>
			</p>

			<?php
			foreach ( $exif_to_print as $key) {
				if (\key_exists($key, $exif_jpg)) {
					?><p><?php echo esc_attr( $key . ' : ' . $exif_jpg[$key] ); ?></p><?php
				}
			};
			?>

			<h4><?php esc_html_e( '- in copyright.webp', 'wp-strip-image-metadata' ); ?></h4>

			<p>
			<?php
			if ( \is_file( $pathToCopyrightFile_webp ) ) {
				echo \esc_attr( 'Path: ' . $pathToCopyrightFile_webp );
			} else {
				esc_html_e( 'File copyright.jpg not found', 'wp-strip-image-metadata' );
			}
			?>
			</p>

			<?php
			foreach ( $exif_to_print as $key) {
				if (\key_exists($key, $exif_webp)) {
					?><p><?php echo esc_attr( $key . ' : ' . $exif_webp[$key] ); ?></p><?php
				}
			};
			?>

			<h4><?php esc_html_e( '- in copyright.avif', 'wp-strip-image-metadata' ); ?></h4>

			<p>
			<?php
			if ( \is_file( $pathToCopyrightFile_avif) ) {
				echo \esc_attr( 'Path: ' . $pathToCopyrightFile_avif);
			} else {
				esc_html_e( 'File copyright.avif not found', 'wp-strip-image-metadata' );
			}
			?>
			</p>

			<?php
			foreach ( $exif_to_print as $key) {
				if (\key_exists($key, $exif_avif)) {
					?><p><?php echo esc_attr( $key . ' : ' . $exif_avif[$key] ); ?></p><?php
				}
			};
			?>

		</div>
		<?php
	}

	/**
	 * Register the plugin settings.
	 *
	 * @return void
	 */
	public function settings_init() :void {
		$args = array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_settings' ),
			'show_in_rest'      => false,
		);

		add_settings_section(
			'wp_strip_image_metadata_settings_section',
			__( 'Plugin Settings', 'wp-strip-image-metadata' ),
			array( $this, 'settings_section_text' ),
			'wp_strip_image_metadata',
		);

		add_settings_field(
			'wp_strip_image_metadata_setting_strip_active',
			__( 'Image Metadata Stripping', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['strip_active'],
		);

		add_settings_field(
			'wp_strip_image_metadata_setting_preserve_icc',
			__( 'Preserve ICC Color Profile', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['preserve_icc'],
		);

		add_settings_field(
			'wp_strip_image_metadata_setting_preserve_orientation',
			__( 'Preserve Image Orientation', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['preserve_orientation'],
		);
		
		add_settings_field(
			'wp_strip_image_metadata_setting_sizelimit',
			__( 'Set Size Limit', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['sizelimit'],
		);
		
		add_settings_field(
			'wp_strip_image_metadata_setting_set_copyright',
			__( 'Set / Keep Copyright', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['set_copyright'],
		);

		add_settings_field(
			'wp_strip_image_metadata_setting_logging',
			__( 'Log Errors', 'wp-strip-image-metadata' ),
			array( $this, 'setting_output' ),
			'wp_strip_image_metadata',
			'wp_strip_image_metadata_settings_section',
			['logging'],
		);

		register_setting( 'wp_strip_image_metadata_settings', 'wp_strip_image_metadata_settings', $args );
	}

	/**
	 * The default plugin settings option values.
	 *
	 * @return array<string, int|string>
	 */
	public function default_plugin_settings() :array {
		return array(
			'strip_active'         => 'disabled',
			'preserve_icc'         => 'disabled',
			'preserve_orientation' => 'disabled',
			'logging'              => 'disabled',
			'sizelimit'            => 10000,
			'set_copyright'        => 'disabled', // keep or event set copyright if not set
		);
	}

	/**
	 * Set the default plugin settings option.
	 *
	 * @return void
	 */
	public function set_default_plugin_settings() :void {
		update_option(
			'wp_strip_image_metadata_settings',
			$this->default_plugin_settings(),
			false,
		);
	}

	/**
	 * Retrieves the plugin settings option value. Sets the option if it doesn't exist.
	 *
	 * @return array<string, int|string>
	 */
	public function get_plugin_settings() :array {
		$settings = get_option( 'wp_strip_image_metadata_settings' );

		if ( empty( $settings ) ) {
			$this->set_default_plugin_settings();
			return $this->default_plugin_settings();
		}

		return $settings;
	}

	/**
	 * Sanitize the user input settings.
	 *
	 * @param array<string, int|string> $input Received settings to sanitize.
	 *
	 * @return array<string, int|string> Sanitized settings saved.
	 */
	public function sanitize_settings( array $input ) :array {
		return array(
			'strip_active'         => $input['strip_active'] === 'disabled' ? 'disabled' : 'enabled',
			'preserve_icc'         => $input['preserve_icc'] === 'disabled' ? 'disabled' : 'enabled',
			'preserve_orientation' => $input['preserve_orientation'] === 'disabled' ? 'disabled' : 'enabled',
			'logging'              => $input['logging'] === 'disabled' ? 'disabled' : 'enabled',
			'sizelimit'            => $input['sizelimit'],
			'set_copyright'        => $input['set_copyright'] === 'disabled' ? 'disabled' : 'enabled',
		);
	}

	/**
	 * Plugin settings section text output.
	 *
	 * @return string
	 */
	public function settings_section_text() :string {
		return '';
	}

	/**
	 * Settings field callback.
	 *
	 * @param array<int,string> $setting The setting to output HTML for.
	 *
	 * @return void
	 */
	public function setting_output( array $setting ) :void {
		$settings      = $this->get_plugin_settings();
		$setting_value = $settings[ $setting[0] ];

		if ( $setting[0] !== 'sizelimit') {
			// Radio button options.
			$items = array( 'enabled', 'disabled' );

			foreach ( $items as $item ) {
				?>
					<label>
						<input
							type="radio"
							<?php echo esc_attr( checked( $setting_value, $item, false ) ); ?>
							value="<?php echo esc_attr( $item ); ?>"
							name="<?php echo esc_attr( 'wp_strip_image_metadata_settings[' . $setting[0] . ']' ); ?>"
						/>
						<?php
						if ( $item === 'enabled' ) {
							esc_html_e( 'Enabled', 'wp-strip-image-metadata' );
						} else {
							esc_html_e( 'Disabled', 'wp-strip-image-metadata' );
						}
						?>
					</label>
					<br>
				<?php
			}
		} else {
			// output the number input for sizelimit.
			?>
			<input type="number" min="0" max="10000" step="1" 
				name="<?php echo esc_attr( 'wp_strip_image_metadata_settings[' . $setting[0] . ']' ); ?>"
				id="<?php echo esc_attr( 'wp_strip_image_metadata_settings[' . $setting[0] . ']' ); ?>" 
				value="<?php echo esc_attr( (string)$setting_value ); ?>">
			<label>Min: 0, Max: 10000. <?php esc_html_e('Set the Maximum Width of Image for Stripping Metadata. 0 means stripping no image at all. 10000 means stripping all images','wp-strip-image-metadata' );?>.</label>
			<?php
		}
	}

	// ---------------------------------------------------------------------
	/**
	 * Add hooks for various admin notices.
	 *
	 * @return void
	 */
	public function admin_notices() :void {
		$settings = $this->get_plugin_settings();

		// If no supported image processing libraries are found, show an admin notice and bail.
		if ( $this->has_supported_image_library() === '' ) {
			add_action(
				'admin_notices',
				function () {
					?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'WP Strip Image Metadata: compatible image processing library not found. This plugin requires the "Imagick" or "Gmagick" PHP extension to function - please ask your webhost or system administrator if either can be enabled.', 'wp-strip-image-metadata' ); ?></p>
				</div>
					<?php
				}
			);

			return;
		}

		// On the Media upload page, show a notice when the image metadata stripping setting is disabled.
		if ( $settings['strip_active'] === 'disabled' ) {
			add_action(
				'load-upload.php',
				function () {
					add_action(
						'admin_notices',
						function () {
							?>
					<div class="notice notice-warning is-dismissible">
						<p><?php esc_html_e( 'WP Strip Image Metadata: stripping is currently disabled.', 'wp-strip-image-metadata' ); ?></p>
					</div>
							<?php
						}
					);
				}
			);
		}

		// When viewing an attachment details page, show image EXIF data in an admin notice.
		add_action(
			'load-post.php',
			function () use ( $settings ) {
				$post     = isset( $_GET['post'] ) ? intval( $_GET['post'] ) : 0;
				$is_image = wp_attachment_is_image( $post );
				$mime = \get_post_mime_type( $post );
				$pathToOriginalImage = wp_get_original_image_path( $post );
				$exif = [];
				$allSubsizesExif = [];
				$paths = [];
				$paths = array_merge( $paths, $this->get_all_paths_for_image( $post ) );

				// single stripping for image if button was clicked
				// check the nonce before. Just not in if() for readability.
				if ( isset( $_GET['wp_nonce'] ) ) {
					$checkNonce = \wp_verify_nonce( $_GET['wp_nonce'], 'strip_meta_button' . $_GET['action'] . $_GET['post']) === 1;
				} else {
					$checkNonce = false;
				}

				if (isset( $_POST['strip_meta_button']) && $settings['strip_active'] !== 'disabled' && $checkNonce ) {
					$this->strip_meta_after_rest_mediacat( $post, 'context-rest-upload');
					$this->logger( 'WP Strip Image Metadata: Stripped with Button');
				}

				// sanitize jpg mime type.
				if ( $mime === 'image/jpg') { $mime = 'image/jpeg'; }

				// get EXIF-Data from images
				$extractor = new \mvbplugins\Extractors\MetadataExtractor();
				
				if ( $is_image && $pathToOriginalImage !== false && ($mime === 'image/jpeg' || $mime === 'image/webp' || $mime === 'image/avif') ) {

					try {
						$exif = $extractor->getMetadata( $pathToOriginalImage );
						// get the ICC-Profile name
						$image = new \Imagick($pathToOriginalImage);
						$profileName = '';
						$iccProfiles = $image->getImageProfiles('icc', false);

						if ($iccProfiles !== []) {
							$profileName = trim( (string) $image->identifyFormat('%[icc:description]') );
							$exif['ICC-Profile'] = $profileName;
						} else {
							$exif['ICC-Profile'] = __('No ICC Profile found','wp-strip-image-metadata');
						}
						
						$image->clear();
					} catch ( \Exception $e ) {
						$this->logger( 'WP Strip Image Metadata: error reading EXIF data: ' . $e->getMessage() );
					}
				}
				else {return;}

				$allsizes = '';
				foreach ( $paths as $key => $path) {
					$extractor = new \mvbplugins\Extractors\MetadataExtractor();

					if ( $mime === 'image/jpeg' ) {
						$exifData = $extractor->getMetadata( $path );
						if ( \mvbplugins\stripmetadata\implode_all( ' ', $exifData) === " -- -- -- -- ---    0 notitle     ") {$exifData = '';}; 
					} else {
						$exifData = $extractor->getMetadata( $path );
					}

					$filesize = $this->filesize_formatted( $path);
					$size = \strlen( \mvbplugins\stripmetadata\implode_all( ' ', $exifData ) );
					$allsizes = $allsizes . $size . ' / ';
					$paths[ $key ] = __('Meta Size','wp-strip-image-metadata') . ' : ' . strval($size) . ' Bytes /' . __(' and filesize','wp-strip-image-metadata') . ' : ' . $filesize  . __(' of ','wp-strip-image-metadata') . $paths[ $key ];

					// get the ICC-Profile name
					
					$image = new \Imagick($path);
					$profileName = '';
						$iccProfiles = $image->getImageProfiles('icc', false);

						if ($iccProfiles !== []) {
							$profileName = trim( (string) $image->identifyFormat('%[icc:description]') );
							$exifData['ICC-Profile'] = $profileName;
						} else {
							$exifData['ICC-Profile'] = __('No ICC Profile found','wp-strip-image-metadata');
						}
					
					$allSubsizesExif[$key]['shortEdge'] = min( $image->getImageWidth(), $image->getImageHeight() );
					$image->clear();

					// collect all exif data for all subsizes in one array
					$allSubsizesExif[ $key ]['size'] = $size;
					$allSubsizesExif[ $key ]['filesize'] = $filesize;
					$allSubsizesExif[ $key ]['exif'] = $exifData;
					
				}
				sort( $paths );

				// sort allSubsizesExif by image width ascending, so that the first entry is the smallest image.
				
				usort(
					$allSubsizesExif,
					static function ( array $a, array $b ): int {
						return (int) $a['shortEdge'] <=> (int) $b['shortEdge'];
					}
				);
			
				// check if there are different Exif Information by size (byte length) information of EXIF Data.
				$sizes = array_column( $allSubsizesExif, 'size' );
				$hasDifferentSizes = \count( array_unique( $sizes ) ) > 1;

				// if all sizes are the same, just print "All Exif-Data are the same."
				if ( $hasDifferentSizes ) {
					$formatted_subsize_exif = wp_json_encode(
						$allSubsizesExif[0]['exif'],
						JSON_PRETTY_PRINT
						| JSON_UNESCAPED_UNICODE
						| JSON_UNESCAPED_SLASHES
						| JSON_INVALID_UTF8_SUBSTITUTE
					);
					if ( ! is_string( $formatted_subsize_exif ) ) {
						$formatted_subsize_exif = __( 'The EXIF data could not be formatted.', 'wp-strip-image-metadata' );
					}
				} else {
					$formatted_subsize_exif = __('All Exif-Data are the same.','wp-strip-image-metadata');
				}
				
				$exifAsStringLength = rtrim($allsizes,' /') . ' ' . __('Meta Size','wp-strip-image-metadata') . ' in Bytes.';
				
				$formatted_exif = wp_json_encode(
					$exif,
					JSON_PRETTY_PRINT
					| JSON_UNESCAPED_UNICODE
					| JSON_UNESCAPED_SLASHES
					| JSON_INVALID_UTF8_SUBSTITUTE
				);

				if ( ! is_string( $formatted_exif ) ) {
					$formatted_exif = __( 'The EXIF data could not be formatted.', 'wp-strip-image-metadata' );
				}
				
				$current_uri = add_query_arg( NULL, NULL );
				if ( isset( $_POST['strip_meta_button']) ) {
					// strip metadata here and print success on success.
					$exifAsStringLength = $exifAsStringLength . ' ' . __('Stripped','wp-strip-image-metadata') . '!';
					$this->logger('Button: '. $current_uri .' '. $exifAsStringLength);
				} else {
					$nonce = \wp_create_nonce( 'strip_meta_button' . 'edit' . strval($post));
					$current_uri = add_query_arg( 'wp_nonce', $nonce);
				}

				add_action(
					'admin_notices',
					function () use ( $formatted_exif, $formatted_subsize_exif, $exifAsStringLength, $paths, $current_uri, $settings ) {
						?>
				<div class="notice notice-info is-dismissible">
					<details style="padding-top:8px;padding-bottom:8px;">
						<summary>
							<?php esc_html_e( 'WP Strip Image Metadata: expand for image EXIF data. Length : ', 'wp-strip-image-metadata' ); echo esc_attr($exifAsStringLength) ?>
							<?php if ( $settings['strip_active'] !== 'disabled' ) { ?>
							<form action="<?php echo esc_attr( $current_uri ) ?>" method="POST">
								<input type="submit" name="strip_meta_button" id="strip_meta_button" value="<?php \esc_html_e('Strip Metadata','wp-strip-image-metadata')?>" class="button" style="margin-top: 8px;" /><br/>
							</form>
							<?php } ?>
						</summary>
						<div>
							<h3>
								<?php
								esc_html_e(
									'File Paths with Metadata in Bytes',
									'wp-strip-image-metadata'
								);
								?>
							</h3>
							<?php 
							foreach ( $paths as $path) {
								echo '<p>'; print_r( $path ); echo '</p>'; 
							}
							?>
							<h3>
								<?php
								esc_html_e(
									'Size of extracted Metadata from the original, unscaled image (additional metadata may be present)',
									'wp-strip-image-metadata'
								);
								?>
							</h3>

							<pre style="
								max-height: 30rem;
								margin: 0 0 16px;
								padding: 12px;
								overflow: auto;
								white-space: pre-wrap;
								overflow-wrap: anywhere;
								background: #fff;
								border: 1px solid #dcdcde;
								border-radius: 3px;
								line-height: 1.5;
							"><?php echo esc_html( $formatted_exif ); ?>
							</pre>
							
							<h3>
								<?php
								esc_html_e(
									'Stripped Metadata (smallest image)',
									'wp-strip-image-metadata'
								);
								?>
							</h3>

							<pre style="
								max-height: 30rem;
								margin: 0 0 16px;
								padding: 12px;
								overflow: auto;
								white-space: pre-wrap;
								overflow-wrap: anywhere;
								background: #fff;
								border: 1px solid #dcdcde;
								border-radius: 3px;
								line-height: 1.5;
							"><?php echo esc_html( $formatted_subsize_exif ); ?>
							</pre>
						
						</div>
					</details>
				</div>
						<?php
					}
				);
			}
		);

		// When using the custom bulk strip image metadata action, show how many images were modified.
		$img_count = isset( $_GET['bulk_wp_strip_img_meta'] ) ? intval( $_GET['bulk_wp_strip_img_meta'] ) : null;
		$path_count = isset( $_GET['bulk_wp_strip_overall'] ) ? intval( $_GET['bulk_wp_strip_overall'] ) : null;
		$stripped_count = isset( $_GET['bulk_wp_strip_number_stripped'] ) ? intval( $_GET['bulk_wp_strip_number_stripped'] ) : null;

		if ( $img_count ) {
			add_action(
				'admin_notices',
				function () use ( $img_count, $path_count, $stripped_count ) {
					?>
				<div class="notice notice-success is-dismissible">
					<p>
					<?php
						/* translators: placeholders are the number of images processed with the bulk action */
						printf(
							_n( 'WP Strip Image Metadata: %s image including',
								'WP Strip Image Metadata: %s images including',
								$img_count, 
								'wp-strip-image-metadata'),
							$img_count, 
						);
						echo esc_attr( ' ' . $stripped_count . ' / ' . $path_count . ' '); 
						echo esc_attr( _n('subsizes was stripped',
										'subsizes were stripped',
										$img_count, 
										'wp-strip-image-metadata')
						);
					?>
					</p>
				</div>
					<?php
				}
			);
		}

		// When the bulk strip action can't find one of the image file paths, show an error notice.
		$bulk_error = isset( $_GET['bulk_wp_strip_img_meta_err'] ) ? intval( $_GET['bulk_wp_strip_img_meta_err'] ) : null;
		if ( $bulk_error === 1 ) {
			add_action(
				'admin_notices',
				function () {
					?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'WP Strip Image Metadata: unable to locate all image paths. This might be due to a non-standard WordPress uploads directory location.', 'wp-strip-image-metadata' ); ?></p>
				</div>
					<?php
				}
			);
		}
	}
	
	/**
	 * Check for a supported image processing library on the site.
	 *
	 * @return string The supported image library to use, or false if no support found.
	 */
	public function has_supported_image_library() :string {
		
		// Test for Imagick support.
		if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick', false ) ) {
			
			$imagick = new \Imagick(); 
			$formats = $imagick->queryFormats(); // it is intentionally not to use Imagick::queryFormats() statically
			$formats = array_map( 'strtolower', $formats );
			$formatString = implode_all( ' ', $formats );
			if ( false !== stripos( $formatString, 'webp' ) ) {
				$this->image_file_types[] = 'image/webp';
			}

			if ( false !== stripos( $formatString, 'avif' ) ) {
				$this->image_file_types[] = 'image/avif';
			}

			$this->versionString = $imagick->getVersion()['versionString']; // it is intentionally not to use Imagick::getVersion statically
			$imagick->clear();
			return 'Imagick';
		}

		// Test for Gmagick support.
		if ( extension_loaded( 'gmagick' ) && class_exists( 'Gmagick', false ) ) {
			
			$imagick = new \Gmagick();
			$formats = $imagick->queryFormats(); // it is intentionally not to use Imagick::queryFormats() statically
			$formats = array_map( 'strtolower', $formats );
			$pos = \stripos( implode_all(' ', $formats), 'webp');
			if ( $pos > 1) { $this->image_file_types[] = 'image/webp'; }
			
			$pos = \stripos( implode_all(' ', $formats), 'avif'); 
			if ( $pos > 1) { $this->image_file_types[] = 'image/avif';}

			$this->versionString = $imagick->getVersion()['versionString']; // it is intentionally not to use Imagick::getVersion statically
			$imagick->clear();
			return 'Gmagick';
		}

		return '';
	}

	/**
	 * Strip metadata from an image.
	 * TODO: After stripping metadata the filesize stored in the database is not updated and therefore wrong!
	 * @param string $file The file path (not URL) to an uploaded media item. It is checked before whether this $file exists!
	 *
	 * @return bool the result as boolean. True on success.
	 */
	public function strip_image_metadata( string $file ) :bool {
		$mime = wp_check_filetype_and_ext( $file, basename( $file ) )['type'];
		$result = false;

		// Check for supported file type.
		if ( ! \in_array( $mime, $this->image_file_types, true ) ) {
			$this->logger( 'WP Strip Image Metadata: Unsupported file type:' . $file );
			return false;
		} elseif ( $mime === 'image/jpg') {
			$mime = 'image/jpeg';
		}
		// check for image converter support
		$img_lib = $this->has_supported_image_library();
		if ( empty( $img_lib ) ) {
			$this->logger( 'WP Strip Image Metadata: No Image Handler defined' );
			return false;
		}

		$settings             = $this->get_plugin_settings();
		$preserve_icc         = array_key_exists( 'preserve_icc', $settings ) ? $settings['preserve_icc'] : 'enabled';
		$preserve_orientation = array_key_exists( 'preserve_orientation', $settings ) ? $settings['preserve_orientation'] : 'enabled';
		$keepCopyright        = array_key_exists( 'set_copyright', $settings ) ? $settings['set_copyright'] : 'enabled';
		$sizeLimit            = array_key_exists( 'sizelimit', $settings ) ? \intval( $settings['sizelimit']) : 0;

		// Using the Imagick or Gmagick library for jpegs and webps.
		if ( $img_lib === 'Gmagick' ) {
			// Using the Gmagick library. 

			// Open the copyright image with the correct EXIF data
			$plugin_root = dirname(__DIR__);
			if ($mime === 'image/jpeg') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.jpg';
			} elseif ($mime === 'image/webp') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.webp';
			} elseif ($mime === 'image/avif') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.avif';
			}
			else { $pathToTemplateFile = ''; }

			

			// Open the image to alter and get its size
			try {
				$imageFile = new \Gmagick( $file );
			} catch ( \Exception $e ) {
				$this->logger( 'WP Strip Image Metadata: error while opening image path using Gmagick: ' . $e->getMessage() );
				return false;
			};

			$width = $imageFile->getimagewidth();
			$height = $imageFile->getimageheight();
			$shortEdge = min($width, $height);

			// do only for all images smaller than $sizeLimit. So $sizeLimit = 0 means no image at all. But $sizeLimit = 10000 means all images.
			if ($shortEdge <= $sizeLimit) {

				if (!\is_file($pathToTemplateFile) && $keepCopyright === 'enabled') {
					$this->logger('WP Strip Image Metadata: File ' . $pathToTemplateFile . ' not found. Skipping Strip-Metadata.');
					return false;
				}
						
				$icc_profile = null;
				// $orientation = null; @todo: currently not capturing orientation via Gmagick.

				// Capture ICC profile if preferred.
				if ( $preserve_icc === 'enabled' ) {
					try {
						$icc_profile = $imageFile->getimageprofile( 'icc' );
					} catch ( \Exception $e ) { 
						// May not be set, ignore.
					}
				}

				// Capture image orientation if preferred.
				// @todo Unlike Imagick, there isn't an equivalent getImageOrientation() helper.
				// Check into grabbing the orientation a different way.

				// Strip the metadata.
				try {
					$imageFile->stripimage();
				} catch ( \Exception $e ) {
					$this->logger( 'WP Strip Image Metadata: error while stripping image metadata using Gmagick: ' . $e->getMessage() );
				}

				// Add back $icc_profile if present.
				if ( $icc_profile !== null ) {
					try {
						$imageFile->setimageprofile( 'icc', $icc_profile );
					} catch ( \Exception $e ) {
						$this->logger( 'WP Strip Image Metadata: error while setting ICC profile using Gmagick: ' . $e->getMessage() );
					}
				}

				// Add back $orientation if present.
				// @todo: currently not capturing orientation via Gmagick.

				if ($keepCopyright === 'enabled') {
					// generate image with copyright information
					// source: https://stackoverflow.com/questions/37791236/add-copyright-string-to-jpeg-using-imagemagick-imagick-in-php
					try {
						$templateFile = new \Gmagick($pathToTemplateFile);

						// Resize the copyright and composite the image over the top
						$templateFile->resizeImage($width, $height, \Gmagick::FILTER_POINT, 1);

						// Set compression Quality and generate the image
						//$compressionQual = $imageFile->getCompressionQuality();
						//$templateFile->setCompressionQuality($compressionQual);
						$templateFile->compositeImage($imageFile, \Gmagick::COMPOSITE_REPLACE, 0, 0);

						// set profile and orientation
						if ($icc_profile !== null) {
							$templateFile->setImageProfile('icc', $icc_profile);
						}
						//if ($orientation) {
						//	$templateFile->setImageOrientation($orientation);
						//}

						// write the new file
						$templateFile->writeImage($file);
						$templateFile->destroy();
						$result = true;

					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while using Copyright file for image file using Imagick: ' . $e->getMessage());
					}
				} else {
					// Overwrite the image file path, including any metadata modifications made.
					try {
						$imageFile->writeImage($file);
						$result = true;
					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while overwriting image file using Imagick: ' . $e->getMessage());
					} 
				}
				
			} else {
				$this->logger( 'WP Strip Image Metadata: skipped image file due to size limit' . $file	);
			}

			// Free $gmagick object.
			$imageFile->destroy();
			return $result;

		} elseif ( $img_lib === 'Imagick' ) {

			// Open the copyright image with the correct EXIF data
			$plugin_root = dirname(__DIR__);
			if ($mime === 'image/jpeg') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.jpg';
			} elseif ($mime === 'image/webp') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.webp';
			} elseif ($mime === 'image/avif') {
				$pathToTemplateFile = $plugin_root . \DIRECTORY_SEPARATOR . 'images' . \DIRECTORY_SEPARATOR . 'copyright.avif';
			}
			else { $pathToTemplateFile = '';}

			// Open the image to alter and get its size
			$imageFile = new \Imagick($file);
			$dimensions = $imageFile->getImageGeometry();
			$width = $dimensions['width'];
			$height = $dimensions['height'];
			$shortEdge = min($width, $height);

			// do only for all images smaller than $sizeLimit. So $sizeLimit = 0 means no image at all. But $sizeLimit = 10000 means all images.
			if ($shortEdge <= $sizeLimit) {
				// check if the copyright template file exists. If not, log and skip the strip metadata process.
				if (!\is_file($pathToTemplateFile) && $keepCopyright === 'enabled') {
					$this->logger('WP Strip Image Metadata: File ' . $pathToTemplateFile . ' not found. Skipping Strip-Metadata.');
					return false;
				}

				// Capture ICC profile if preferred.
				$icc_profile = null;
				if ($preserve_icc === 'enabled') {
					try {
						$icc_profile = $imageFile->getImageProfile('icc');
						// $icc_profiles = $imageFile->getImageProfiles('icc', true);
					} catch (\Exception $e) {
						// May not be set, ignore.
					}
				}

				// Capture image orientation if preferred. \Imagick::ORIENTATION_UNDEFINED = 0 : is undefined.
				$orientation = null;
				if ($preserve_orientation === 'enabled') {
					try {
						$orientation = $imageFile->getImageOrientation();
					} catch (\Exception $e) {
						// May not be set, ignore.
					}
				}

				// Normalize the actual image pixels before removing EXIF metadata.
				if ( $preserve_orientation === 'enabled' && \is_int( $orientation ) && $orientation !== \Imagick::ORIENTATION_UNDEFINED )
				{
					try {
						$normalize_result = $this->normalize_image_orientation($imageFile, $orientation);

						if ( ! $normalize_result ) {
							$this->logger(
								'WP Strip Image Metadata: error while auto-orienting image using Imagick'
							);
						}
					} catch ( \ImagickException $e ) {
						$this->logger(
							'WP Strip Image Metadata: error while auto-orienting image using Imagick: '
							. $e->getMessage()
						);
					}
				}

				// get the new dimensions after auto-orienting because they might have changed.
				$width    = $imageFile->getImageWidth();
				$height   = $imageFile->getImageHeight();

				// Strip the metadata, comments, profiles, etc.
				try {
					$magick_result = $imageFile->stripImage();
					if (!$magick_result) {
						$this->logger('WP Strip Image Metadata: error while stripping image metadata using Imagick');
					}
				} catch (\Exception $e) {
					$this->logger('WP Strip Image Metadata: error while stripping image metadata using Imagick: ' . $e->getMessage());
				}

				// Add back $icc_profile if present. (Assuming that there was only one ICC profile in the image, which is usually the case.)
				if ($icc_profile !== null) {
					try {
						$magick_result = $imageFile->setImageProfile('icc', $icc_profile);
						if (!$magick_result) {
							$this->logger('WP Strip Image Metadata: error while setting ICC profile using Imagick');
						}
					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while setting ICC profile using Imagick: ' . $e->getMessage());
					}
				}

				// This is no longer required. Add back $orientation if present. \Imagick::ORIENTATION_UNDEFINED = 0 : is undefined and 0 = false!
				/*
				if ($preserve_orientation === 'enabled' && \is_int($orientation) && $orientation !== \Imagick::ORIENTATION_UNDEFINED ) {
					try {
						$magick_result = $imageFile->setImageOrientation($orientation);
						if (!$magick_result) {
							$this->logger('WP Strip Image Metadata: error while setting image orientation using Imagick');
						}
					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while setting image orientation using Imagick: ' . $e->getMessage());
					}
				}
				*/

				if ($keepCopyright === 'enabled') {
					// generate image with copyright information
					// source: https://stackoverflow.com/questions/37791236/add-copyright-string-to-jpeg-using-imagemagick-imagick-in-php
					try {
						$templateFile = new \Imagick($pathToTemplateFile);

						// Resize the copyright-image and composite the image over the top
						$templateFile->resizeImage($width, $height, \imagick::FILTER_POINT, 1.0);

						// Set compression Quality and generate the image
						$compressionQual = $imageFile->getCompressionQuality();
						$templateFile->setCompressionQuality($compressionQual);
						$templateFile->compositeImage($imageFile, \imagick::COMPOSITE_SRCOVER, 0, 0);

						// set profile and orientation
						if ($icc_profile !== null) {
							$templateFile->setImageProfile('icc', $icc_profile);
						}
						/* // This is no longer required.
						if ($orientation) {
							$templateFile->setImageOrientation($orientation);
						}
						*/
						// write the new file
						$result = $templateFile->writeImage($file);
						$result = $result === true;
						$templateFile->clear();

					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while using Copyright file for image file using Imagick: ' . $e->getMessage());
					}
				} else {
					// Overwrite the image file path, including any metadata modifications made.
					try {
						$result = $imageFile->writeImage($file);
						$result = $result === true;
					} catch (\Exception $e) {
						$this->logger('WP Strip Image Metadata: error while overwriting image file using Imagick: ' . $e->getMessage());
					}
				}
			} else {
				$this->logger( 'WP Strip Image Metadata: skipped image file due to size limit' . $file	);
			}
			// clear imagick
			$imageFile->clear();
			return $result;
			
		}
		$this->logger('WP Strip Image Metadata: other error while stripping image metadata for: ' . $file);
		return false;
	
	}

	/**
	 * Function for `wp_generate_attachment_metadata` filter-hook. Strip metadata from files according to settings.
	 * 
	 * @param array<string, mixed> $metadata      An array of attachment meta data.
	 * @param int    $attachment_id Current attachment ID.
	 * @param string $context       Additional context. Can be 'create' when metadata was initially created for new attachment or 'update' when the metadata was updated.
	 *
	 * @return array<string, mixed> returning unchanged $metadata
	 */
	public function strip_meta_after_generate_attachment_metadata( array $metadata, int $attachment_id, string $context ) :array {
		$settings = $this->get_plugin_settings();
		if ( $settings['strip_active'] === 'disabled' ) {return $metadata;}

		// loop through images
		$paths = $this->get_all_paths_for_image( $attachment_id, $metadata );
		foreach ( $paths as $file) {
			$this->strip_image_metadata( $file );
		}
		// returning unchanged $metadata is required for this filter
		return $metadata;
	}

	/**
	 * Function for `wp_rest_mediacat_upload` action-hook. Strip metadata from files according to settings after files were uploaded via rest-api. 
	 * 
	 * @param int    $attachment_id Current attachment ID.
	 * @param string $context       context. Shall be 'context-rest-upload' when files were uploaded via rest-api.
	 *
	 * @return void
	 */
	public function strip_meta_after_rest_mediacat( int $attachment_id, string $context ) :void {
		if ( $context !== 'context-rest-upload') {return;}

		$settings = $this->get_plugin_settings();
		if ( $settings['strip_active'] === 'disabled' ) {return;}

		// loop through images
		$paths = $this->get_all_paths_for_image( $attachment_id );
		foreach ( $paths as $file) {
			$this->strip_image_metadata( $file );
		}
	
	}
	
	/**
	 * Register a custom bulk action for the upload admin screen (works for list view only not grid).
	 *
	 * @param array<string, mixed> $bulk_actions Registered actions.
	 *
	 * @return array<string, mixed>
	 */
	public function register_bulk_strip_action( array $bulk_actions ) :array {
		$settings = $this->get_plugin_settings();
		if ( ! current_user_can( 'manage_options' ) || $settings['strip_active'] === 'disabled' ) {
			return $bulk_actions;
		}

		$bulk_actions['wp_strip_image_metadata'] = __( 'Strip Image Metadata', 'wp-strip-image-metadata' );
		return $bulk_actions;
	}

	/**
	 * Handles the custom bulk strip image metadata action.
	 *
	 * @param string $redirect_url The redirect URL.
	 * @param string $action       The bulk action being taken.
	 * @param array<int>  $ids     The attachment IDs.
	 *
	 * @return string Redirect URL.
	 */
	public function handle_bulk_strip_action( string $redirect_url, string $action, array $ids ) :string {
		if ( $action !== 'wp_strip_image_metadata' ) {
			return $redirect_url;
		}

		// verify the nonce for bulk-media
		if ( \wp_verify_nonce( $_REQUEST['_wpnonce'], 'bulk-media' ) !== 1 ) {
			return $redirect_url;
		}

		// Filter for only images (not videos or other media items).
		$ids = array_filter(
			$ids,
			function ( $id ) {
				return wp_attachment_is_image( $id );
			}
		);

		$paths = [];
		foreach ( $ids as $id ) {
			$paths = array_merge( $paths, $this->get_all_paths_for_image( $id ) );
		}

		foreach ( $paths as $path ) {
			if ( ! file_exists( $path ) ) {
				$redirect_url = remove_query_arg( 'bulk_wp_strip_img_meta', $redirect_url );
				$redirect_url = add_query_arg( 'bulk_wp_strip_img_meta_err', 1, $redirect_url );
				return $redirect_url;
			}
		}

		$nStripped = 0;

		foreach ( $paths as $path ) {
			$success = $this->strip_image_metadata( $path );
			if ( $success) ++$nStripped;
		}

		// refine the success number
		$nIDs = \count( $ids );
		$nPaths = \count( $paths );

		$redirect_url = remove_query_arg( 'bulk_wp_strip_img_meta_err', $redirect_url );
		$redirect_url = add_query_arg( ['bulk_wp_strip_img_meta'=>$nIDs, 'bulk_wp_strip_overall'=>$nPaths, 'bulk_wp_strip_number_stripped'=> $nStripped], $redirect_url );
		return $redirect_url;
	}

	/**
	 * Given an attachment ID, fetch the path for that image and all paths for generated subsizes.
	 * Assumes that all subsizes are stored in the same directory as the passed attachment $id.
	 *
	 * @param int $id The attachment ID.
	 *
	 * @return array<string> A unique array of image paths.
	 */
	public function get_all_paths_for_image( int $id, ?array $metadata = null ) :array {
		$paths = [];

		$attachment_path = wp_get_original_image_path( $id ); // The server path to the attachment.
		$attachment_meta = $metadata ?? wp_get_attachment_metadata( $id ); // Array that contains all the subsize file names.
		
		if ( $attachment_path === false || $attachment_path==='') {
			return [];
		}
		$dir = dirname( $attachment_path );

		$paths[] = $attachment_path; // The attachment $id path.

		if ( ! empty( $attachment_meta['file'] ) ) {
			// Includes a "scaled" image: https://make.wordpress.org/core/2019/10/09/introducing-handling-of-big-images-in-wordpress-5-3/ .
			$paths[] = $dir . '/' . basename( $attachment_meta['file'] );
		}

		if ( ! empty( $attachment_meta['original_image'] ) ) {
			$paths[] = $dir . '/' . $attachment_meta['original_image'];
		}

		if ( ! empty( $attachment_meta['sizes'] ) ) {
			foreach ( $attachment_meta['sizes'] as $size ) {
				$paths[] = $dir . '/' . $size['file'];
			}
		}

		$paths = array_unique( $paths );

		return $paths;
	}

	/**
	 * Utility error logger.
	 *
	 * @param string $msg The error message.
	 *
	 * @return void
	 */
	public function logger( string $msg ) :void {
		$this->rest_log_messages[] = $msg;

		$settings = $this->get_plugin_settings();
		$logging  = array_key_exists( 'logging', $settings )
			? $settings['logging']
			: 'disabled';

		if ( $logging === 'enabled' ) {
			error_log( $msg );
		}
	}

	/**
	 * Provide a nicely formatted filesize.
	 *
	 * @source https://stackoverflow.com/questions/5501427/php-filesize-mb-kb-conversion stackoverflow-link.
	 * @param  string $path the full file-path
	 * @return string the nicely formatted filesize
	 */
	private function filesize_formatted( string $path ) :string
	{
		if (!is_file($path)) {
			return "File not found";
		}
		$size = filesize($path);
		$units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
		$power = $size > 0 ? (int)floor( log($size, 1024) ) : 0;
		$formattedSize = number_format( $size / pow(1024, $power), 2, '.', ',' );
		$formattedUnit = $units[$power];
		return "{$formattedSize} {$formattedUnit}";
	}

	/**
	 * Applies the EXIF orientation to the actual image pixels. Changes the original image.
	 */
	private function normalize_image_orientation( \Imagick $image, int $orientation ): bool 
	{
		return match ( $orientation ) {
			\Imagick::ORIENTATION_UNDEFINED,
			\Imagick::ORIENTATION_TOPLEFT =>
				true,

			// Mirror horizontally.
			\Imagick::ORIENTATION_TOPRIGHT =>
				$image->flopImage(),

			// Rotate 180 degrees.
			\Imagick::ORIENTATION_BOTTOMRIGHT =>
				$image->rotateImage( 'none', 180.0 ),

			// Mirror vertically.
			\Imagick::ORIENTATION_BOTTOMLEFT =>
				$image->flipImage(),

			// Mirror along the top-left/bottom-right diagonal.
			\Imagick::ORIENTATION_LEFTTOP =>
				$image->transposeImage(),

			// Rotate 90 degrees clockwise.
			\Imagick::ORIENTATION_RIGHTTOP =>
				$image->rotateImage( 'none', 90.0 ),

			// Mirror along the top-right/bottom-left diagonal.
			\Imagick::ORIENTATION_RIGHTBOTTOM =>
				$image->transverseImage(),

			// Rotate 90 degrees counter-clockwise.
			\Imagick::ORIENTATION_LEFTBOTTOM =>
				$image->rotateImage( 'none', -90.0 ),

			default => false,
		};
	}
}