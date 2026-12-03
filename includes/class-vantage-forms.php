<?php
/**
 * Form integration + identity resolution.
 *
 * Hooks the common form plugins (CF7, Gravity Forms, WPForms, Formidable,
 * Fluent Forms, Ninja Forms, Elementor Pro). On submit:
 *   1. read the anon_id injected by capture.js (hidden vt_anon_id field),
 *   2. find the submitted email, hash it with the pepper, DISCARD the raw email,
 *   3. record a conversion and attach the hashed identity to the visitor.
 * Without consent there is no anon_id; capture.js may instead have put the
 * landing page's campaign in a hidden vt_ctx field (JSON, one touch). Then the
 * conversion is credited to that touch on a new cookieless visitor.
 *
 * The raw email never reaches the sink or the database. Only its hash does.
 *
 * @package Vantage
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Vantage_Forms {

	public static function init() {
		// Contact Form 7. CF7 fires exactly one of these per valid submission.
		// Hook both: a failed notification email doesn't mean the visitor
		// didn't convert, so the conversion must still be recorded.
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_cf7' ) );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_cf7' ) );
		// Gravity Forms.
		add_action( 'gform_after_submission', array( __CLASS__, 'on_gforms' ), 10, 2 );
		// WPForms.
		add_action( 'wpforms_process_complete', array( __CLASS__, 'on_wpforms' ), 10, 4 );
		// Formidable. Fires for each saved entry, incl. repeater child rows.
		add_action( 'frm_after_create_entry', array( __CLASS__, 'on_formidable' ), 10, 3 );
		// Fluent Forms. The slash hook exists from 5.0; older versions only
		// have the underscore name. Hooking both would record twice on 5.0+.
		$ff_hook = ( defined( 'FLUENTFORM_VERSION' ) && version_compare( FLUENTFORM_VERSION, '5.0', '<' ) )
			? 'fluentform_submission_inserted' : 'fluentform/submission_inserted';
		add_action( $ff_hook, array( __CLASS__, 'on_fluent' ), 10, 3 );
		// Ninja Forms. Its JS submits only its own field models, so the
		// injected vt_anon_id input never reaches the server; ninja_bridge()
		// attaches the id to the submission's `extra` data instead.
		add_action( 'ninja_forms_after_submission', array( __CLASS__, 'on_ninja' ) );
		// NF's own action, fired right after it enqueues its front-end script.
		add_action( 'nf_display_enqueue_scripts', array( __CLASS__, 'ninja_bridge' ) );
		// Elementor Pro forms. Not testable here without a Pro license.
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'on_elementor' ), 10, 2 );
	}

	/**
	 * Formidable.
	 *
	 * @param int   $entry_id Entry id.
	 * @param int   $form_id  Form id.
	 * @param array $args     Includes is_child for repeater rows.
	 */
	public static function on_formidable( $entry_id, $form_id, $args = array() ) {
		// Repeater rows are child entries; the parent entry is the conversion.
		if ( ! empty( $args['is_child'] ) || ! class_exists( 'FrmEntry' ) ) {
			return;
		}
		$entry = FrmEntry::getOne( (int) $entry_id, true );
		if ( ! $entry || ! empty( $entry->is_draft ) ) {
			return; // Pro "save draft" creates entries that aren't submissions.
		}

		$email = null;
		if ( class_exists( 'FrmField' ) ) {
			foreach ( (array) FrmField::get_all_for_form( (int) $form_id ) as $field ) {
				$val = isset( $entry->metas[ $field->id ] ) ? $entry->metas[ $field->id ] : '';
				if ( 'email' === $field->type && is_string( $val ) && is_email( $val ) ) {
					$email = $val;
					break;
				}
			}
		}
		if ( ! $email && isset( $entry->metas ) ) {
			$email = self::find_email( $entry->metas );
		}

		self::handle( $email, 'formidable', $form_id );
	}

	/**
	 * Fluent Forms. It posts the whole form as one url-encoded `data` string
	 * and drops unknown keys from the parsed $form_data, so vt_anon_id and the
	 * page URL are read from the raw string.
	 *
	 * @param int    $insert_id Submission id.
	 * @param array  $form_data Parsed, known fields only.
	 * @param object $form      Form model.
	 */
	public static function on_fluent( $insert_id, $form_data, $form ) {
		$raw = array();
		if ( isset( $_POST['data'] ) && is_string( $_POST['data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			parse_str( wp_unslash( $_POST['data'] ), $raw ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$anon_id  = isset( $raw['vt_anon_id'] ) && is_string( $raw['vt_anon_id'] ) ? $raw['vt_anon_id'] : '';
		$page_url = isset( $raw['_wp_http_referer'] ) && is_string( $raw['_wp_http_referer'] ) ? $raw['_wp_http_referer'] : null;
		$ctx      = isset( $raw['vt_ctx'] ) && is_string( $raw['vt_ctx'] ) ? $raw['vt_ctx'] : '';

		$email   = self::find_email( is_array( $form_data ) ? $form_data : array() );
		$form_id = is_object( $form ) && isset( $form->id ) ? $form->id : null;
		self::handle( $email, 'fluentforms', $form_id, $anon_id, $page_url, $ctx );
	}

	/**
	 * Ninja Forms.
	 *
	 * @param array $form_data Submission: form_id, fields, extra, ...
	 */
	public static function on_ninja( $form_data ) {
		if ( ! is_array( $form_data ) ) {
			return;
		}
		$anon_id = isset( $form_data['extra']['vt_anon_id'] ) && is_string( $form_data['extra']['vt_anon_id'] )
			? $form_data['extra']['vt_anon_id'] : '';
		$ctx     = isset( $form_data['extra']['vt_ctx'] ) && is_string( $form_data['extra']['vt_ctx'] )
			? $form_data['extra']['vt_ctx'] : '';

		$email  = null;
		$values = array();
		foreach ( (array) ( isset( $form_data['fields'] ) ? $form_data['fields'] : array() ) as $f ) {
			$val = isset( $f['value'] ) ? $f['value'] : '';
			if ( isset( $f['type'] ) && 'email' === $f['type'] && is_string( $val ) && is_email( $val ) ) {
				$email = $val;
				break;
			}
			$values[] = $val;
		}
		if ( ! $email ) {
			$email = self::find_email( $values );
		}

		$form_id = isset( $form_data['form_id'] ) ? $form_data['form_id'] : null;
		self::handle( $email, 'ninjaforms', $form_id, $anon_id, null, $ctx );
	}

	/**
	 * Adds the visitor id to Ninja Forms submissions via NF's documented
	 * `extra` data (or, without consent, the vt_ctx campaign), and fills CRM
	 * pass-through fields by Field Key. Attached only on pages where Ninja Forms enqueued its
	 * front-end script, and printed right after it (so nfRadio exists). The script is
	 * static: it reads the id from the hidden input capture.js injected, so it
	 * is page-cache safe and does nothing when capture.js didn't run.
	 */
	public static function ninja_bridge() {
		static $done = false; // Fires once per form on the page.
		if ( $done || ! wp_script_is( 'nf-front-end', 'enqueued' ) ) {
			return;
		}
		$done = true;
		// 1) the visitor id into `extra`; 2) CRM pass-through: any NF field whose
		// Field Key is a CRM key (vt_first_utm_source, ...) and is still empty gets
		// the value on its model, which is what NF submits (not the DOM).
		$js = "(function(){if(!window.nfRadio){return;}nfRadio.channel('forms').on('before:submit',function(m){"
			. "var c=document.getElementById('nf-form-'+m.get('id')+'-cont');"
			. "var i=c&&c.querySelector('input[name=vt_anon_id]'),k=c&&c.querySelector('input[name=vt_ctx]');"
			. "if(!(i&&i.value)&&!(k&&k.value)){return;}"
			. "var x=m.get('extra')||{};if(i&&i.value){x.vt_anon_id=i.value;}if(k&&k.value){x.vt_ctx=k.value;}m.set('extra',x);"
			. "var V=window.Vantage,a=V&&V.getAttribution?V.getAttribution():{},f=m.get('fields');"
			. "if(f&&f.each){f.each(function(fm){var k=fm.get('key');"
			. "if(k&&Object.prototype.hasOwnProperty.call(a,k)&&!fm.get('value')){fm.set('value',a[k]);}});}"
			. "});})();";
		wp_add_inline_script( 'nf-front-end', $js );
	}

	/**
	 * Elementor Pro forms. Untested: needs an Elementor Pro license.
	 * Elementor submits the form with FormData, so the injected vt_anon_id
	 * input arrives in $_POST like CF7/WPForms.
	 *
	 * @param object $record  ElementorPro\Modules\Forms\Classes\Form_Record.
	 * @param object $handler Ajax handler.
	 */
	public static function on_elementor( $record, $handler ) {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$fields = $record->get( 'fields' );
		$email  = null;
		$values = array();
		foreach ( (array) $fields as $f ) {
			$val = isset( $f['value'] ) ? $f['value'] : '';
			if ( isset( $f['type'] ) && 'email' === $f['type'] && is_string( $val ) && is_email( $val ) ) {
				$email = $val;
				break;
			}
			$values[] = $val;
		}
		if ( ! $email ) {
			$email = self::find_email( $values );
		}

		$widget  = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'id' ) : '';
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$form_id = $post_id ? $post_id . ':' . $widget : $widget;
		self::handle( $email, 'elementor', '' === $form_id ? null : $form_id );
	}

	/**
	 * Contact Form 7.
	 *
	 * @param WPCF7_ContactForm $contact_form Form.
	 */
	public static function on_cf7( $contact_form ) {
		$data = array();
		if ( class_exists( 'WPCF7_Submission' ) ) {
			$submission = WPCF7_Submission::get_instance();
			if ( $submission ) {
				$data = $submission->get_posted_data();
			}
		}
		$email   = self::find_email( $data );
		$form_id = ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) ? $contact_form->id() : null;
		self::handle( $email, 'cf7', $form_id );
	}

	/**
	 * Gravity Forms.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 */
	public static function on_gforms( $entry, $form ) {
		$email = null;

		// Prefer the declared email field.
		if ( is_array( $form ) && ! empty( $form['fields'] ) ) {
			foreach ( $form['fields'] as $field ) {
				if ( isset( $field->type ) && 'email' === $field->type && isset( $field->id ) ) {
					$val = isset( $entry[ $field->id ] ) ? $entry[ $field->id ] : '';
					if ( $val && is_email( $val ) ) {
						$email = $val;
						break;
					}
				}
			}
		}
		if ( ! $email ) {
			$email = self::find_email( $entry );
		}

		$form_id = isset( $form['id'] ) ? $form['id'] : null;
		self::handle( $email, 'gravityforms', $form_id );
	}

	/**
	 * WPForms.
	 *
	 * @param array $fields    Processed fields.
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form config.
	 * @param int   $entry_id  Entry id.
	 */
	public static function on_wpforms( $fields, $entry, $form_data, $entry_id ) {
		$email = null;

		if ( is_array( $fields ) ) {
			// Prefer a field typed as email.
			foreach ( $fields as $f ) {
				if ( isset( $f['type'] ) && 'email' === $f['type'] && ! empty( $f['value'] ) && is_email( $f['value'] ) ) {
					$email = $f['value'];
					break;
				}
			}
			if ( ! $email ) {
				foreach ( $fields as $f ) {
					if ( ! empty( $f['value'] ) && is_email( $f['value'] ) ) {
						$email = $f['value'];
						break;
					}
				}
			}
		}

		$form_id = isset( $form_data['id'] ) ? $form_data['id'] : null;
		self::handle( $email, 'wpforms', $form_id );
	}

	/**
	 * Recursively find the first valid email in submitted data.
	 *
	 * @param mixed $data Submitted values.
	 * @return string|null
	 */
	private static function find_email( $data ) {
		if ( ! is_array( $data ) ) {
			return ( is_string( $data ) && is_email( $data ) ) ? $data : null;
		}
		foreach ( $data as $v ) {
			if ( is_array( $v ) ) {
				$found = self::find_email( $v );
				if ( $found ) {
					return $found;
				}
			} elseif ( is_string( $v ) && is_email( $v ) ) {
				return $v;
			}
		}
		return null;
	}

	/**
	 * Shared handler: resolve identity and record the conversion.
	 *
	 * @param string|null $email     Raw email (hashed then discarded here).
	 * @param string      $form_type Plugin slug.
	 * @param mixed       $form_id   Form id.
	 * @param string|null $anon_id   Visitor id when the form plugin doesn't
	 *                               post it as $_POST['vt_anon_id'] (Fluent, Ninja).
	 * @param string|null $page_url  Page URL when not in $_POST or Referer.
	 * @param string|null $ctx       vt_ctx when not in $_POST (Fluent, Ninja).
	 */
	private static function handle( $email, $form_type, $form_id, $anon_id = null, $page_url = null, $ctx = null ) {
		// The form plugin has already validated this submission; we read the
		// anon_id that capture.js injected as a hidden field.
		if ( null === $anon_id ) {
			$anon_id = isset( $_POST['vt_anon_id'] ) ? wp_unslash( $_POST['vt_anon_id'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		}
		$anon_id = is_string( $anon_id ) ? strtolower( trim( $anon_id ) ) : '';

		// Same rule as /collect: capture.js always makes a UUID v4, so anything
		// else (missing, stripped, or hand-crafted) is not attributed to a visitor.
		$touch = null;
		if ( ! preg_match( Vantage_REST::UUID_RE, $anon_id ) ) {
			if ( null === $ctx ) {
				$ctx = isset( $_POST['vt_ctx'] ) ? wp_unslash( $_POST['vt_ctx'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			}
			$touch = self::context_touch( $ctx );
			if ( null === $touch ) {
				return;
			}
		}

		$hashed_email = $email ? Vantage_Pepper::hash_email( $email ) : null;
		unset( $email ); // Discard the raw email immediately.

		$page_url = is_string( $page_url ) ? esc_url_raw( $page_url ) : '';
		if ( '' !== $page_url ) {
			// Given by the caller.
		} elseif ( isset( $_POST['_wp_http_referer'] ) && is_string( $_POST['_wp_http_referer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$page_url = esc_url_raw( wp_unslash( $_POST['_wp_http_referer'] ) );
		} elseif ( wp_get_referer() ) {
			$page_url = esc_url_raw( wp_get_referer() );
		}

		$page_url = (string) Vantage_Privacy::clean_url( $page_url );

		$conversion = array(
			'form_id'   => $form_id ? (string) $form_id : null,
			'form_type' => $form_type,
			'page_url'  => ( '' === $page_url ) ? null : $page_url,
			'time'      => current_time( 'mysql', true ),
		);

		if ( $touch ) {
			// The touch happened on this page, just now: at the conversion time,
			// so the conversion's path includes it.
			$touch['time'] = $conversion['time'];
			$sink          = Vantage_Sinks::get();
			if ( $sink instanceof Vantage_Cookieless_Sink ) {
				$sink->record_cookieless( $touch, $hashed_email, $conversion );
			}
			return;
		}
		Vantage_Sinks::get()->record_conversion( $anon_id, $hashed_email, $conversion );
	}

	/**
	 * The one touch a form without consent carries (vt_ctx, JSON from
	 * capture.js), cleaned like a /collect touch. Null when absent, invalid,
	 * not from this site, or switched off in settings.
	 *
	 * @param mixed $ctx Raw vt_ctx value.
	 * @return array|null
	 */
	public static function context_touch( $ctx ) {
		if ( ! is_string( $ctx ) || '' === $ctx || strlen( $ctx ) > 8192 || 'full' !== Vantage_Consent::without() ) {
			return null;
		}
		$raw = json_decode( $ctx, true );
		if ( ! is_array( $raw ) ) {
			return null;
		}
		unset( $raw['time'] ); // Set by the caller; the client clock isn't needed.
		return Vantage_REST::sanitize_touch( $raw );
	}
}
