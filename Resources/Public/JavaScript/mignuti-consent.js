/*!
 * Mignuti Consent for TYPO3 – self-hosted consent banner (GPL-2.0-or-later, Mignuti Media).
 * Port of the WordPress plugin mignuti-consent 1.0.3: opt-in state in the cookie "mignuti_consent",
 * Google Consent Mode v2 updates, release of blocked scripts/iframes, accessible banner + dialog,
 * optional Cookiebot compatibility (data-cookieconsent, data-cookieblock-src, window.Cookiebot), optional Microsoft
 * UET Consent Mode, dialog tabs with lazily loaded service details and the check for unclassified cookies.
 * No dependencies, no external requests.
 */
(function (w, d) {
	'use strict';

	var cfgEl = d.getElementById('mig-consent-config');
	if (!cfgEl || w.MignutiConsent) {
		return;
	}
	var C = {};
	try {
		C = JSON.parse(cfgEl.textContent || '{}');
	} catch (e) {
		return;
	}

	var COOKIE = 'mignuti_consent';
	var CATS = ['preferences', 'statistics', 'marketing'];
	var ALL = ['necessary'].concat(CATS);
	var VERSION = String(C.v || '1');
	var ENABLED = String(C.c || '000');
	var T = C.t || {};
	var COMPAT = !!C.cb;
	var me = d.currentScript;
	var NONCE = (me && me.nonce) || '';

	// Attribute names of the blocking markup (own + Cookiebot in the compatibility mode).
	var CAT_ATTRS = ['data-mignuti-consent'];
	var SRC_ATTRS = ['data-mignuti-src'];
	var OPT_PREFIX = ['mig-consent-'];
	if (COMPAT) {
		CAT_ATTRS.push('data-cookieconsent');
		SRC_ATTRS.push('data-cookieblock-src');
		OPT_PREFIX.push('cookieconsent-');
	}

	// --- State -------------------------------------------------------------
	// Cookie: <version>|<consent id>|<preferences><statistics><marketing>|<timestamp base36>

	function readState() {
		var m = d.cookie.match(/(?:^|; )mignuti_consent=([^;]*)/);
		var p = m ? decodeURIComponent(m[1]).split('|') : [];
		if (p[0] !== VERSION || !/^[01]{3}$/.test(p[2] || '') || !/^[a-f0-9]{32}$/.test(p[1] || '')) {
			return { decided: false, id: '', b: '000', t: 0 };
		}
		return { decided: true, id: p[1], b: mask(p[2]), t: parseInt(p[3], 36) || 0 };
	}

	function mask(bits) {
		var out = '';
		for (var i = 0; i < 3; i++) {
			out += bits.charAt(i) === '1' && ENABLED.charAt(i) === '1' ? '1' : '0';
		}
		return out;
	}

	function newId() {
		var a = new Uint8Array(16);
		var cr = w.crypto || w.msCrypto;
		if (cr && cr.getRandomValues) {
			cr.getRandomValues(a);
		} else {
			for (var i = 0; i < 16; i++) {
				a[i] = Math.floor(Math.random() * 256);
			}
		}
		return Array.prototype.map.call(a, function (x) { return (x < 16 ? '0' : '') + x.toString(16); }).join('');
	}

	var st = readState();
	var releasedSomething = false;

	function has(cat) {
		if (cat === 'necessary') {
			return true;
		}
		var i = CATS.indexOf(cat);
		return i > -1 && st.decided && st.b.charAt(i) === '1';
	}

	function decide(bits, action, source) {
		forgetSeen();
		var before = st.b;
		var wasDecided = st.decided;
		st = { decided: true, id: st.id || newId(), b: mask(bits), t: Date.now() };
		var secure = w.location.protocol === 'https:' ? '; Secure' : '';
		d.cookie = COOKIE + '=' + [VERSION, st.id, st.b, st.t.toString(36)].join('|') + '; path=/; max-age=' + ((parseInt(C.d, 10) || 365) * 86400) + '; SameSite=Lax' + secure;
		consentMode();
		log(action, source);
		scan();
		apply();
		announce(T.saved || '');
		syncCookiebot();
		fire('CookiebotOnConsentReady');
		fire(st.b === '000' ? 'CookiebotOnDecline' : 'CookiebotOnAccept');
		emit();
		// Withdrawn after a service already ran on this page: reload so it stops (scripts cannot be unloaded).
		var revoked = false;
		for (var i = 0; i < 3; i++) {
			if (before.charAt(i) === '1' && st.b.charAt(i) === '0') {
				revoked = true;
			}
		}
		if (wasDecided && revoked && releasedSomething) {
			w.setTimeout(function () { w.location.reload(); }, 300);
		}
	}

	function bitsAll(v) {
		return v ? '111' : '000';
	}

	// --- Google Consent Mode v2 ---------------------------------------------

	function gtag() {
		if (typeof w.gtag !== 'function') {
			w.gtag = function () { (w.dataLayer = w.dataLayer || []).push(arguments); };
		}
		w.gtag.apply(w, arguments);
	}

	function consentMode() {
		if (C.cm) {
			var g = function (c) { return has(c) ? 'granted' : 'denied'; };
			gtag('consent', 'update', {
				ad_storage: g('marketing'),
				ad_user_data: g('marketing'),
				ad_personalization: g('marketing'),
				analytics_storage: g('statistics'),
				functionality_storage: g('preferences'),
				personalization_storage: g('preferences')
			});
		}
		if (C.ue) {
			// Microsoft UET Consent Mode: default (denied) comes from the head snippet, here the current choice.
			(w.uetq = w.uetq || []).push('consent', 'update', { ad_storage: has('marketing') ? 'granted' : 'denied' });
		}
		if (COMPAT) {
			// Same dataLayer events as Cookiebot, for GTM triggers built for it.
			var dl = (w.dataLayer = w.dataLayer || []);
			for (var i = 0; i < CATS.length; i++) {
				if (has(CATS[i])) {
					dl.push({ event: 'cookie_consent_' + CATS[i] });
				}
			}
			dl.push({ event: 'cookie_consent_update' });
		}
	}

	// --- Consent log (same origin, no cookies besides the consent cookie) ---

	function log(action, source) {
		if (!C.l) {
			return;
		}
		var body = JSON.stringify({ id: st.id, v: VERSION, c: st.b, a: action, s: source, lang: (d.documentElement.lang || '').slice(0, 2).toLowerCase(), p: w.location.pathname });
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(C.l, new Blob([body], { type: 'text/plain' }))) {
				return;
			}
			if (w.fetch) {
				w.fetch(C.l, { method: 'POST', body: body, credentials: 'omit', keepalive: true, headers: { 'Content-Type': 'text/plain' } });
			}
		} catch (e) {}
	}

	function scan() {
		if (C.u && C.sv) {
			MX.scan({ url: C.sv, post: C.u });
		}
	}

	/* @mc-extras:start – generated from tools/consent-services/extras.js by sync.mjs, edit there */
// Shared by the WordPress plugin and the TYPO3 extension (same behaviour, same markup contract):
	// tabs in the settings dialog (WAI-ARIA tabs pattern), service details + "about cookies" loaded lazily on the
	// first opening of the dialog, copy button for the consent ID, and the check for unclassified cookies.
	// Markup contract (rendered by PHP): [role=tablist] > [role=tab][data-mc-tab][aria-controls],
	// [role=tabpanel], [data-mc-details] (data-error), [data-mc-about], button[data-mc-copy] (data-done).
	var MX = (function () {
		var data = null;
		var waiting = null;
		var SCAN_KEY = 'mignuti_consent_scan';

		function make(tag, cls, text) {
			var e = document.createElement(tag);
			if (cls) {
				e.className = cls;
			}
			if (text !== undefined && text !== null) {
				e.textContent = String(text);
			}
			return e;
		}

		function load(url, cb) {
			if (data) {
				cb(data);
				return;
			}
			if (waiting) {
				waiting.push(cb);
				return;
			}
			waiting = [cb];
			var done = function (j) {
				data = j && j.cats ? j : null;
				var q = waiting;
				waiting = null;
				for (var i = 0; i < q.length; i++) {
					q[i](data);
				}
			};
			if (!url || !window.fetch) {
				done(null);
				return;
			}
			window.fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
				.then(function (r) { return r.ok ? r.json() : null; })
				.then(done, function () { done(null); });
		}

		function safeUrl(u) {
			return typeof u === 'string' && /^https?:\/\//i.test(u) ? u : '';
		}

		function link(href, text) {
			var a = make('a', 'mig-consent-link', text);
			a.href = href;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			return a;
		}

		function row(dl, term, value) {
			if (!value) {
				return;
			}
			dl.appendChild(make('dt', '', term));
			var dd = make('dd');
			if (typeof value === 'string') {
				dd.textContent = value;
			} else {
				dd.appendChild(value);
			}
			dl.appendChild(dd);
		}

		function service(s, t) {
			var box = make('details', 'mig-consent-svc');
			var sum = make('summary', 'mig-consent-svc__name', s.n);
			box.appendChild(sum);
			var dl = make('dl', 'mig-consent-dl');
			row(dl, t.provider, s.p);
			row(dl, t.purpose, s.u);
			if (s.x) {
				row(dl, t.country, s.x + (s.f ? ' – ' + t.dpf : ''));
			}
			var pl = safeUrl(s.l);
			if (pl) {
				row(dl, t.privacy, link(pl, t.privacyLink));
			}
			box.appendChild(dl);
			var k = s.k || [];
			if (k.length) {
				box.appendChild(make('p', 'mig-consent-svc__h', t.cookies + ' (' + k.length + ')'));
				var ul = make('ul', 'mig-consent-cookies');
				for (var i = 0; i < k.length; i++) {
					var li = make('li');
					li.appendChild(make('span', 'mig-consent-cookie__name', k[i][0]));
					li.appendChild(make('span', 'mig-consent-cookie__meta', (t.types[k[i][1]] || k[i][1]) + ' · ' + (k[i][2] || t.perProvider)));
					if (k[i][3]) {
						li.appendChild(make('span', 'mig-consent-cookie__purpose', k[i][3]));
					}
					ul.appendChild(li);
				}
				box.appendChild(ul);
			} else {
				box.appendChild(make('p', 'mig-consent-svc__h', t.noCookies));
			}
			var cd = safeUrl(s.d);
			if (cd) {
				var p = make('p', 'mig-consent-svc__doc');
				p.appendChild(link(cd, t.cookieDoc));
				box.appendChild(p);
			}
			return box;
		}

		function renderDetails(host, d) {
			host.textContent = '';
			if (!d) {
				host.appendChild(make('p', '', host.getAttribute('data-error') || ''));
				return;
			}
			var t = d.t || {};
			t.types = t.types || {};
			if (t.intro) {
				host.appendChild(make('p', 'mig-consent-details__intro', t.intro));
			}
			for (var i = 0; i < d.cats.length; i++) {
				var c = d.cats[i];
				var list = c.services || [];
				var box = make('details', 'mig-consent-cat');
				var sum = make('summary', 'mig-consent-cat__name');
				sum.appendChild(make('span', '', c.label));
				sum.appendChild(make('span', 'mig-consent-count', ' (' + list.length + ')'));
				box.appendChild(sum);
				if (c.desc) {
					box.appendChild(make('p', 'mig-consent-cat__desc', c.desc));
				}
				if (!list.length) {
					box.appendChild(make('p', 'mig-consent-cat__desc', t.none));
				}
				for (var j = 0; j < list.length; j++) {
					box.appendChild(service(list[j], t));
				}
				host.appendChild(box);
			}
		}

		function renderAbout(host, d) {
			if (!d || !d.about) {
				return;
			}
			host.textContent = '';
			var parts = String(d.about).split(/\n\s*\n/);
			for (var i = 0; i < parts.length; i++) {
				if (parts[i].replace(/\s+/g, '')) {
					host.appendChild(make('p', '', parts[i].replace(/^\s+|\s+$/g, '')));
				}
			}
		}

		function select(modal, tab, focus) {
			var tabs = modal.querySelectorAll('[role="tab"]');
			for (var i = 0; i < tabs.length; i++) {
				var on = tabs[i] === tab;
				tabs[i].setAttribute('aria-selected', on ? 'true' : 'false');
				tabs[i].tabIndex = on ? 0 : -1;
				var panel = document.getElementById(tabs[i].getAttribute('aria-controls'));
				if (panel) {
					panel.hidden = !on;
				}
			}
			if (focus) {
				tab.focus();
			}
		}

		function initTabs(modal) {
			if (!modal || modal.__mxTabs) {
				return;
			}
			modal.__mxTabs = 1;
			modal.addEventListener('click', function (e) {
				var t = e.target && e.target.closest ? e.target.closest('[role="tab"]') : null;
				if (t && modal.contains(t)) {
					e.preventDefault();
					select(modal, t, false);
				}
			});
			modal.addEventListener('keydown', function (e) {
				var t = e.target;
				if (!t || t.getAttribute('role') !== 'tab') {
					return;
				}
				var tabs = Array.prototype.slice.call(modal.querySelectorAll('[role="tab"]'));
				var i = tabs.indexOf(t);
				var n = -1;
				if (e.key === 'ArrowRight' || e.key === 'Right') {
					n = (i + 1) % tabs.length;
				} else if (e.key === 'ArrowLeft' || e.key === 'Left') {
					n = (i - 1 + tabs.length) % tabs.length;
				} else if (e.key === 'Home') {
					n = 0;
				} else if (e.key === 'End') {
					n = tabs.length - 1;
				}
				if (n > -1) {
					e.preventDefault();
					select(modal, tabs[n], true);
				}
			});
			modal.addEventListener('click', function (e) {
				var b = e.target && e.target.closest ? e.target.closest('[data-mc-copy]') : null;
				if (!b || !modal.contains(b)) {
					return;
				}
				e.preventDefault();
				var text = b.getAttribute('data-copy') || '';
				var ok = function () {
					var msg = b.getAttribute('data-done') || '';
					var lbl = b.querySelector('[data-mc-copy-label]') || b;
					var old = lbl.textContent;
					lbl.textContent = msg;
					window.setTimeout(function () { lbl.textContent = old; }, 2000);
				};
				try {
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(text).then(ok, function () { fallbackCopy(text) && ok(); });
						return;
					}
				} catch (err) {}
				if (fallbackCopy(text)) {
					ok();
				}
			});
		}

		function fallbackCopy(text) {
			var ta = make('textarea');
			ta.value = text;
			ta.setAttribute('readonly', '');
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			var ok = false;
			try {
				ok = document.execCommand('copy');
			} catch (e) {}
			document.body.removeChild(ta);
			return ok;
		}

		// Called on every opening: first tab again, details + about text loaded on the first opening only.
		function onOpen(modal, url) {
			var first = modal.querySelector('[role="tab"]');
			if (first) {
				select(modal, first, false);
			}
			var det = modal.querySelector('[data-mc-details]');
			var about = modal.querySelector('[data-mc-about]');
			if (!det || det.__mxDone) {
				return;
			}
			det.__mxDone = 1;
			load(url, function (d) {
				renderDetails(det, d);
				if (about) {
					renderAbout(about, d);
				}
			});
		}

		function setId(modal, id, label) {
			var box = modal.querySelector('[data-mc-idbox]');
			if (!box) {
				return;
			}
			box.hidden = !id;
			var span = box.querySelector('[data-mc-id]');
			if (span) {
				span.hidden = !id;
				span.textContent = id ? label : '';
			}
			var b = box.querySelector('[data-mc-copy]');
			if (b) {
				b.setAttribute('data-copy', id || '');
			}
		}

		// --- Unclassified cookies -------------------------------------------------
		// Only NAMES of cookies / localStorage / sessionStorage keys (never values), at most once a day per browser.

		function names() {
			var out = [];
			var seen = {};
			var add = function (n, t) {
				n = String(n || '').replace(/^\s+|\s+$/g, '');
				if (!n || n.length > 100 || !/^[\x21-\x7E]+$/.test(n) || seen[t + n]) {
					return;
				}
				seen[t + n] = 1;
				out.push([n, t]);
			};
			var c = document.cookie ? document.cookie.split(';') : [];
			for (var i = 0; i < c.length; i++) {
				add(c[i].split('=')[0], 'c');
			}
			var st = [['localStorage', 'l'], ['sessionStorage', 's']];
			for (var s = 0; s < st.length; s++) {
				try {
					var store = window[st[s][0]];
					for (var j = 0; j < store.length && j < 200; j++) {
						add(store.key(j), st[s][1]);
					}
				} catch (e) {}
			}
			return out;
		}

		function matcher(d) {
			var res = [];
			var push = function (p) {
				if (typeof p !== 'string' || !p) {
					return;
				}
				res.push(new RegExp('^' + p.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*') + '$'));
			};
			for (var i = 0; i < d.cats.length; i++) {
				var l = d.cats[i].services || [];
				for (var j = 0; j < l.length; j++) {
					var k = l[j].k || [];
					for (var m = 0; m < k.length; m++) {
						push(k[m][0]);
					}
				}
			}
			var known = d.known || [];
			for (var x = 0; x < known.length; x++) {
				push(known[x]);
			}
			return function (n) {
				for (var r = 0; r < res.length; r++) {
					if (res[r].test(n)) {
						return true;
					}
				}
				return false;
			};
		}

		function today() {
			var d = new Date();
			return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate();
		}

		// o: {url: details payload, post: endpoint}
		function scan(o) {
			if (!o || !o.post || !o.url) {
				return;
			}
			try {
				if (window.localStorage.getItem(SCAN_KEY) === today()) {
					return;
				}
			} catch (e) {
				return; // no storage: no flag, so no check (keeps the "once a day" promise)
			}
			var run = function () {
				load(o.url, function (d) {
					if (!d) {
						return;
					}
					var known = matcher(d);
					var list = names().filter(function (n) { return n[0] !== SCAN_KEY && !known(n[0]); }).slice(0, 40);
					try {
						window.localStorage.setItem(SCAN_KEY, today());
					} catch (e) {}
					if (!list.length) {
						return;
					}
					var body = JSON.stringify({ n: list });
					try {
						if (navigator.sendBeacon && navigator.sendBeacon(o.post, new Blob([body], { type: 'text/plain' }))) {
							return;
						}
						if (window.fetch) {
							window.fetch(o.post, { method: 'POST', body: body, credentials: 'omit', keepalive: true, headers: { 'Content-Type': 'text/plain' } });
						}
					} catch (e) {}
				});
			};
			// Late and idle: other services had time to set their cookies, nothing competes with the page load.
			window.setTimeout(function () {
				if (window.requestIdleCallback) {
					window.requestIdleCallback(run, { timeout: 5000 });
				} else {
					run();
				}
			}, o.delay === undefined ? 4000 : o.delay);
		}

		return { initTabs: initTabs, onOpen: onOpen, setId: setId, scan: scan };
	})();
	/* @mc-extras:end */

	// --- Release of blocked content -----------------------------------------

	function qsa(sel, root) {
		return Array.prototype.slice.call((root || d).querySelectorAll(sel));
	}

	function catsOf(el) {
		for (var i = 0; i < CAT_ATTRS.length; i++) {
			var v = el.getAttribute(CAT_ATTRS[i]);
			if (v !== null) {
				return v.toLowerCase().split(/[\s,]+/).filter(Boolean);
			}
		}
		return null;
	}

	function allowed(el) {
		var list = catsOf(el);
		if (!list || !list.length) {
			return false; // no category = stays blocked (fail-closed)
		}
		if (list.indexOf('ignore') > -1) {
			return true;
		}
		for (var i = 0; i < list.length; i++) {
			if (!has(list[i])) {
				return false;
			}
		}
		return true;
	}

	var running = false;
	var again = false;

	// Blocked scripts run in document order; external ones are awaited before the next one starts.
	function runScripts() {
		if (running) {
			again = true;
			return;
		}
		var sel = CAT_ATTRS.map(function (a) { return 'script[type="text/plain"][' + a + ']'; }).join(',');
		var list = qsa(sel).filter(allowed);
		if (!list.length) {
			return;
		}
		running = true;
		releasedSomething = true;
		var i = 0;
		var next = function () {
			if (i >= list.length) {
				running = false;
				fire('CookiebotOnTagsExecuted');
				if (again) {
					again = false;
					runScripts();
				}
				return;
			}
			var old = list[i++];
			var s = d.createElement('script');
			var wait = false;
			Array.prototype.forEach.call(old.attributes, function (a) {
				if (a.name !== 'type' && CAT_ATTRS.indexOf(a.name) === -1) {
					s.setAttribute(a.name, a.value);
				}
			});
			if (NONCE) {
				s.nonce = NONCE;
			}
			if (old.src) {
				wait = !old.hasAttribute('async');
				var done = false;
				var go = function () {
					if (!done) {
						done = true;
						next();
					}
				};
				if (wait) {
					s.async = false;
					s.onload = go;
					s.onerror = go;
					w.setTimeout(go, 4000);
				}
			} else {
				s.text = old.text;
			}
			if (old.parentNode) {
				old.parentNode.replaceChild(s, old);
			}
			if (!wait) {
				next();
			}
		};
		next();
	}

	function releaseSources() {
		var sel = SRC_ATTRS.map(function (a) { return '[' + a + ']'; }).join(',');
		qsa(sel).forEach(function (el) {
			if (!allowed(el)) {
				return;
			}
			for (var i = 0; i < SRC_ATTRS.length; i++) {
				var v = el.getAttribute(SRC_ATTRS[i]);
				if (v !== null) {
					el.removeAttribute(SRC_ATTRS[i]);
					el.setAttribute('src', v);
					releasedSomething = true;
					if (el.tagName === 'SOURCE' && el.parentNode && el.parentNode.load) {
						el.parentNode.load();
					}
				}
			}
		});
	}

	function display(el, show) {
		if (el.__mcD === undefined) {
			el.__mcD = el.style.display;
		}
		if (!show) {
			el.style.display = 'none';
			return;
		}
		el.style.display = el.__mcD === 'none' ? '' : el.__mcD;
		if (w.getComputedStyle(el).display === 'none') {
			el.style.display = 'block';
		}
	}

	// .cookieconsent-optin-<cat> visible with consent, .cookieconsent-optout-<cat> without (like Cookiebot).
	function toggles() {
		OPT_PREFIX.forEach(function (p) {
			ALL.forEach(function (c) {
				var ok = has(c);
				qsa('.' + p + 'optin-' + c).forEach(function (el) { display(el, ok); });
				qsa('.' + p + 'optout-' + c).forEach(function (el) { display(el, !ok); });
			});
		});
	}

	function apply() {
		releaseSources();
		runScripts();
		toggles();
	}

	// --- Events + public API ------------------------------------------------

	function emit() {
		var detail = api.getState();
		var evt;
		try {
			evt = new CustomEvent('mignuti:consent:changed', { detail: detail });
		} catch (e) {
			evt = d.createEvent('CustomEvent');
			evt.initCustomEvent('mignuti:consent:changed', false, false, detail);
		}
		d.dispatchEvent(evt);
	}

	function fire(name) {
		if (!COMPAT || !cb) {
			return;
		}
		try {
			w.dispatchEvent(new Event(name));
		} catch (e) {
			var ev = d.createEvent('Event');
			ev.initEvent(name, false, false);
			w.dispatchEvent(ev);
		}
		var fn = w['CookiebotCallback_' + name.replace('Cookiebot', '')];
		if (typeof fn === 'function') {
			try {
				fn();
			} catch (e) {}
		}
	}

	var api = {
		has: has,
		getState: function () {
			return { necessary: true, preferences: has('preferences'), statistics: has('statistics'), marketing: has('marketing'), decided: st.decided, id: st.id, version: VERSION };
		},
		hasDecided: function () { return st.decided; },
		set: function (cat, value) {
			var i = CATS.indexOf(cat);
			if (i < 0) {
				return;
			}
			var b = st.b.split('');
			b[i] = value ? '1' : '0';
			decide(b.join(''), 'api', 'api');
		},
		acceptAll: function () { decide(bitsAll(true), 'accept', 'api'); hideBanner(); },
		denyAll: function () { decide(bitsAll(false), 'reject', 'api'); hideBanner(); },
		open: function () { openModal(); },
		show: function () { showBanner(); }
	};
	w.MignutiConsent = api;

	// Cookiebot emulation (only if the real Cookiebot is not on the page).
	var cb = null;

	function syncCookiebot() {
		if (!cb) {
			return;
		}
		cb.consent.preferences = has('preferences');
		cb.consent.statistics = has('statistics');
		cb.consent.marketing = has('marketing');
		cb.consent.method = st.decided ? 'explicit' : null;
		cb.consent.stamp = st.decided ? st.id : '0';
		cb.consentID = st.id || '0';
		cb.hasResponse = st.decided;
		cb.declined = st.decided && st.b === '000';
		cb.consented = st.decided && st.b !== '000';
	}

	if (COMPAT && !w.Cookiebot) {
		cb = w.Cookiebot = {
			consent: { necessary: true, preferences: false, statistics: false, marketing: false, method: null, stamp: '0' },
			consented: false,
			declined: false,
			hasResponse: false,
			doNotTrack: false,
			consentID: '0',
			isOutsideEU: false,
			renew: function () { openModal(); },
			show: function () { showBanner(); },
			hide: function () { hideBanner(); },
			withdraw: function () { decide('000', 'reject', 'api'); hideBanner(); },
			submitCustomConsent: function (p, s, m) { decide((p ? '1' : '0') + (s ? '1' : '0') + (m ? '1' : '0'), 'save', 'api'); hideBanner(); },
			runScripts: function () { apply(); },
			getScript: function (url, async, callback) {
				var s = d.createElement('script');
				s.src = url;
				s.async = !!async;
				if (NONCE) {
					s.nonce = NONCE;
				}
				if (typeof callback === 'function') {
					s.onload = callback;
				}
				d.head.appendChild(s);
			}
		};
		syncCookiebot();
	}

	// --- Styles (loaded on demand, nothing render-blocking) -----------------

	var cssState = 0; // 0 = not requested, 1 = loading, 2 = ready
	var cssQueue = [];

	function withCss(fn) {
		if (cssState === 2) {
			fn();
			return;
		}
		cssQueue.push(fn);
		if (cssState === 1) {
			return;
		}
		cssState = 1;
		var l = d.createElement('link');
		l.rel = 'stylesheet';
		// never render-blocking: load as print stylesheet, switch to all once it has arrived
		l.media = 'print';
		l.href = C.css;
		var done = function () {
			if (cssState === 2) {
				return;
			}
			cssState = 2;
			l.media = 'all';
			theme();
			var q = cssQueue;
			cssQueue = [];
			q.forEach(function (f) { f(); });
		};
		l.onload = done;
		l.onerror = done;
		w.setTimeout(done, 3000);
		d.head.appendChild(l);
	}

	// Colour tokens with contrast correction (computed in PHP), set via CSSOM – no inline style attribute (CSP).
	function theme() {
		var ci = C.ci || {};
		var dark = C.sc === 'dark' || (C.sc === 'auto' && w.matchMedia && w.matchMedia('(prefers-color-scheme: dark)').matches);
		var vars = (dark ? ci.dark : ci.light) || {};
		['mig-consent-banner', 'mig-consent-modal', 'mig-consent-fab'].forEach(function (id) {
			var el = byId(id);
			if (!el) {
				return;
			}
			el.classList.toggle('mig-consent-dark', !!dark);
			for (var k in vars) {
				if (Object.prototype.hasOwnProperty.call(vars, k)) {
					el.style.setProperty(k, vars[k]);
				}
			}
		});
	}

	// --- Banner + dialog (focus management as in the WordPress plugin) ------

	function byId(id) {
		return d.getElementById(id);
	}

	var liveRegion = null;

	function announce(msg) {
		if (!msg) {
			return;
		}
		if (!liveRegion) {
			liveRegion = d.createElement('div');
			liveRegion.setAttribute('role', 'status');
			liveRegion.setAttribute('aria-live', 'polite');
			liveRegion.className = 'mig-consent-sr';
			d.body.appendChild(liveRegion);
		}
		liveRegion.textContent = '';
		w.setTimeout(function () { liveRegion.textContent = msg; }, 50);
	}

	function setFab(visible) {
		var fab = byId('mig-consent-fab');
		if (fab) {
			fab.hidden = !visible;
		}
	}


	// While the banner is open: <html class="mig-consent-banner-open"> and --mig-consent-banner-h (its height),
	// plus the event "mignuti:consent:banner" — so chat launchers and other floating buttons can move up.
	var bannerRo = null;
	// --mig-consent-banner-h lives in its own style sheet rule (:root), not in <html style="…">:
	// in Chrome every change of the root's style attribute invalidates the whole document's styles
	// (a long task on large shop pages). A constructed style sheet (CSSOM, allowed under a strict CSP);
	// older browsers without adoptedStyleSheets keep the inline style. The CSS registers the variable as
	// non-inherited (@property), so changing it restyles <html> only.
	var bannerSheet = null;
	function setBannerH(h) {
		var d = document.documentElement;
		try {
			if (!bannerSheet) {
				bannerSheet = new CSSStyleSheet();
				bannerSheet.replaceSync('');
				document.adoptedStyleSheets = document.adoptedStyleSheets.concat(bannerSheet);
			}
			bannerSheet.replaceSync(h === null ? '' : ':root{--mig-consent-banner-h:' + h + 'px}');
		} catch (e) {
			bannerSheet = null;
			if (h === null) {
				d.style.removeProperty('--mig-consent-banner-h');
			} else {
				d.style.setProperty('--mig-consent-banner-h', h + 'px');
			}
		}
	}
	function bannerFlag(b, on) {
		var d = document.documentElement;
		var tell = function (h) {
			try { window.dispatchEvent(new CustomEvent('mignuti:consent:banner', { detail: { open: !!on, height: h } })); } catch (e) {}
		};
		if (on) {
			d.classList.add('mig-consent-banner-open');
			if (window.ResizeObserver) {
				// height from the observer (no forced synchronous layout); fires once right away, then on every resize
				if (!bannerRo) {
					bannerRo = new ResizeObserver(function (entries) {
						var e = entries[0];
						var h = Math.round(e.borderBoxSize && e.borderBoxSize[0] ? e.borderBoxSize[0].blockSize : e.contentRect.height);
						setBannerH(h);
						tell(h);
					});
					bannerRo.observe(b);
				}
			} else {
				setBannerH(b.offsetHeight);
				tell(b.offsetHeight);
			}
		} else {
			d.classList.remove('mig-consent-banner-open');
			setBannerH(null);
			if (bannerRo) { bannerRo.disconnect(); bannerRo = null; }
			tell(0);
		}
	}


	function nextFrame(fn) {
		if (w.requestAnimationFrame) {
			w.requestAnimationFrame(function () { fn(); });
		} else {
			w.setTimeout(fn, 16);
		}
	}

	// Showing the banner does as little as possible: unhide it (no layout reads). Measuring its height for
	// --mig-consent-banner-h, the focus and the events follow in the next frame.
	function showBanner() {
		withCss(function () {
			var b = byId('mig-consent-banner');
			setFab(false);
			if (b) {
				b.hidden = false;
				nextFrame(function () {
					if (b.hidden) {
						return;
					}
					bannerFlag(b, true);
					try {
						b.focus({ preventScroll: true, focusVisible: false });
					} catch (e) {}
					fire('CookiebotOnDialogDisplay');
				});
			}
		});
	}

	function hideBanner() {
		var b = byId('mig-consent-banner');
		if (b) {
			b.hidden = true;
			bannerFlag(b, false);
		}
		setFab(st.decided);
	}

	function focusable(root) {
		return qsa('button:not([tabindex="-1"]), [href], input:not([disabled]), select, textarea, summary, [tabindex]:not([tabindex="-1"])', root).filter(function (el) {
			return !el.disabled && el.offsetParent !== null;
		});
	}

	function visible(el) {
		return !!el && el.nodeType === 1 && el.isConnected !== false && (el.offsetParent !== null || el.getClientRects().length > 0);
	}

	function setExpanded(v) {
		qsa('[data-mc="settings"], [data-mc="open"]').forEach(function (t) { t.setAttribute('aria-expanded', v ? 'true' : 'false'); });
	}

	function setInert(on) {
		var modal = byId('mig-consent-modal');
		var banner = byId('mig-consent-banner');
		if (on) {
			Array.prototype.forEach.call(d.body.children, function (node) {
				var tag = node.tagName ? node.tagName.toLowerCase() : '';
				if (node === liveRegion || (modal && node.contains(modal)) || (banner && node.contains(banner))
					|| tag === 'script' || tag === 'style' || tag === 'link' || tag === 'template' || node.hasAttribute('inert')) {
					return;
				}
				node.setAttribute('inert', '');
				var addAria = !node.hasAttribute('aria-hidden');
				if (addAria) {
					node.setAttribute('aria-hidden', 'true');
				}
				node.setAttribute('data-mc-inert', addAria ? 'aria' : '1');
			});
		} else {
			qsa('[data-mc-inert]').forEach(function (node) {
				node.removeAttribute('inert');
				if (node.getAttribute('data-mc-inert') === 'aria') {
					node.removeAttribute('aria-hidden');
				}
				node.removeAttribute('data-mc-inert');
			});
		}
	}

	var lastFocused = null;
	var trap = null;

	function openModal(trigger) {
		var modal = byId('mig-consent-modal');
		if (!modal || !modal.hidden) {
			return;
		}
		lastFocused = trigger && trigger.focus ? trigger : d.activeElement;
		withCss(function () {
			qsa('input[data-mc-cat]', modal).forEach(function (box) { box.checked = has(box.name); });
			MX.setId(modal, st.decided ? st.id : '', (T.id || 'ID') + ': ' + st.id + (st.t ? ' (' + new Date(st.t).toLocaleString(d.documentElement.lang || undefined) + ')' : ''));
			MX.onOpen(modal, C.sv);
			var banner = byId('mig-consent-banner');
			if (banner) {
				banner.hidden = true;
				bannerFlag(banner, false);
			}
			setFab(false);
			modal.hidden = false;
			setInert(true);
			setExpanded(true);
			var items = focusable(modal);
			if (items.length) {
				items[0].focus();
			}
			trap = function (e) {
				if (e.key === 'Escape' || e.key === 'Esc') {
					closeModal();
					return;
				}
				if (e.key !== 'Tab') {
					return;
				}
				var list = focusable(modal);
				if (!list.length) {
					return;
				}
				var first = list[0];
				var last = list[list.length - 1];
				if (e.shiftKey && (d.activeElement === first || !modal.contains(d.activeElement))) {
					e.preventDefault();
					last.focus();
				} else if (!e.shiftKey && (d.activeElement === last || !modal.contains(d.activeElement))) {
					e.preventDefault();
					first.focus();
				}
			};
			d.addEventListener('keydown', trap);
		});
	}

	function closeModal() {
		var modal = byId('mig-consent-modal');
		if (!modal || modal.hidden) {
			return;
		}
		modal.hidden = true;
		if (trap) {
			d.removeEventListener('keydown', trap);
			trap = null;
		}
		setInert(false);
		setExpanded(false);
		if (!st.decided) {
			showBanner();
			return;
		}
		setFab(true);
		if (visible(lastFocused)) {
			lastFocused.focus();
		} else {
			var fab = byId('mig-consent-fab');
			if (visible(fab)) {
				fab.focus({ preventScroll: true });
			} else {
				var main = d.querySelector('main, [role="main"]');
				if (main) {
					main.setAttribute('tabindex', '-1');
					main.addEventListener('blur', function () { main.removeAttribute('tabindex'); }, { once: true });
					main.focus({ preventScroll: true });
				}
			}
		}
	}

	function closest(node, sel) {
		while (node && node.nodeType === 1) {
			if (node.matches && node.matches(sel)) {
				return node;
			}
			node = node.parentNode;
		}
		return null;
	}

	var OPEN_SEL = '[data-mignuti-consent-open], a[href="#consent-settings"], a[href$="#consent-settings"], .mig-consent-open';

	d.addEventListener('click', function (e) {
		var t = closest(e.target, '[data-mc]');
		if (t) {
			var a = t.getAttribute('data-mc');
			var src = closest(t, '#mig-consent-modal') ? 'dialog' : 'banner';
			if (a === 'accept' || a === 'reject') {
				decide(bitsAll(a === 'accept'), a, src);
				hideBanner();
				closeModal();
			} else if (a === 'settings' || a === 'open') {
				e.preventDefault();
				openModal(t);
			} else if (a === 'close') {
				closeModal();
			}
			return;
		}
		var o = closest(e.target, OPEN_SEL);
		if (o) {
			e.preventDefault();
			openModal(o);
			return;
		}
		if (COMPAT) {
			var j = closest(e.target, 'a[href^="javascript:Cookiebot"]');
			if (j) {
				e.preventDefault();
				var h = j.getAttribute('href');
				if (/withdraw/.test(h)) {
					cb && cb.withdraw();
				} else if (/hide/.test(h)) {
					hideBanner();
				} else {
					openModal(j);
				}
				return;
			}
		}
		impliedLink(e);
	});

	d.addEventListener('submit', function (e) {
		var form = closest(e.target, '[data-mc-form]');
		if (!form) {
			return;
		}
		e.preventDefault();
		var bits = CATS.map(function (c) {
			var box = form.querySelector('input[name="' + c + '"]');
			return box && box.checked ? '1' : '0';
		}).join('');
		decide(bits, 'save', 'dialog');
		closeModal();
	});

	// --- Implied consent (optional, setting impliedConsent, off by default) --------------------
	// Only on the operator's explicit instruction: under the EDPB Guidelines 05/2020 scrolling or browsing
	// on is no valid consent. "scroll": about one screen height of scrolling by the visitor, or opening
	// another page; "navigate": only opening another page. Never on the privacy policy / imprint pages
	// (C.ix), never while the dialog is open. Logged with the action "implied".
	var IMPLIED = C.ic === 'scroll' || C.ic === 'navigate' ? C.ic : '';
	var SEEN_KEY = 'mignuti_consent_seen'; // sessionStorage: path of the page that showed the banner
	var stopScroll = null;

	function normPath(p) {
		return String(p || '/').replace(/\/+$/, '') || '/';
	}

	function exempt(path) {
		var list = C.ix || [];
		for (var i = 0; i < list.length; i++) {
			if (normPath(list[i]) === normPath(path)) {
				return true;
			}
		}
		return false;
	}

	function forgetSeen() {
		if (stopScroll) {
			stopScroll();
		}
		try {
			w.sessionStorage.removeItem(SEEN_KEY);
		} catch (e) {}
	}

	function impliedAccept() {
		var modal = byId('mig-consent-modal');
		if (!IMPLIED || st.decided || (modal && !modal.hidden)) {
			return false;
		}
		decide(bitsAll(true), 'implied', 'implied');
		withCss(hideBanner); // floating button only once the stylesheet is there
		return true;
	}

	// Passive: no layout read per scroll event. One read of scrollY per animation frame at most (after the
	// frame's own layout), the threshold is fixed once on the first user input; only scrolling that follows
	// a user input counts (no consent from scroll restoration or a #fragment jump).
	function watchScroll() {
		var base = -1;
		var limit = 0;
		var queued = false;
		var opts = { passive: true };
		var inputs = ['wheel', 'touchmove', 'keydown', 'pointerdown'];
		var check = function () {
			queued = false;
			var y = w.scrollY || w.pageYOffset || 0;
			if (base < 0) {
				return;
			}
			if (Math.abs(y - base) >= limit) {
				impliedAccept();
			}
		};
		var onScroll = function () {
			if (!queued && base >= 0) {
				queued = true;
				w.requestAnimationFrame(check);
			}
		};
		var onInput = function () {
			if (base < 0) {
				base = w.scrollY || w.pageYOffset || 0;
				limit = Math.max(200, Math.round((w.innerHeight || 600) * 0.9));
			}
		};
		inputs.forEach(function (n) { w.addEventListener(n, onInput, opts); });
		w.addEventListener('scroll', onScroll, opts);
		stopScroll = function () {
			stopScroll = null;
			inputs.forEach(function (n) { w.removeEventListener(n, onInput, opts); });
			w.removeEventListener('scroll', onScroll, opts);
		};
	}

	// Returns true when the visitor already consented implicitly (another page after the banner).
	function initImplied() {
		if (!IMPLIED || st.decided) {
			return false;
		}
		var path = w.location.pathname;
		if (exempt(path)) {
			return false;
		}
		var seen = null;
		try {
			seen = w.sessionStorage.getItem(SEEN_KEY);
		} catch (e) {}
		if (seen && normPath(seen) !== normPath(path)) {
			return impliedAccept();
		}
		try {
			w.sessionStorage.setItem(SEEN_KEY, path);
		} catch (e) {}
		if (IMPLIED === 'scroll') {
			watchScroll();
		}
		return false;
	}

	// A click on an internal link to another page counts before leaving (consent cookie already set when
	// the next page's head reads it). Links in banner/dialog and to the privacy policy / imprint do not count.
	function impliedLink(e) {
		if (!IMPLIED || st.decided || e.defaultPrevented || e.button > 0) {
			return;
		}
		var a = closest(e.target, 'a[href]');
		if (!a || a.hasAttribute('download') || closest(a, '#mig-consent-banner, #mig-consent-modal')) {
			return;
		}
		var u;
		try {
			u = new URL(a.href, w.location.href);
		} catch (err) {
			return;
		}
		if (u.origin !== w.location.origin || !/^https?:$/.test(u.protocol) || normPath(u.pathname) === normPath(w.location.pathname) || exempt(u.pathname) || exempt(w.location.pathname)) {
			return;
		}
		impliedAccept();
	}

	// --- Start ---------------------------------------------------------------

	function init() {
		qsa('[data-mc-declaration]').forEach(function (p) {
			var b = d.createElement('button');
			b.type = 'button';
			b.className = 'mig-consent-open';
			b.setAttribute('data-mc', 'open');
			b.setAttribute('aria-haspopup', 'dialog');
			b.textContent = T.change || 'Privacy settings';
			p.appendChild(b);
			withCss(function () {});
		});
		MX.initTabs(byId('mig-consent-modal'));
		apply();
		fire('CookiebotOnLoad');
		if (st.decided) {
			forgetSeen();
			consentMode();
			fire('CookiebotOnConsentReady');
			fire(st.b === '000' ? 'CookiebotOnDecline' : 'CookiebotOnAccept');
			if (byId('mig-consent-fab')) {
				var later = function () { withCss(function () { setFab(true); }); };
				if (w.requestIdleCallback) {
					w.requestIdleCallback(later, { timeout: 3000 });
				} else {
					w.setTimeout(later, 1500);
				}
			}
			scan();
		} else if (!initImplied()) {
			// Early (DOMContentLoaded): the stylesheet is requested now and never blocks rendering (media=print,
			// switched on load); the banner appears as soon as it has arrived.
			showBanner();
		}
		if (/^#consent-settings$/.test(w.location.hash)) {
			openModal();
		}
	}

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})(window, document);
