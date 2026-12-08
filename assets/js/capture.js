/**
 * Vantage capture library.
 *
 * Framework-agnostic on purpose: it reads optional config from
 * window.VantageConfig but has safe defaults, so this exact file runs on
 * WordPress, a headless front end, or any plain HTML page. It has NO WordPress
 * coupling. Phase 2 adds the POST-to-endpoint transport where marked.
 *
 * What it does (Phase 1):
 *   - ensures a first-party anonymous id cookie (vt_anon)
 *   - reads UTMs + ad click ids + referrer from the current URL
 *   - appends a "touch" to a first-party touch list (localStorage, cookie fallback):
 *     every campaign hit (UTMs or an ad click id), the first-ever visit, and
 *     every return visit from another site (organic search, social, referral)
 *   - skips automated browsers, and waits for prerendered pages to be shown
 *   - skips browsers marked as opted out (site staff; ?vantage_optout=1, undo =0)
 *   - waits for consent where the site requires it (WP Consent API, or the
 *     site's own signal: window.vantageConsent = true / a vantage:consent event);
 *     until then it stores nothing and sends no id, and a withdrawn consent
 *     deletes what it stored in this browser
 *   - without consent (consent.without): counts the visit with one hit that
 *     carries no id ('count', 'full'), and on the page the visitor landed on
 *     puts that page's campaign in a hidden vt_ctx form field and the CRM
 *     fields, so a form sent from it is credited ('full'); iframe forms
 *     (iframe-attribution.js) get the same campaign in their URL. Nothing
 *     is stored.
 *   - preserves first touch (list is append-only) and dedupes refreshes
 *   - adds a hidden vt_anon_id field to every form (including forms added later)
 *   - fills any existing vt_first_* / vt_last_* CRM fields with attribution
 *   - fires a `vantage:ready` event on document when done
 *
 * Inspect in devtools:  window.Vantage.getTouches()  /  .getAnonId()  /  .getAttribution()
 */
(function (window, document) {
	'use strict';

	var defaults = {
		endpoint: null,            // host-injected; transport POSTs here (no nonce: cache-safe)
		cookieName: 'vt_anon',     // anonymous visitor id
		storageKey: 'vt_touches',  // touch list
		sentKey: 'vt_sent',        // how many touches have been sent
		optoutKey: 'vt_optout',    // "1" = never capture in this browser (staff)
		cookieDays: 365,
		// auto: follow the WP Consent API if the page has it, else capture.
		// require: capture only after a consent signal. off: ignore signals.
		// api: the host has the WP Consent API, whose script may print later.
		// without: what happens before consent. full: count the visit and
		// credit a form on the landing page; count: count only; none: nothing.
		consent: { mode: 'auto', category: 'statistics', api: false, without: 'full' },
		hitEndpoint: null,         // host-injected; cookieless visit counter
		dedupeMinutes: 30,         // identical touch within this window is ignored
		debug: false,
		clickIdKeys: [
			'gclid', 'wbraid', 'gbraid', 'dclid', 'fbclid', 'msclkid',
			'ttclid', 'li_fat_id', 'twclid', 'epik', 'sccid'
		],
		// Referrers that are a step inside the visit, not a new source: a
		// return from a payment or sign-in page must not steal last-touch credit.
		// Query parameters dropped from URLs before storing (no personal data).
		// The host passes its full, filterable list; this is the core of it.
		piiParams: [
			'email', 'e', 'em', 'mail', 'email_address', 'name', 'fname', 'lname',
			'first_name', 'last_name', 'phone', 'tel', 'mobile', 'mc_eid', '_hsenc',
			'_hsmi', '_kx', 'mkt_tok', 'vgo_ee', 'token', 'access_token', 'key',
			'password', 'code', 'session'
		],
		ignoreReferrers: [
			'paypal.com', 'stripe.com', 'pay.google.com', 'accounts.google.com',
			'appleid.apple.com', 'login.microsoftonline.com', 'login.live.com'
		]
	};

	var cfg = merge(defaults, window.VantageConfig || {});
	// Host-supplied additions extend (never replace) the built-in exclusions.
	if (Object.prototype.toString.call(cfg.extraIgnoreReferrers) === '[object Array]') {
		cfg.ignoreReferrers = cfg.ignoreReferrers.concat(cfg.extraIgnoreReferrers);
	}

	function merge(a, b) {
		var out = {}, k;
		for (k in a) { if (has(a, k)) { out[k] = a[k]; } }
		for (k in b) { if (has(b, k)) { out[k] = b[k]; } }
		return out;
	}
	function has(o, k) { return Object.prototype.hasOwnProperty.call(o, k); }

	function uuid() {
		if (window.crypto && window.crypto.randomUUID) {
			try { return window.crypto.randomUUID(); } catch (e) {}
		}
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
			var r = (Math.random() * 16) | 0;
			var v = c === 'x' ? r : (r & 0x3) | 0x8;
			return v.toString(16);
		});
	}

	/* ---- Cookies (first-party) ---- */
	function setCookie(name, value, days) {
		var exp = '';
		if (days) {
			var d = new Date();
			d.setTime(d.getTime() + days * 864e5);
			exp = '; expires=' + d.toUTCString();
		}
		// Secure on https pages, like the copy the server sets (#73).
		var secure = window.location && window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = name + '=' + encodeURIComponent(value) + exp + '; path=/; SameSite=Lax' + secure;
	}
	function getCookie(name) {
		var m = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
		return m ? decodeURIComponent(m[1]) : null;
	}

	/* ---- Storage: localStorage with cookie fallback, all guarded ---- */
	function storeGet(key) {
		try {
			var v = window.localStorage.getItem(key);
			if (v !== null) { return v; }
		} catch (e) {}
		return getCookie(key);
	}
	function storeSet(key, value) {
		var ok = false;
		try { window.localStorage.setItem(key, value); ok = true; } catch (e) {}
		if (!ok) { setCookie(key, value, cfg.cookieDays); }
	}

	/* ---- Anonymous visitor id ---- */
	function getAnonId() {
		var id = getCookie(cfg.cookieName);
		// Never create an id while not capturing (no consent, or withdrawn):
		// the devtools API and add-ons can call this at any time.
		if (!id && !active) { return null; }
		if (!id) {
			id = uuid();
			setCookie(cfg.cookieName, id, cfg.cookieDays);
		}
		return id;
	}

	/* ---- URL parsing ---- */
	function queryParams() {
		var params = {};
		var qs = window.location.search.replace(/^\?/, '');
		if (!qs) { return params; }
		qs.split('&').forEach(function (pair) {
			var kv = pair.split('=');
			if (!kv[0]) { return; }
			var key = decodeURIComponent(kv[0]).toLowerCase();
			params[key] = decodeURIComponent((kv[1] || '').replace(/\+/g, ' '));
		});
		return params;
	}

	/* ---- Personal data out of stored values (same rules as the server) ---- */
	var EMAIL_RE = /[A-Z0-9._%+\-]+@[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)*\.[A-Z]{2,}/gi;
	function dec(v) { try { return decodeURIComponent(v.replace(/\+/g, ' ')); } catch (e) { return v; } }
	function hasEmail(v) { EMAIL_RE.lastIndex = 0; return EMAIL_RE.test(dec(v)); }
	function scrubEmail(v) { return v ? String(v).replace(EMAIL_RE, '[email]') : v; }

	/**
	 * Drop the #fragment; an email in a path segment becomes [email]; drop query
	 * parameters on the PII list or with an email in them. keepQuery=false drops
	 * the whole query (referrers: only the host is used).
	 */
	function cleanUrl(url, keepQuery) {
		if (!url) { return url; }
		url = String(url).split('#')[0];
		var q = url.indexOf('?');
		var query = q === -1 ? '' : url.slice(q + 1);
		var base = q === -1 ? url : url.slice(0, q);
		var m = base.match(/^([a-z][a-z0-9+.\-]*:\/\/[^\/]*)(.*)$/i);
		var head = m ? m[1] : '', path = m ? m[2] : base;
		path = path.replace(/[^\/]+/g, function (seg) { return hasEmail(seg) ? '[email]' : seg; });
		base = head + path;
		if (!keepQuery || !query) { return base; }
		var drop = cfg.piiParams || [];
		var keep = query.split('&').filter(function (pair) {
			if (!pair) { return false; }
			var eq = pair.indexOf('=');
			var key = dec(eq === -1 ? pair : pair.slice(0, eq)).toLowerCase();
			var val = eq === -1 ? '' : pair.slice(eq + 1);
			return drop.indexOf(key) === -1 && !hasEmail(key) && !hasEmail(val);
		});
		return keep.length ? base + '?' + keep.join('&') : base;
	}

	// Same lengths the server keeps (191 for UTMs and click ids, 2000 for URLs).
	// Also keeps any one touch far below the 60 KB batch size, so an absurd URL
	// can't block the send queue.
	function cut(v, max) { return (v && v.length > max) ? v.slice(0, max) : v; }

	function buildCandidate() {
		var p = queryParams();
		var clickIds = {};
		cfg.clickIdKeys.forEach(function (k) { if (p[k]) { clickIds[k] = cut(scrubEmail(p[k]), 191); } });

		var hasUtm = !!(p.utm_source || p.utm_medium || p.utm_campaign || p.utm_term || p.utm_content);
		var hasClick = false, kk;
		for (kk in clickIds) { if (has(clickIds, kk)) { hasClick = true; break; } }

		return {
			touch: {
				utm_source: cut(scrubEmail(p.utm_source), 191) || null,
				utm_medium: cut(scrubEmail(p.utm_medium), 191) || null,
				utm_campaign: cut(scrubEmail(p.utm_campaign), 191) || null,
				utm_term: cut(scrubEmail(p.utm_term), 191) || null,
				utm_content: cut(scrubEmail(p.utm_content), 191) || null,
				click_ids: hasClick ? clickIds : null,
				referrer: cut(cleanUrl(document.referrer, false), 2000) || null,
				landing_url: cut(cleanUrl(window.location.href, true), 2000),
				time: new Date().toISOString()
			},
			hasAttribution: (hasUtm || hasClick)
		};
	}

	/* ---- Touch list ---- */
	function getTouches() {
		var raw = storeGet(cfg.storageKey);
		if (!raw) { return []; }
		try { return JSON.parse(raw) || []; } catch (e) { return []; }
	}
	function saveTouches(list) { storeSet(cfg.storageKey, JSON.stringify(list)); }

	function getSentCount() {
		var v = parseInt(storeGet(cfg.sentKey), 10);
		return isNaN(v) ? 0 : v;
	}
	function setSentCount(n) { storeSet(cfg.sentKey, String(n)); }

	/**
	 * Send any touches not yet delivered to the server. Flushes the backlog
	 * (including touches captured before the endpoint existed) plus new ones.
	 * No endpoint configured => no-op, so this file stays framework-agnostic.
	 */
	function sync(anonId) {
		if (!active || !cfg.endpoint || !window.fetch) { return; }
		var list = getTouches();
		var sent = getSentCount();
		// Batches match the server's limits (20 touches, 64 KB body) and the
		// browser's 64 KB cap on keepalive bodies. Sending everything at once
		// lost touches past 20 and could fail forever on a large backlog.
		var unsent = list.slice(sent, sent + 20);
		while (unsent.length > 1 && JSON.stringify({ anon_id: anonId, touches: unsent }).length > 60000) {
			unsent.pop();
		}
		if (!unsent.length) { return; }

		var total = sent + unsent.length;
		// No X-WP-Nonce: a nonce baked into a cached page goes stale and makes
		// WordPress reject the request before Vantage sees it.
		var headers = { 'Content-Type': 'application/json' };

		window.fetch(cfg.endpoint, {
			method: 'POST',
			headers: headers,
			credentials: 'same-origin',
			// The endpoint checks that requests come from this site. Under a
			// page-wide Referrer-Policy: no-referrer the Fetch spec says Origin
			// becomes "null" (Chrome still sends it; other browsers may not), so
			// pin the policy for this same-origin request. Sends nothing to
			// other sites.
			referrerPolicy: 'same-origin',
			keepalive: true,
			body: JSON.stringify({ anon_id: anonId, touches: unsent })
		}).then(function (res) {
			if (res && res.ok) {
				setSentCount(total); // mark everything through this batch as sent
				if (cfg.debug && window.console) {
					window.console.debug('[Vantage] synced ' + unsent.length + ' touch(es)');
				}
				if (total < getTouches().length) { sync(anonId); } // next batch
			}
		}).catch(function () {
			// Leave sent count unchanged; retry on next page load.
		});
	}

	function sameSource(a, b) {
		var same = a && b &&
			a.utm_source === b.utm_source &&
			a.utm_medium === b.utm_medium &&
			a.utm_campaign === b.utm_campaign &&
			a.utm_term === b.utm_term &&
			a.utm_content === b.utm_content &&
			JSON.stringify(a.click_ids) === JSON.stringify(b.click_ids);
		// Without UTMs or click ids, the referring site is the source.
		if (same && !a.utm_source && !a.utm_medium && !a.click_ids) {
			same = refHost(a.referrer) === refHost(b.referrer);
		}
		return same;
	}

	/* ---- Referrers ---- */
	function bareHost(h) { return String(h || '').toLowerCase().replace(/^www\./, ''); }
	function refHost(url) {
		if (!url) { return ''; }
		var m = String(url).match(/^[a-z][a-z0-9+.-]*:\/\/([^\/?#:]+)/i);
		return m ? bareHost(m[1]) : '';
	}
	function hostMatches(host, domain) {
		return host === domain || host.slice(-(domain.length + 1)) === '.' + domain;
	}
	/** A referrer from another site that counts as a new source. */
	function isExternalReferrer(url) {
		var host = refHost(url);
		if (!host || host === bareHost(window.location.hostname)) { return false; }
		for (var i = 0; i < cfg.ignoreReferrers.length; i++) {
			if (hostMatches(host, bareHost(cfg.ignoreReferrers[i]))) { return false; }
		}
		return true;
	}

	function isDuplicate(candidate, list) {
		if (!list.length) { return false; }
		var last = list[list.length - 1];
		if (!sameSource(candidate, last)) { return false; }
		var lastTime = Date.parse(last.time) || 0;
		var now = Date.parse(candidate.time) || Date.now();
		return (now - lastTime) < cfg.dedupeMinutes * 60000;
	}

	/* ---- Attribution summary (first/last touch) ---- */
	// Keys match the CRM fields documented in the user guide.
	var UTM_PARTS = ['source', 'medium', 'campaign', 'term', 'content'];

	/**
	 * Values come from URLs anyone can craft and end up in CRM records, so they
	 * are cleaned like the server's sanitize_text_field: no tags, no control
	 * characters, whitespace collapsed, and capped (255 = common CRM text limit).
	 */
	function cleanValue(v, max) {
		v = String(v)
			.replace(/<[^>]*>?/g, '')
			.replace(/[\u0000-\u001f\u007f]+/g, ' ')
			.replace(/\s+/g, ' ')
			.replace(/^\s+|\s+$/g, '');
		return v.length > max ? v.slice(0, max) : v;
	}

	/** The values Vantage can fill, by value key (see the host's field config). */
	function attributionValues(list) {
		var v = {};
		if (!list.length) { return v; }
		var first = list[0], last = list[list.length - 1];
		var set = function (k, val, max) {
			if (!val) { return; }
			val = cleanValue(val, max || 255);
			if (val) { v[k] = val; }
		};
		UTM_PARTS.forEach(function (p) {
			set('first_utm_' + p, first['utm_' + p]);
			set('last_utm_' + p, last['utm_' + p]);
		});
		set('first_landing', first.landing_url, 2000);
		set('last_referrer', last.referrer, 2000);
		v.touch_count = String(list.length);
		// Click ids: the latest one seen of each kind (what ad platforms'
		// offline conversion imports want), not only the last touch's.
		cfg.clickIdKeys.forEach(function (k) {
			for (var i = list.length - 1; i >= 0; i--) {
				if (list[i].click_ids && list[i].click_ids[k]) { set('click_' + k, list[i].click_ids[k]); return; }
			}
		});
		return v;
	}

	/**
	 * Field name -> value, for every name the host configured (cfg.fields.names:
	 * the customer's own names, standard utm_* / click id names, vt_* names).
	 * Without a host config: Vantage's own vt_* names.
	 */
	function getAttribution() {
		// Without consent: only this page's campaign, if it's an entry page.
		var list = active ? getTouches() : (passiveOn() ? [here.touch] : []);
		var out = {};
		if (!list.length) { return out; }
		var v = attributionValues(list);
		var names = fieldNames();
		for (var n in names) {
			if (has(names, n) && has(v, names[n])) { out[n] = v[names[n]]; }
		}
		return out;
	}

	function fieldNames() {
		var f = cfg.fields && cfg.fields.names;
		if (f && typeof f === 'object' && !(f instanceof Array)) { return f; }
		var own = { vt_first_landing: 'first_landing', vt_last_referrer: 'last_referrer', vt_touch_count: 'touch_count' };
		UTM_PARTS.forEach(function (p) {
			own['vt_first_utm_' + p] = 'first_utm_' + p;
			own['vt_last_utm_' + p] = 'last_utm_' + p;
		});
		return own;
	}

	var FILLABLE = 'input:not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([type=file]), textarea';

	/**
	 * The fields in `scope` that stand for name `k`. Form builders rename
	 * their inputs, so a field "called" utm_source can look like:
	 *   name="k"                      plain HTML, CF7, Fluent
	 *   name="anything[k]"            Elementor (form_fields[k]), array-style names
	 *   id="k", "form-field-k", "field_k"   Elementor, Formidable
	 *   class="k" on the input        e.g. Ninja "element" class
	 *   class="k" on a wrapper with exactly one fillable input
	 *                                 Gravity / WPForms / Formidable "CSS class" setting
	 * Vantage's own vt_* names also match any id ending "-k" / "_k" (they
	 * can't be confused with each other). Other names match exactly, so
	 * utm_source never fills a customer's "original_utm_source".
	 */
	function fieldsFor(scope, k) {
		var found = [], seen = [], i, el, inner, els;
		var add = function (e) {
			if (seen.indexOf(e) === -1 && e.matches && e.matches(FILLABLE)) { seen.push(e); found.push(e); }
		};
		// Names reach here from the host config; anything that isn't a plain
		// name could break the selector, so it's skipped.
		if (!/^[A-Za-z_][A-Za-z0-9_\-]*$/.test(k)) { return found; }
		var ids = k.indexOf('vt_') === 0
			? '[id="' + k + '"], [id$="-' + k + '"], [id$="_' + k + '"]'
			: '[id="' + k + '"], [id="form-field-' + k + '"], [id="field_' + k + '"]';
		try {
			els = scope.querySelectorAll('[name="' + k + '"], [name$="[' + k + ']"], ' + ids + ', .' + k);
		} catch (e) { return found; }
		for (i = 0; i < els.length; i++) {
			el = els[i];
			if (el.matches && el.matches(FILLABLE)) {
				add(el);
			} else {
				inner = el.querySelectorAll(FILLABLE);
				if (inner.length === 1) { add(inner[0]); }
			}
		}
		return found;
	}

	/**
	 * Fill any existing fields that stand for the CRM keys (vt_first_utm_source,
	 * ...) inside `scope`. Never creates fields and never overwrites a non-empty value.
	 */
	var filled = []; // fields this script filled, so a consent withdrawal can empty them

	function fillFields(scope) {
		scope = scope || document;
		var attr = getAttribution();
		var k, i, els, el, ev;
		for (k in attr) {
			if (!has(attr, k)) { continue; }
			els = fieldsFor(scope, k);
			for (i = 0; i < els.length; i++) {
				el = els[i];
				if (el.value) { continue; }
				el.value = attr[k];
				filled.push({ el: el, value: attr[k] });
				// Let form libraries that track their own state notice the change.
				try {
					ev = document.createEvent('HTMLEvents');
					ev.initEvent('input', true, false); el.dispatchEvent(ev);
					ev = document.createEvent('HTMLEvents');
					ev.initEvent('change', true, false); el.dispatchEvent(ev);
				} catch (e) {}
			}
		}
	}

	/* ---- Hidden-field injection for native forms ---- */
	// Adds a hidden vt_anon_id input to a form so the server can tie a
	// submission back to this visitor. Idempotent.
	function prepareForm(form, anonId) {
		if (!form.querySelector('input[name="vt_anon_id"]')) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = 'vt_anon_id';
			input.value = anonId;
			form.appendChild(input);
		}
		fillFields(form);
	}

	function prepareForms(scope, anonId) {
		var forms = scope.tagName === 'FORM' ? [scope] : scope.getElementsByTagName('form');
		for (var i = 0; i < forms.length; i++) { prepareForm(forms[i], anonId); }
	}

	/**
	 * Without consent: this page's campaign (one touch) in a hidden vt_ctx
	 * field, plus the CRM fields. A form field only; nothing is stored.
	 */
	function prepareFormPassive(form) {
		if (!form.querySelector('input[name="vt_ctx"]')) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = 'vt_ctx';
			input.value = JSON.stringify(here.touch);
			form.appendChild(input);
		}
		fillFields(form);
	}
	function prepareFormsPassive(scope) {
		var forms = scope.tagName === 'FORM' ? [scope] : scope.getElementsByTagName('form');
		for (var i = 0; i < forms.length; i++) { prepareFormPassive(forms[i]); }
	}
	function removeAll(selector) {
		var els = document.querySelectorAll(selector);
		for (var i = 0; i < els.length; i++) { els[i].parentNode.removeChild(els[i]); }
	}

	// Forms added after load (popups, AJAX-rendered embeds) get the same treatment.
	var watching = false;
	function watchForms() {
		if (watching || !window.MutationObserver) { return; }
		watching = true;
		new window.MutationObserver(function (mutations) {
			if (!active && !passiveOn()) { return; }
			var anonId = active ? getAnonId() : null;
			for (var m = 0; m < mutations.length; m++) {
				var added = mutations[m].addedNodes;
				for (var i = 0; i < added.length; i++) {
					if (added[i].nodeType !== 1) { continue; }
					if (active) { prepareForms(added[i], anonId); } else { prepareFormsPassive(added[i]); }
				}
			}
		}).observe(document.documentElement, { childList: true, subtree: true });
	}

	/* ---- Devtools / add-on API (also used without consent: Ninja Forms' bridge) ---- */
	function exposeApi() {
		window.Vantage = window.Vantage || {};
		window.Vantage.getAnonId = getAnonId;
		window.Vantage.getTouches = getTouches;
		window.Vantage.getSentCount = getSentCount;
		window.Vantage.getAttribution = getAttribution;
		window.Vantage.fillFields = fillFields;
		window.Vantage.cleanUrl = cleanUrl;
		window.Vantage.sync = function () { if (active) { sync(getAnonId()); } };
		window.Vantage.config = cfg;
		window.Vantage.reset = function () {
			try {
				window.localStorage.removeItem(cfg.storageKey);
				window.localStorage.removeItem(cfg.sentKey);
			} catch (e) {}
			setCookie(cfg.storageKey, '', -1);
			setCookie(cfg.sentKey, '', -1);
			setCookie(cfg.cookieName, '', -1);
		};
	}

	/* ---- Main ---- */
	function record() {
		var anonId = getAnonId();
		var built = buildCandidate();
		var list = getTouches();

		var shouldRecord = false;
		if (built.hasAttribution) {
			// A campaign hit: record unless it's a refresh dupe.
			shouldRecord = !isDuplicate(built.touch, list);
		} else if (list.length === 0) {
			// First ever visit with no params: capture the organic/direct entry.
			shouldRecord = true;
		} else if (isExternalReferrer(built.touch.referrer)) {
			// A return visit from another site (search, social, referral) is a
			// new touch. Direct returns and internal navigation are not.
			shouldRecord = !isDuplicate(built.touch, list);
		}

		if (shouldRecord) {
			list.push(built.touch);
			saveTouches(list);
			if (cfg.debug && window.console) {
				window.console.debug('[Vantage] touch recorded', built.touch);
			}
		}

		// Tie form submissions back to this visitor, and fill CRM fields.
		prepareForms(document, anonId);
		watchForms();

		// Deliver any unsent touches to the server (no-op without an endpoint).
		sync(anonId);

		exposeApi();

		// Let add-ons (e.g. iframe attribution) know the API is ready.
		try {
			var ready = document.createEvent('Event');
			ready.initEvent('vantage:ready', false, false);
			document.dispatchEvent(ready);
		} catch (e) {}
	}

	/**
	 * Opt-out marker. The host sets it for logged-in staff; anyone can set it
	 * with ?vantage_optout=1 (e.g. staff on a phone that never logs in) and
	 * clear it with ?vantage_optout=0. Read from the URL, so cache-safe.
	 */
	function optedOut() {
		var m = window.location.search.match(/[?&]vantage_optout=([01])(?:&|$)/);
		if (m) {
			if (m[1] === '1') {
				storeSet(cfg.optoutKey, '1');
			} else {
				try { window.localStorage.removeItem(cfg.optoutKey); } catch (e) {}
				setCookie(cfg.optoutKey, '', -1);
			}
		}
		return storeGet(cfg.optoutKey) === '1';
	}

	/* ---- Consent (#33) ---- */
	var active = false; // capturing right now
	var here = null;    // this page view: { touch, hasAttribution, entry }

	/**
	 * Did the visitor enter the site on this page view? A campaign link, a
	 * link from another site, or a direct visit (no referrer). Not a click
	 * from another page of this site, a reload, or back/forward. Read from the
	 * URL and the browser's navigation entry: nothing stored.
	 */
	function isEntry(built) {
		try {
			var nav = window.performance && window.performance.getEntriesByType && window.performance.getEntriesByType('navigation')[0];
			if (nav && (nav.type === 'reload' || nav.type === 'back_forward')) { return false; }
		} catch (e) {}
		if (built.hasAttribution) { return true; }
		var ref = built.touch.referrer;
		return !ref || isExternalReferrer(ref);
	}

	function without() { return (cfg.consent && cfg.consent.without) || 'full'; }

	/** Credit a form on this page without consent? */
	function passiveOn() { return !active && without() === 'full' && !!here && here.entry; }

	/* Cookieless visit counter: one hit per entry, no id, nothing stored. */
	var hitDone = false, hitTimer = null;
	function sendHit(consented) {
		if (hitDone || !here || !here.entry || !cfg.hitEndpoint || !window.fetch) { return; }
		if (!consented && without() === 'none') { return; }
		hitDone = true;
		if (hitTimer) { window.clearTimeout(hitTimer); }
		var t = here.touch, click = '';
		if (t.click_ids) { for (var k in t.click_ids) { if (has(t.click_ids, k)) { click = k; break; } } }
		try {
			window.fetch(cfg.hitEndpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				// No cookies: the hit must not be linkable to a visitor.
				credentials: 'omit',
				referrerPolicy: 'same-origin',
				keepalive: true,
				body: JSON.stringify({
					utm_source: t.utm_source, utm_medium: t.utm_medium, utm_campaign: t.utm_campaign,
					click: click, referrer: t.referrer, consent: !!consented
				})
			}).catch(function () {});
		} catch (e) {}
	}
	/**
	 * Count the visit once. With consent at once; otherwise wait a little for
	 * the visitor to answer the banner, so the count says whether they agreed:
	 * consent on this page sends it then, leaving the page or 30 s sends it as
	 * "without consent".
	 */
	function armHit() {
		if (hitDone || hitTimer || !here || !here.entry) { return; }
		var later = function () { sendHit(active); };
		hitTimer = window.setTimeout(later, 30000);
		document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { later(); } });
		window.addEventListener('pagehide', later);
	}

	/** Without consent: this page's campaign on its forms (full mode only). */
	function passive() {
		if (!passiveOn()) { return; }
		exposeApi();
		var run = function () {
			if (!passiveOn()) { return; }
			prepareFormsPassive(document);
			watchForms();
		};
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', run);
		} else {
			run();
		}
	}

	/**
	 * May this visitor be tracked? Checked on start and whenever a consent
	 * signal changes. Same config for every visitor (cache-safe); the answer
	 * comes from this browser only.
	 */
	function consentGranted() {
		var c = cfg.consent || {};
		if (c.mode === 'off') { return true; }
		// The site's own signal, for banners that don't use the WP Consent API.
		if (typeof window.vantageConsent === 'boolean') { return window.vantageConsent; }
		if (typeof window.wp_has_consent === 'function') {
			// The banner decides the consent type later in this page load
			// (e.g. after a region lookup): wait for wp_consent_type_defined.
			if (window.waitfor_consent_hook && typeof window.wp_consent_type === 'undefined') { return false; }
			try { return !!window.wp_has_consent(c.category || 'statistics'); } catch (e) { return false; }
		}
		return c.mode !== 'require';
	}

	function fire(name) {
		// A flag too, for add-ons that load after this script and missed the event.
		if (name === 'vantage:waiting') { window.vantageWaiting = true; }
		try {
			var ev = document.createEvent('Event');
			ev.initEvent(name, false, false);
			document.dispatchEvent(ev);
		} catch (e) {}
	}

	function begin() {
		if (active) { return; }
		active = true;
		window.vantageWaiting = false;
		sendHit(true);
		removeAll('input[name="vt_ctx"]'); // the visitor id replaces it
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', function () { if (active) { record(); } });
		} else {
			record();
		}
	}

	/** Consent withdrawn: stop, and delete what this script stored or filled. */
	function withdraw() {
		active = false;
		try {
			window.localStorage.removeItem(cfg.storageKey);
			window.localStorage.removeItem(cfg.sentKey);
		} catch (e) {}
		setCookie(cfg.storageKey, '', -1);
		setCookie(cfg.sentKey, '', -1);
		setCookie(cfg.cookieName, '', -1);
		removeAll('input[name="vt_anon_id"]');
		filled.forEach(function (f) { if (f.el.value === f.value) { f.el.value = ''; } });
		filled = [];
		if (cfg.debug && window.console) { window.console.debug('[Vantage] consent withdrawn: stopped and cleared'); }
	}

	function evaluate() {
		if (consentGranted()) {
			begin();
		} else if (active) {
			withdraw();
			passive();
		} else {
			armHit();
			passive();
			// Add-ons (iframe attribution): with form credit on, this page's
			// campaign is available through the API (nothing stored, read from
			// the URL), so iframe forms get it in their URL like any form gets
			// vt_ctx. Otherwise let them stop waiting and load bare.
			fire(passiveOn() ? 'vantage:ready' : 'vantage:waiting');
			if (cfg.debug && window.console) { window.console.debug('[Vantage] waiting for consent'); }
		}
	}

	function start() {
		// Automated browsers (headless scrapers, test rigs, some ad verifiers)
		// announce themselves here. Not proof against a determined bot; the
		// server also filters by user agent.
		if (window.navigator && window.navigator.webdriver) { fire('vantage:waiting'); return; }
		if (optedOut()) {
			if (cfg.debug && window.console) { window.console.debug('[Vantage] opted out in this browser'); }
			fire('vantage:waiting');
			return;
		}
		var built = buildCandidate();
		here = { touch: built.touch, hasAttribution: built.hasAttribution, entry: isEntry(built) };
		// WP Consent API events, and the site's own signal:
		//   document.dispatchEvent(new CustomEvent('vantage:consent', { detail: { granted: true } }))
		document.addEventListener('wp_listen_for_consent_change', evaluate);
		document.addEventListener('wp_consent_type_defined', evaluate);
		document.addEventListener('vantage:consent', function (e) {
			if (e && e.detail && typeof e.detail.granted === 'boolean') { window.vantageConsent = e.detail.granted; }
			evaluate();
		});
		// The WP Consent API's script may come after this one: decide once the
		// page's scripts have run, so its answer isn't missed.
		var c = cfg.consent || {};
		if (c.api && c.mode !== 'off' && typeof window.wp_has_consent !== 'function' && document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', evaluate);
		} else {
			evaluate();
		}
	}

	// A prerendered page (Chrome speculation rules, search-result prerender)
	// runs scripts before anyone sees it, and may never be opened. Wait until
	// it is actually shown.
	if (document.prerendering) {
		document.addEventListener('prerenderingchange', start, { once: true });
	} else {
		start();
	}
})(window, document);
