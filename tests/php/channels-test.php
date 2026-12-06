<?php
/**
 * Channel classification (Vantage_Reports::classify):
 *   - AI chat and answer engines are medium "ai" (#69): by referrer host, by
 *     Android app, and by the utm_source AI apps add when there's no medium
 *   - gemini.google.com is AI, not Google search (#70)
 *   - a medium the site owner set is kept; look-alike hosts are referrals
 *   - the rules that were there before still hold (search, email, social,
 *     click ids, internal, direct)
 *   - the visits report (cookieless counts) uses the same rules
 *
 * Usage: php tests/php/channels-test.php
 *
 * @package Vantage
 */

require __DIR__ . '/bootstrap.php';

/** Channel label for a touch made of the given fields. */
function vt_ch( array $t, $group_by = 'source' ) {
	$t += array( 'utm_source' => null, 'utm_medium' => null, 'utm_campaign' => null, 'click_ids' => null, 'referrer' => null );
	return Vantage_Reports::classify( $t, $group_by )['channel'];
}

$own = home_url( '/pricing/' );

$cases = array(
	// AI by referrer.
	array( 'ChatGPT', array( 'referrer' => 'https://chatgpt.com/' ), 'chatgpt / ai' ),
	array( 'ChatGPT, old host', array( 'referrer' => 'https://chat.openai.com/c/123' ), 'chatgpt / ai' ),
	array( 'Perplexity with www', array( 'referrer' => 'https://www.perplexity.ai/search' ), 'perplexity / ai' ),
	array( 'Claude', array( 'referrer' => 'https://claude.ai/' ), 'claude / ai' ),
	array( 'Gemini is not Google search (#70)', array( 'referrer' => 'https://gemini.google.com/app' ), 'gemini / ai' ),
	array( 'Copilot', array( 'referrer' => 'https://copilot.microsoft.com/' ), 'copilot / ai' ),
	array( 'DeepSeek', array( 'referrer' => 'https://chat.deepseek.com/' ), 'deepseek / ai' ),
	array( 'ChatGPT Android app', array( 'referrer' => 'android-app://com.openai.chatgpt/' ), 'chatgpt / ai' ),
	array( 'Claude Android app', array( 'referrer' => 'android-app://com.anthropic.claude/' ), 'claude / ai' ),
	// AI by utm_source, no medium.
	array( 'utm_source=chatgpt.com (what ChatGPT adds)', array( 'utm_source' => 'chatgpt.com' ), 'chatgpt / ai' ),
	array( 'utm_source in capitals', array( 'utm_source' => 'ChatGPT.com' ), 'chatgpt / ai' ),
	array( 'utm_source=perplexity', array( 'utm_source' => 'perplexity' ), 'perplexity / ai' ),
	array( 'utm_source=www.perplexity.ai', array( 'utm_source' => 'www.perplexity.ai' ), 'perplexity / ai' ),
	array( 'AI with a campaign, grouped by campaign', array( 'utm_source' => 'chatgpt.com', 'utm_campaign' => 'spring' ), 'chatgpt / ai · spring', 'campaign' ),
	// Kept as they are.
	array( 'owner-set medium kept', array( 'utm_source' => 'chatgpt.com', 'utm_medium' => 'cpc' ), 'chatgpt.com / cpc' ),
	array( 'other source without medium unchanged', array( 'utm_source' => 'newsletter' ), 'newsletter / (not set)' ),
	array( 'UTMs beat an AI referrer', array( 'utm_source' => 'linkedin', 'utm_medium' => 'social', 'referrer' => 'https://chatgpt.com/' ), 'linkedin / social' ),
	array( 'look-alike host is a referral', array( 'referrer' => 'https://notchatgpt.com/' ), 'notchatgpt.com / referral' ),
	array( 'look-alike subdomain is a referral', array( 'referrer' => 'https://claude.ai.example.com/' ), 'claude.ai.example.com / referral' ),
	array( 'openai.com (the company site) is a referral', array( 'referrer' => 'https://openai.com/blog/' ), 'openai.com / referral' ),
	// Rules from before.
	array( 'Google search', array( 'referrer' => 'https://www.google.com/' ), 'google / organic' ),
	array( 'Google search, country domain', array( 'referrer' => 'https://news.google.co.uk/' ), 'google / organic' ),
	array( 'Bing search', array( 'referrer' => 'https://www.bing.com/' ), 'bing / organic' ),
	array( 'Google Docs is not search', array( 'referrer' => 'https://docs.google.com/document/d/1' ), 'docs.google.com / referral' ),
	array( 'Gmail web', array( 'referrer' => 'https://mail.google.com/' ), 'gmail / email' ),
	array( 'Gmail Android app', array( 'referrer' => 'android-app://com.google.android.gm/' ), 'gmail / email' ),
	array( 'LinkedIn', array( 'referrer' => 'https://www.linkedin.com/feed/' ), 'linkedin / social' ),
	array( 'gclid without UTMs', array( 'click_ids' => '{"gclid":"x"}' ), 'google / cpc' ),
	array( 'other site', array( 'referrer' => 'https://example.com/post' ), 'example.com / referral' ),
	array( 'own site is direct', array( 'referrer' => $own ), '(direct)' ),
	array( 'nothing is direct', array(), '(direct)' ),
);

foreach ( $cases as $c ) {
	$got = vt_ch( $c[1], isset( $c[3] ) ? $c[3] : 'source' );
	vt_check( $c[0], $c[2] === $got, $got );
}

// The visits report (cookieless counts: host-only referrer) uses the same rules.
global $wpdb;
$e    = Vantage_Schema::table( 'entries' );
$hour = '2001-05-01 10:00:00';
$rows = array(
	array( 'ref_host' => 'chatgpt.com', 'utm_source' => null, 'visits' => 3 ),
	array( 'ref_host' => 'gemini.google.com', 'utm_source' => null, 'visits' => 2 ),
	array( 'ref_host' => null, 'utm_source' => 'chatgpt.com', 'visits' => 4 ),
);
try {
	foreach ( $rows as $r ) {
		$wpdb->insert( $e, array( 'hour' => $hour, 'dims' => md5( wp_json_encode( $r ) ), 'utm_source' => $r['utm_source'], 'ref_host' => $r['ref_host'], 'visits' => $r['visits'] ) );
	}
	$rep = Vantage_Reports::visits( array( 'start' => '2001-05-01', 'end' => '2001-05-01' ) );
	$by  = wp_list_pluck( $rep['rows'], 'visits', 'channel' );
	vt_check( 'visits report: AI referrers and utm_source in one channel each', array( 'chatgpt / ai' => 7, 'gemini / ai' => 2 ) === $by, wp_json_encode( $by ) );
} finally {
	$wpdb->query( $wpdb->prepare( "DELETE FROM `$e` WHERE hour = %s", $hour ) ); // phpcs:ignore WordPress.DB
}

vt_done();
