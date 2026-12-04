<?php
/**
 * Creates the "Vantage Test" form in each installed test form plugin, with CRM
 * pass-through fields named the way that plugin names fields, and one page per
 * form. Also a raw-markup page imitating Elementor Pro and Gravity Forms output,
 * and the iframe page (a Pardot form, a video and a look-alike domain).
 * Idempotent: reuses what it already made. Prints the pages it made.
 *
 * Needs (each optional; missing plugins are skipped): Contact Form 7, WPForms Lite,
 * Formidable, Fluent Forms, Ninja Forms.
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';
vt_test_as_admin();

$title = 'Vantage Test';
$out   = array();

/**
 * Create or update a page.
 *
 * @param string $slug    Page slug.
 * @param string $title   Page title.
 * @param string $content Content.
 * @return int Page id.
 */
function vt_page( $slug, $title, $content ) {
	$p = get_page_by_path( $slug );
	if ( $p ) {
		wp_update_post( array( 'ID' => $p->ID, 'post_content' => $content ) );
		return $p->ID;
	}
	return wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $title, 'post_content' => $content ) );
}

/* ---- Contact Form 7: CRM field by name ---- */
if ( class_exists( 'WPCF7_ContactForm' ) ) {
	$found = WPCF7_ContactForm::find( array( 'title' => $title, 'posts_per_page' => 1 ) );
	$cf    = $found ? $found[0] : WPCF7_ContactForm::get_template( array( 'title' => $title ) );
	$props = $cf->get_properties();
	if ( false === strpos( $props['form'], 'vt_first_utm_source' ) ) {
		$props['form'] = "[text your-name placeholder \"Name\"]\n[email* your-email placeholder \"Email\"]\n[hidden vt_first_utm_source]\n[hidden vt_last_utm_campaign]\n[submit \"Send\"]";
		$cf->set_properties( $props );
		$cf->save();
	}
	if ( ! $found ) {
		$cf->save();
	}
	$out['cf7'] = vt_page( 'vantage-form-test', 'Vantage Test', '[contact-form-7 id="' . $cf->id() . '"]' );
}

/* ---- WPForms Lite: Lite has no hidden field, so a text field with CSS class vt_first_utm_source ---- */
if ( function_exists( 'wpforms' ) ) {
	// Prefer the form already on the test page, then one with the test title.
	$wid      = 0;
	$existing = get_page_by_path( 'vantage-wpforms-test' );
	if ( $existing && preg_match( '/\[wpforms id="(\d+)"/', $existing->post_content, $m ) && wpforms()->form->get( (int) $m[1] ) ) {
		$wid = (int) $m[1];
	}
	// get( '' ) returns false when the site has no forms yet.
	foreach ( $wid ? array() : (array) ( wpforms()->form->get( '' ) ?: array() ) as $f ) {
		if ( 'Vantage WPForms Test' === $f->post_title ) {
			$wid = (int) $f->ID;
		}
	}
	if ( ! $wid ) {
		$wid  = (int) wpforms()->form->add( 'Vantage WPForms Test' );
		$data = wpforms()->form->get( $wid, array( 'content_only' => true ) );
		// Fields keyed by id from 1 (WPForms' own builder never uses 0).
		$data['fields']                   = array(
			1 => array( 'id' => '1', 'type' => 'name', 'label' => 'Name', 'format' => 'simple', 'size' => 'medium' ),
			2 => array( 'id' => '2', 'type' => 'email', 'label' => 'Email', 'required' => '1', 'size' => 'medium' ),
		);
		$data['field_id']                 = 3;
		$data['settings']['ajax_submit']  = '1';
		$data['settings']['confirmations'] = array( 1 => array( 'type' => 'message', 'message' => 'Thanks', 'message_scroll' => '1' ) );
		wpforms()->form->update( $wid, $data );
	}
	$data = wpforms()->form->get( $wid, array( 'content_only' => true ) );
	// The form's settings must carry its own id: WPForms renders wpforms[id]
	// from it, and a form created through form->add() on a fresh site has none,
	// so every submission came back {"success":false} (#65).
	$dirty = (int) ( $data['id'] ?? 0 ) !== $wid;
	$data['id'] = $wid;
	$have = false;
	foreach ( (array) $data['fields'] as $fl ) {
		if ( 'vt_first_utm_source' === ( $fl['css'] ?? '' ) ) {
			$have = true;
		}
	}
	if ( ! $have ) {
		$next                    = max( (int) ( $data['field_id'] ?? 0 ), max( array_keys( $data['fields'] ) ) + 1 );
		$data['fields'][ $next ] = array( 'id' => (string) $next, 'type' => 'text', 'label' => 'vt first source', 'css' => 'vt_first_utm_source', 'size' => 'medium' );
		$data['field_id']        = $next + 1;
		$dirty                   = true;
	}
	if ( $dirty ) {
		wpforms()->form->update( $wid, $data );
	}
	$out['wpforms'] = vt_page( 'vantage-wpforms-test', 'Vantage WPForms Test', '[wpforms id="' . $wid . '"]' );
}

/* ---- Ninja Forms: CRM field by Field Key (the key exists only in NF's JS model) ---- */
if ( function_exists( 'Ninja_Forms' ) ) {
	$nf_id = 0;
	foreach ( Ninja_Forms()->form()->get_forms() as $f ) {
		if ( $f->get_setting( 'title' ) === $title ) {
			$nf_id = $f->get_id();
		}
	}
	if ( ! $nf_id ) {
		$form = Ninja_Forms()->form()->get();
		$form->update_setting( 'title', $title )->save();
		$nf_id = $form->get_id();
		$order = 1;
		foreach ( array(
			array( 'type' => 'textbox', 'key' => 'name', 'label' => 'Name', 'required' => 0 ),
			array( 'type' => 'email', 'key' => 'email', 'label' => 'Email', 'required' => 1 ),
			array( 'type' => 'hidden', 'key' => 'vt_first_utm_source', 'label' => 'vt first source' ),
			array( 'type' => 'submit', 'key' => 'submit', 'label' => 'Submit', 'processing_label' => 'Processing' ),
		) as $s ) {
			$s['order'] = $order++;
			Ninja_Forms()->form( $nf_id )->field()->get()->update_settings( $s )->save();
		}
		Ninja_Forms()->form( $nf_id )->action()->get()->update_settings( array( 'type' => 'successmessage', 'label' => 'Success', 'active' => 1, 'success_msg' => 'Thanks' ) )->save();
		if ( class_exists( 'WPN_Helper' ) ) {
			WPN_Helper::delete_nf_cache( $nf_id );
		}
	}
	$out['ninja'] = vt_page( 'vantage-ninja-test', 'Vantage Ninja Test', '[ninja_form id=' . $nf_id . ']' );
}

/* ---- Fluent Forms: CRM field by name attribute ---- */
if ( class_exists( '\FluentForm\App\Models\Form' ) ) {
	$ff = \FluentForm\App\Models\Form::where( 'title', $title )->first();
	if ( ! $ff ) {
		$fields = array(
			'fields'       => array(
				array( 'index' => 0, 'element' => 'input_text', 'attributes' => array( 'type' => 'text', 'name' => 'your_name', 'value' => '' ), 'settings' => array( 'label' => 'Name', 'validation_rules' => array( 'required' => array( 'value' => false, 'message' => '' ) ) ), 'editor_options' => array( 'template' => 'inputText' ), 'uniqElKey' => 'el_1' ),
				array( 'index' => 1, 'element' => 'input_email', 'attributes' => array( 'type' => 'email', 'name' => 'email', 'value' => '' ), 'settings' => array( 'label' => 'Email', 'validation_rules' => array( 'required' => array( 'value' => true, 'message' => 'Required' ), 'email' => array( 'value' => true, 'message' => 'Invalid' ) ) ), 'editor_options' => array( 'template' => 'inputText' ), 'uniqElKey' => 'el_2' ),
				array( 'index' => 2, 'element' => 'input_hidden', 'attributes' => array( 'type' => 'hidden', 'name' => 'vt_first_utm_source', 'value' => '' ), 'settings' => array( 'admin_field_label' => 'vt first source' ), 'editor_options' => array( 'title' => 'Hidden Field', 'template' => 'inputHidden' ), 'uniqElKey' => 'el_9' ),
			),
			'submitButton' => array( 'uniqElKey' => 'el_3', 'element' => 'button', 'attributes' => array( 'type' => 'submit', 'class' => '' ), 'settings' => array( 'align' => 'left', 'button_style' => 'default', 'button_ui' => array( 'type' => 'default', 'text' => 'Submit' ) ), 'editor_options' => array( 'title' => 'Submit Button' ) ),
		);
		$ff = \FluentForm\App\Models\Form::create( array(
			'title'       => $title,
			'status'      => 'published',
			'type'        => 'form',
			'form_fields' => wp_json_encode( $fields ),
			'created_by'  => get_current_user_id(),
			'created_at'  => current_time( 'mysql' ),
			'updated_at'  => current_time( 'mysql' ),
		) );
		\FluentForm\App\Models\FormMeta::create( array( 'form_id' => $ff->id, 'meta_key' => 'formSettings', 'value' => wp_json_encode( array( 'confirmation' => array( 'redirectTo' => 'samePage', 'messageToShow' => 'Thanks', 'samePageFormBehavior' => 'hide_form' ), 'restrictions' => array(), 'layout' => array( 'labelPlacement' => 'top' ) ) ) ) );
	}
	$out['fluent'] = vt_page( 'vantage-fluent-test', 'Vantage Fluent Test', '[fluentform id="' . (int) $ff->id . '"]' );
}

/* ---- Formidable: CRM field by Field Key (renders as id="field_<key>") ---- */
if ( class_exists( 'FrmForm' ) ) {
	global $wpdb;
	if ( ! $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}frm_forms'" ) ) {
		FrmAppController::install(); // Formidable makes its tables on first admin load, not on activation.
	}
	$frm_id = (int) FrmForm::get_id_by_key( 'vantagetest' );
	if ( ! $frm_id ) {
		$frm_id = FrmForm::create( array( 'name' => $title, 'description' => '', 'form_key' => 'vantagetest', 'status' => 'published', 'options' => array( 'ajax_submit' => 1, 'success_action' => 'message', 'success_msg' => 'Thanks', 'submit_value' => 'Submit' ) ) );
		foreach ( array( array( 'text', 'Name', 'vtname', 0 ), array( 'email', 'Email', 'vtemail', 1 ), array( 'hidden', 'vt first source', 'vt_first_utm_source', 0 ) ) as $f ) {
			$v              = FrmFieldsHelper::setup_new_vars( $f[0], $frm_id );
			$v['name']      = $f[1];
			$v['field_key'] = $f[2];
			$v['required']  = $f[3];
			FrmField::create( $v );
		}
	}
	$out['formidable'] = vt_page( 'vantage-formidable-test', 'Vantage Formidable Test', '[formidable id=' . $frm_id . ']' );
}

/* ---- Raw markup imitating Elementor Pro and Gravity Forms (paid; not installable here) ---- */
$html          = '<!-- wp:html -->
<form id="elementor-like" class="elementor-form" method="post" action="#" onsubmit="return false">
<input type="hidden" name="form_fields[vt_first_utm_source]" id="form-field-vt_first_utm_source" value="">
<input type="hidden" name="form_fields[vt_last_utm_campaign]" id="form-field-vt_last_utm_campaign" value="">
<input type="text" name="form_fields[email]" id="form-field-email">
</form>
<form id="gravity-like" class="gform" method="post" action="#" onsubmit="return false">
<div class="gfield gfield--type-hidden vt_first_utm_source"><div class="ginput_container"><input name="input_5" id="input_1_5" type="hidden" value=""></div></div>
<div class="gfield gfield--type-hidden vt_last_utm_campaign"><input name="input_6" id="input_1_6" type="hidden" value="keep-me"></div>
<div class="gfield two-inputs vt_last_utm_source"><input name="input_7" type="hidden" value=""><input name="input_8" type="hidden" value=""></div>
</form>
<!-- /wp:html -->';
$out['markup'] = vt_page( 'vantage-markup-test', 'Vantage Markup Test', $html );

/* ---- Iframe forms: a Pardot form (allowlisted), a video (not), a look-alike domain (not), and a CF7 form ---- */
$iframes = '<!-- wp:html -->
<iframe id="sl-pardot" src="https://go.pardot.com/l/123/2026-01-01/abc?existing=1" width="400" height="300"></iframe>
<iframe id="sl-yt" src="https://www.youtube.com/embed/xyz" width="400" height="300"></iframe>
<iframe id="sl-evil" src="https://go.pardot.com.evil.test/x" width="400" height="300"></iframe>
<!-- /wp:html -->';
if ( isset( $cf ) ) {
	$iframes .= "\n[contact-form-7 id=\"" . $cf->id() . "\"]";
}
$out['iframe'] = vt_page( 'vantage-iframe-test', 'Vantage Iframe Test', $iframes );

echo wp_json_encode( $out ), "\n";
