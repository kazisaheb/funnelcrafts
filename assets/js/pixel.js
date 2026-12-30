(function ($) {
	'use strict';

	if (window.__wcipcPixelBooted) {
		return;
	}

	var data = window.wcipcPixelData;
	if (!data || !data.mode) {
		return;
	}
	window.__wcipcPixelBooted = true;

	var debugLog = {
		mode: data.mode,
		funnelType: data.funnelType || '',
		metaSource: data.pixelSource || 'external',
		metaPixelId: data.dedicatedPixelId || '',
		tiktokSource: data.tiktokSource || 'none',
		tiktokPixelId: data.tiktokPixelId || '',
		events: {},
		tiktokEvents: {}
	};
	window.wcipcPixelDebug = debugLog;

	var dedicatedPixelId = data.dedicatedPixelId ? String(data.dedicatedPixelId).replace(/\D+/g, '') : '';
	var dedicatedInited = false;
	var dedicatedWasSitewide = false;

	var tiktokPixelId = data.tiktokPixelId ? String(data.tiktokPixelId).replace(/[^A-Za-z0-9_-]/g, '') : '';
	var tiktokInited = false;
	var tiktokIdentified = false;

	// =========================================================================
	// TIKTOK ATTRIBUTION & WOOCOMMERCE ORIGIN ("Referral: Tiktok.com") SYNC
	// =========================================================================
	function getCookieValue(name) {
		try {
			var re = new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)');
			var m = document.cookie.match(re);
			return m ? decodeURIComponent(m[1]) : '';
		} catch (e) {
			return '';
		}
	}

	function setAttributionCookie(name, value, days) {
		if (!name || !value) return;
		try {
			var exp = new Date(Date.now() + ((days || 30) * 86400000)).toUTCString();
			var sec = window.location.protocol === 'https:' ? ';Secure' : '';
			document.cookie = name + '=' + encodeURIComponent(String(value).slice(0, 500)) + ';expires=' + exp + ';path=/;SameSite=Lax' + sec;
		} catch (e) {}
	}

	function isTikTokRefUrl(url) {
		return /^https?:\/\/([^\/]+\.)?(tiktok\.com|tiktokv\.com)(\/|$)/i.test(String(url || ''));
	}

	function isTikTokUtmValue(val) {
		var s = String(val || '').toLowerCase().trim();
		if (!s) return false;
		return /(^|[._\-\s])tiktok([._\-\s]|$)/.test(s) || /^(tt_ads|ttads|tt-ads|tt_paid|bytedance)$/.test(s);
	}

	function isTikTokWebView() {
		return /(musical_ly|bytedancewebview|bytedance|tiktok|aweme|\btrill\b|bytelocale)/i.test(navigator.userAgent || '');
	}

	function getActiveTtclid() {
		try {
			var params = new URLSearchParams(window.location.search || '');
			var fromUrl = params.get('ttclid') || '';
			if (fromUrl) return String(fromUrl).slice(0, 255);
		} catch (e) {}
		return getCookieValue('_wcipc_ttclid') || getCookieValue('ttclid') || '';
	}

	function syncTikTokCheckoutAttribution() {
		if (!tiktokPixelId) return;
		try {
			var params = new URLSearchParams(window.location.search || '');
			var urlTtclid = params.get('ttclid') || '';
			var urlUtm = params.get('utm_source') || '';
			var ref = document.referrer || '';
			var isTtRef = isTikTokRefUrl(ref);
			var isTtUtm = isTikTokUtmValue(urlUtm);
			var isTtUa = isTikTokWebView();
			var storedTtclid = getActiveTtclid();
			var storedSrc = getCookieValue('_wcipc_tt_source');

			var hasSignal = !!(urlTtclid || storedTtclid || isTtRef || isTtUtm || isTtUa || isTikTokUtmValue(storedSrc));
			if (!hasSignal) return;

			if (urlTtclid) {
				setAttributionCookie('_wcipc_ttclid', urlTtclid, 30);
				storedTtclid = urlTtclid;
			}
			setAttributionCookie('_wcipc_tt_source', 'tiktok.com', 30);

			var ttRef = isTtRef ? ref : (getCookieValue('_wcipc_tt_ref') || 'https://www.tiktok.com/');
			setAttributionCookie('_wcipc_tt_ref', ttRef, 30);

			var ttEntry = (urlTtclid || isTtRef || isTtUtm || !getCookieValue('_wcipc_tt_entry'))
				? window.location.href
				: getCookieValue('_wcipc_tt_entry');
			setAttributionCookie('_wcipc_tt_entry', ttEntry, 30);

			// Keep WooCommerce sourcebuster cookie aligned when missing, Direct, or already TikTok.
			var curSb = getCookieValue('sbjs_current');
			var curIsDirect = !curSb || /typ=typein/.test(curSb) || /src=\(direct\)/.test(curSb) || /src=\(none\)/.test(curSb);
			var curIsTt = /src=[^|]*tiktok/i.test(curSb);
			if (urlTtclid || isTtRef || isTtUtm || curIsDirect || curIsTt) {
				function getSbPart(sb, k) {
					var m = String(sb || '').match(new RegExp('(?:^|\\|\\|\\|)' + k + '=([^|]*)'));
					return m && m[1] ? m[1] : '';
				}
				var cmp = params.get('utm_campaign') || getSbPart(curSb, 'cmp') || '(none)';
				var cnt = params.get('utm_content') || getSbPart(curSb, 'cnt') || '(none)';
				var trm = params.get('utm_term') || getSbPart(curSb, 'trm') || '(none)';
				var uid = params.get('utm_id') || getSbPart(curSb, 'id') || '(none)';
				var sbVal = 'typ=referral|||src=tiktok.com|||mdm=referral|||cmp=' + cmp + '|||cnt=' + cnt + '|||trm=' + trm + '|||id=' + uid + '|||plt=(none)|||fmt=(none)|||tct=(none)';
				setAttributionCookie('sbjs_current', sbVal, 30);
				var fd = new Date().toISOString().slice(0, 19).replace('T', ' ');
				setAttributionCookie('sbjs_current_add', 'fd=' + fd + '|||ep=' + ttEntry + '|||rf=' + ttRef, 30);
				if (!getCookieValue('sbjs_first')) {
					setAttributionCookie('sbjs_first', sbVal, 30);
				}
			}

			// Mirror into WooCommerce & FunnelCrafts hidden fields inside checkout forms so AJAX submit always carries attribution.
			var ttp = getCookieValue('_ttp');
			$('form.checkout').each(function () {
				var $f = $(this);
				function upsertHidden(name, val) {
					if (!val) return;
					var $el = $f.find('input[name="' + name + '"]');
					if ($el.length) $el.val(val);
					else $('<input>', { type: 'hidden', name: name, value: val }).appendTo($f);
				}
				upsertHidden('wcipc_ttclid', storedTtclid);
				upsertHidden('wcipc_ttp', ttp);
				upsertHidden('wcipc_tt_source', 'tiktok.com');
				upsertHidden('wcipc_tt_ref', ttRef);
				upsertHidden('wcipc_tt_entry', ttEntry);

				var $wcType = $f.find('input[name="wc_order_attribution_source_type"]');
				var $wcSrc = $f.find('input[name="wc_order_attribution_utm_source"]');
				var curTypeVal = $wcType.length ? String($wcType.val() || '').toLowerCase() : '';
				var curSrcVal = $wcSrc.length ? String($wcSrc.val() || '').toLowerCase() : '';
				var wcIsDirectOrTt = (
					!curTypeVal || curTypeVal === 'typein' || curTypeVal === '(direct)' || curTypeVal === '(none)' ||
					!curSrcVal || curSrcVal === '(direct)' || curSrcVal === '(none)' ||
					isTikTokUtmValue(curSrcVal)
				);
				if (wcIsDirectOrTt) {
					upsertHidden('wc_order_attribution_source_type', 'referral');
					upsertHidden('wc_order_attribution_utm_source', 'tiktok.com');
					upsertHidden('wc_order_attribution_referrer', ttRef);
					var $wcMdm = $f.find('input[name="wc_order_attribution_utm_medium"]');
					var curMdmVal = $wcMdm.length ? String($wcMdm.val() || '').toLowerCase() : '';
					if (!curMdmVal || curMdmVal === '(none)') {
						upsertHidden('wc_order_attribution_utm_medium', 'referral');
					}
					var $wcEntry = $f.find('input[name="wc_order_attribution_session_entry"]');
					if (!$wcEntry.length || !String($wcEntry.val() || '').trim()) {
						upsertHidden('wc_order_attribution_session_entry', ttEntry);
					}
				}
			});
		} catch (e) {}
	}

	syncTikTokCheckoutAttribution();
	$(function () {
		syncTikTokCheckoutAttribution();
	});
	$(document.body).on('updated_checkout checkout_place_order', function () {
		syncTikTokCheckoutAttribution();
	});

	var firedMetaThisPage = {};
	var firedTtThisPage = {};

	function isMetaEventEnabled(eventName) {
		if (!data.metaEvents || typeof data.metaEvents[eventName] === 'undefined') return true;
		return !!data.metaEvents[eventName];
	}

	function isTikTokEventEnabled(eventName) {
		if (!data.tiktokEvents || typeof data.tiktokEvents[eventName] === 'undefined') return true;
		return !!data.tiktokEvents[eventName];
	}

	// =========================================================================
	// META PIXEL NON-INVASIVE HELPERS
	// =========================================================================
	function isPixelAlreadyInitialized(pixelId) {
		if (!pixelId) return false;
		try {
			var target = String(pixelId).replace(/\D+/g, '');
			if (window.fbq && typeof window.fbq.getState === 'function') {
				var st = window.fbq.getState();
				if (st && Array.isArray(st.pixels)) {
					for (var i = 0; i < st.pixels.length; i++) {
						if (st.pixels[i] && String(st.pixels[i].id || '').replace(/\D+/g, '') === target) {
							return true;
						}
					}
				}
			}
			var pys = window.pysOptions;
			if (pys && pys.facebook && Array.isArray(pys.facebook.pixelIds)) {
				for (var j = 0; j < pys.facebook.pixelIds.length; j++) {
					if (String(pys.facebook.pixelIds[j] || '').replace(/\D+/g, '') === target) {
						return true;
					}
				}
			}
		} catch (e) {}
		return false;
	}

	function performanceBeaconSawEvent(eventName, pixelId) {
		try {
			if (!window.performance || typeof window.performance.getEntriesByType !== 'function') {
				return false;
			}
			var entries = window.performance.getEntriesByType('resource');
			if (!entries || !entries.length) return false;

			var targetEv = String(eventName || '').toLowerCase();
			var targetPid = pixelId ? String(pixelId).replace(/\D+/g, '') : '';

			for (var i = 0; i < entries.length; i++) {
				var url = entries[i] && entries[i].name ? String(entries[i].name) : '';
				if (url.indexOf('facebook.com/tr') === -1) continue;
				var qIdx = url.indexOf('?');
				if (qIdx === -1) continue;
				var qs = url.slice(qIdx + 1);
				var evMatch = /(?:^|&)ev=([^&]+)/i.exec(qs);
				if (!evMatch) continue;
				if (decodeURIComponent(evMatch[1]).toLowerCase() !== targetEv) continue;

				if (!targetPid) return true;
				var idMatch = /(?:^|&)id=([^&]+)/i.exec(qs);
				if (idMatch && decodeURIComponent(idMatch[1]).replace(/\D+/g, '') === targetPid) {
					return true;
				}
			}
		} catch (e) {}
		return false;
	}

	function pysScheduledEvent(keyword) {
		try {
			var pys = window.pysOptions;
			if (!pys) return false;
			var lowerKey = String(keyword).toLowerCase();
			var buckets = [];
			if (pys.staticEvents && pys.staticEvents.facebook) buckets.push(pys.staticEvents.facebook);
			if (pys.dynamicEvents) buckets.push(pys.dynamicEvents);

			for (var b = 0; b < buckets.length; b++) {
				var obj = buckets[b];
				for (var k in obj) {
					if (!Object.prototype.hasOwnProperty.call(obj, k)) continue;
					if (k.toLowerCase().indexOf(lowerKey) !== -1) return true;
					var val = obj[k];
					if (Array.isArray(val)) {
						for (var i = 0; i < val.length; i++) {
							if (val[i] && val[i].name && String(val[i].name).toLowerCase() === lowerKey) return true;
						}
					} else if (val && typeof val === 'object' && val.facebook && val.facebook.name && String(val.facebook.name).toLowerCase() === lowerKey) {
						return true;
					}
				}
			}
		} catch (e) {}
		return false;
	}

	function fbqQueueHasEvent(eventName, pixelId) {
		try {
			if (!window.fbq || !Array.isArray(window.fbq.queue)) return false;
			var target = String(eventName).toLowerCase();
			var targetPid = pixelId ? String(pixelId).replace(/\D+/g, '') : '';
			for (var i = 0; i < window.fbq.queue.length; i++) {
				var entry = window.fbq.queue[i];
				if (!entry || entry.length < 2) continue;
				var cmd = String(entry[0] || '').toLowerCase();
				if (!targetPid && cmd === 'track' && String(entry[1] || '').toLowerCase() === target) return true;
				if (cmd === 'tracksingle' && entry.length >= 3 && String(entry[2] || '').toLowerCase() === target) {
					if (!targetPid || String(entry[1] || '').replace(/\D+/g, '') === targetPid) return true;
				}
			}
		} catch (e) {}
		return false;
	}

	function inlineScriptFiredEvent(eventName) {
		try {
			var scripts = document.querySelectorAll('script:not([src])');
			var n1 = "'" + eventName + "'";
			var n2 = '"' + eventName + '"';
			for (var i = 0; i < scripts.length; i++) {
				var txt = scripts[i].textContent || '';
				if (txt.indexOf('fbq(') !== -1 && (txt.indexOf(n1) !== -1 || txt.indexOf(n2) !== -1)) return true;
			}
		} catch (e) {}
		return false;
	}

	function alreadyTrackedMetaExternally(eventName) {
		var altKey = eventName.replace(/([a-z])([A-Z])/g, '$1_$2').toLowerCase();
		if (dedicatedPixelId) {
			if (performanceBeaconSawEvent(eventName, dedicatedPixelId) || fbqQueueHasEvent(eventName, dedicatedPixelId)) return true;
			if (dedicatedWasSitewide) {
				return (
					performanceBeaconSawEvent(eventName, '') ||
					pysScheduledEvent(eventName) ||
					pysScheduledEvent(altKey) ||
					fbqQueueHasEvent(eventName, '') ||
					inlineScriptFiredEvent(eventName)
				);
			}
			return false;
		}
		return (
			performanceBeaconSawEvent(eventName, '') ||
			pysScheduledEvent(eventName) ||
			pysScheduledEvent(altKey) ||
			fbqQueueHasEvent(eventName, '') ||
			inlineScriptFiredEvent(eventName)
		);
	}

	function whenFbqReady(callback, maxWaitMs) {
		var elapsed = 0;
		var step = 120;
		var limit = maxWaitMs || 3500;
		function check() {
			if (typeof window.fbq === 'function') {
				callback(window.fbq);
				return;
			}
			elapsed += step;
			if (elapsed < limit) setTimeout(check, step);
		}
		check();
	}

	function ensureMetaPixelReady(callback) {
		if (!dedicatedPixelId) {
			whenFbqReady(callback);
			return;
		}
		if (typeof window.fbq !== 'function') {
			(function (f, b, e, v, n, t, s) {
				if (f.fbq) return;
				n = f.fbq = function () {
					n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments);
				};
				if (!f._fbq) f._fbq = n;
				n.push = n;
				n.loaded = true;
				n.version = '2.0';
				n.queue = [];
				t = b.createElement(e);
				t.async = true;
				t.src = v;
				s = b.getElementsByTagName(e)[0];
				if (s && s.parentNode) s.parentNode.insertBefore(t, s);
				else b.head.appendChild(t);
			})(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');
		}
		if (!dedicatedInited && typeof window.fbq === 'function') {
			try {
				if (isPixelAlreadyInitialized(dedicatedPixelId)) {
					dedicatedWasSitewide = true;
				} else {
					window.fbq('set', 'autoConfig', false, dedicatedPixelId);
					window.fbq('init', dedicatedPixelId);
				}
				dedicatedInited = true;
			} catch (e) {}
		}
		if (typeof window.fbq === 'function') callback(window.fbq);
	}

	function sendServerRelay(action, eventName, params, eventId) {
		if (!data.ajaxUrl || !data.capiNonce || !eventId || eventName === 'Purchase' || eventName === 'AddPaymentInfo') return;
		try {
			var payload = {
				action: action,
				nonce: data.capiNonce,
				offer_id: parseInt(data.offerId, 10) || 0,
				event_name: eventName,
				event_id: eventId,
				source_url: window.location.href,
				params: params ? JSON.stringify(params) : '{}'
			};
			// Optional live checkout phone/email for higher pre-purchase Advanced Matching (hashed server-side!)
			var $ph = $('form.checkout #billing_phone');
			if ($ph.length && $.trim($ph.val())) payload.user_phone = $.trim($ph.val());
			var $em = $('form.checkout #billing_email');
			if ($em.length && $.trim($em.val())) payload.user_email = $.trim($em.val());
			if (action === 'wcipc_send_tt_eapi') {
				var activeTtclid = getActiveTtclid();
				if (activeTtclid) payload.ttclid = activeTtclid;
				var activeTtp = getCookieValue('_ttp');
				if (activeTtp) payload.ttp = activeTtp;
			}

			if (navigator.sendBeacon && typeof URLSearchParams !== 'undefined') {
				navigator.sendBeacon(data.ajaxUrl, new URLSearchParams(payload));
			} else {
				$.post(data.ajaxUrl, payload);
			}
		} catch (e) {}
	}

	function fireMetaEvent(eventName, params, eventId, allowRepeat) {
		if (!isMetaEventEnabled(eventName)) return;
		var dedupKey = eventName + '|' + (dedicatedPixelId || 'sitewide');
		if (!allowRepeat && firedMetaThisPage[dedupKey]) return;
		firedMetaThisPage[dedupKey] = true;

		ensureMetaPixelReady(function (fbq) {
			try {
				if (dedicatedPixelId) {
					if (params && Object.keys(params).length) {
						if (eventId) fbq('trackSingle', dedicatedPixelId, eventName, params, { eventID: eventId });
						else fbq('trackSingle', dedicatedPixelId, eventName, params);
					} else {
						if (eventId) fbq('trackSingle', dedicatedPixelId, eventName, {}, { eventID: eventId });
						else fbq('trackSingle', dedicatedPixelId, eventName);
					}
					if (data.capiEnabled) {
						sendServerRelay('wcipc_send_capi', eventName, params || {}, eventId || '');
					}
					debugLog.events[eventName] = { source: 'FunnelCrafts_' + (data.pixelSource || 'meta'), pixelId: dedicatedPixelId, capi: !!data.capiEnabled, eventID: eventId || '' };
					return;
				}
				if (eventId) fbq('track', eventName, params, { eventID: eventId });
				else fbq('track', eventName, params);
				debugLog.events[eventName] = { source: 'FunnelCrafts_external', eventID: eventId || '' };
			} catch (e) {}
		});
	}

	// =========================================================================
	// TIKTOK PIXEL + EVENTS API v1.3 ENGINE (ISOLATED VIA ttq.instance(pixelId))
	// =========================================================================
	function ensureTikTokPixelReady(callback) {
		if (!tiktokPixelId) return;

		if (typeof window.ttq === 'undefined' || !window.ttq || typeof window.ttq.load !== 'function') {
			(function (w, d, t) {
				w.TiktokAnalyticsObject = t;
				var ttq = w[t] = w[t] || [];
				ttq.methods = ['page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent'];
				ttq.setAndDefer = function (tObj, eName) {
					tObj[eName] = function () {
						tObj.push([eName].concat(Array.prototype.slice.call(arguments, 0)));
					};
				};
				for (var i = 0; i < ttq.methods.length; i++) {
					ttq.setAndDefer(ttq, ttq.methods[i]);
				}
				ttq.instance = function (tId) {
					var eInst = (ttq._i && ttq._i[tId]) || [];
					for (var n = 0; n < ttq.methods.length; n++) {
						ttq.setAndDefer(eInst, ttq.methods[n]);
					}
					return eInst;
				};
				ttq.load = function (eId, nOpts) {
					var rUrl = 'https://analytics.tiktok.com/i18n/pixel/events.js';
					ttq._i = ttq._i || {};
					ttq._i[eId] = [];
					ttq._i[eId]._u = rUrl;
					ttq._t = ttq._t || {};
					ttq._t[eId] = +new Date();
					ttq._o = ttq._o || {};
					ttq._o[eId] = nOpts || {};
					var oScript = d.createElement('script');
					oScript.type = 'text/javascript';
					oScript.async = true;
					oScript.src = rUrl + '?sdkid=' + encodeURIComponent(eId) + '&lib=' + t;
					var aFirst = d.getElementsByTagName('script')[0];
					if (aFirst && aFirst.parentNode) aFirst.parentNode.insertBefore(oScript, aFirst);
					else d.head.appendChild(oScript);
				};
			})(window, document, 'ttq');
		}

		if (!tiktokInited && window.ttq && typeof window.ttq.load === 'function') {
			try {
				var alreadyLoaded = !!(window.ttq._i && window.ttq._i[tiktokPixelId]);
				if (!alreadyLoaded) {
					window.ttq.load(tiktokPixelId);
				}
				tiktokInited = true;
			} catch (e) {}
		}

		if (window.ttq && typeof window.ttq.instance === 'function') {
			var inst = window.ttq.instance(tiktokPixelId);
			// Advanced Matching: identify pre-hashed customer keys on Purchase when available.
			if (!tiktokIdentified && data.tiktokAdvMatching && data.hashedUser && typeof inst.identify === 'function') {
				try {
					var idObj = {};
					if (data.hashedUser.tt_phone) idObj.phone_number = data.hashedUser.tt_phone;
					if (data.hashedUser.email) idObj.email = data.hashedUser.email;
					if (data.hashedUser.external_id) idObj.external_id = data.hashedUser.external_id;
					if (Object.keys(idObj).length) {
						inst.identify(idObj);
						tiktokIdentified = true;
					}
				} catch (e) {}
			}
			callback(inst);
		}
	}

	function mapToTikTokProps(metaParams) {
		var p = metaParams || {};
		var ttContents = [];
		if (Array.isArray(p.tiktokContents) && p.tiktokContents.length) {
			ttContents = p.tiktokContents;
		} else if (Array.isArray(p.contents) && p.contents.length) {
			for (var i = 0; i < p.contents.length; i++) {
				var item = p.contents[i];
				if (!item) continue;
				ttContents.push({
					content_id: String(item.content_id || item.id || ''),
					content_type: 'product',
					content_name: String(item.content_name || p.content_name || ''),
					quantity: Number(item.quantity) || 1,
					price: Number(item.price != null ? item.price : item.item_price) || 0
				});
			}
		}
		var out = {
			content_type: 'product',
			value: Number(p.value) || 0,
			currency: p.currency || data.currency || 'BDT'
		};
		if (ttContents.length) {
			out.contents = ttContents;
		}
		return out;
	}

	function fireTikTokEvent(eventName, metaParams, eventId, allowRepeat) {
		if (!tiktokPixelId || !isTikTokEventEnabled(eventName)) return;
		var dedupKey = eventName + '|' + tiktokPixelId;
		if (!allowRepeat && firedTtThisPage[dedupKey]) return;
		firedTtThisPage[dedupKey] = true;

		ensureTikTokPixelReady(function (inst) {
			try {
				if (eventName === 'PageView') {
					if (typeof inst.page === 'function') {
						inst.page();
					}
					debugLog.tiktokEvents.PageView = { source: 'FunnelCrafts_' + (data.tiktokSource || 'tiktok'), pixelId: tiktokPixelId };
					return;
				}
				var ttProps = mapToTikTokProps(metaParams);
				var opts = eventId ? { event_id: eventId } : undefined;
				if (typeof inst.track === 'function') {
					if (opts) inst.track(eventName, ttProps, opts);
					else inst.track(eventName, ttProps);

					if (eventName === 'Purchase' && data.tiktokLegacyComplete) {
						inst.track('CompletePayment', ttProps, eventId ? { event_id: eventId + '_cp' } : undefined);
					}
				}
				if (data.tiktokEapiEnabled && eventName !== 'Purchase') {
					sendServerRelay('wcipc_send_tt_eapi', eventName, ttProps, eventId || '');
				}
				debugLog.tiktokEvents[eventName] = { source: 'FunnelCrafts_' + (data.tiktokSource || 'tiktok'), pixelId: tiktokPixelId, eapi: !!data.tiktokEapiEnabled, event_id: eventId || '' };
			} catch (e) {}
		});
	}

	// =========================================================================
	// SHARED UTILITIES
	// =========================================================================
	function getLiveOrderTotal(fallbackValue) {
		try {
			var $totalEl = $('.woocommerce-checkout-review-order-table tr.order-total .woocommerce-Price-amount').last();
			if ($totalEl.length) {
				var raw = $totalEl.text().replace(/[^\d.,]/g, '').replace(/,/g, '');
				var parsed = parseFloat(raw);
				if (!isNaN(parsed) && parsed > 0) return Math.round(parsed * 100) / 100;
			}
		} catch (e) {}
		return fallbackValue;
	}

	function isPurchaseAlreadyRecorded(key) {
		try {
			if (window.localStorage && window.localStorage.getItem(key)) return true;
			if (window.sessionStorage && window.sessionStorage.getItem(key)) return true;
		} catch (e) {}
		return false;
	}

	function markPurchaseRecorded(key) {
		try {
			if (window.localStorage) window.localStorage.setItem(key, '1');
			if (window.sessionStorage) window.sessionStorage.setItem(key, '1');
		} catch (e) {}
	}

	function isCheckoutFormValidForEvent() {
		var $form = $('form.checkout').first();
		if (!$form.length) return false;
		var missingRequired = false;
		$form.find('.form-row.validate-required:visible').each(function () {
			var $row = $(this);
			var $radios = $row.find('input[type="radio"]');
			if ($radios.length) {
				if (!$radios.filter(':checked').length) { missingRequired = true; return false; }
				return;
			}
			var $inp = $row.find('input:not([type="hidden"]), select, textarea').first();
			if ($inp.length && !$.trim(String($inp.val() || ''))) { missingRequired = true; return false; }
		});
		if (missingRequired) return false;

		var $phone = $form.find('#billing_phone:visible');
		if ($phone.length) {
			var bn = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
			var raw = String($phone.val() || '');
			for (var i = 0; i < 10; i++) raw = raw.split(bn[i]).join(String(i));
			if (/[^0-9\s\+\-\(\)\.]/.test(raw)) return false;
			var digits = raw.replace(/\D+/g, '');
			if (digits.length < 10 || /(\d)\1{5,}/.test(digits)) return false;
		}
		return true;
	}

	// =========================================================================
	// MODE A: VERIFIED THANK YOU PAGE — PURCHASE (STRICTLY CONFIRMED ORDERS ONLY)
	// =========================================================================
	if (data.mode === 'purchase') {
		var orderIdNum = parseInt(data.orderId, 10) || 0;
		if (orderIdNum <= 0) return;

		var metaKey = 'wcipc_fb_purchase_fired_' + orderIdNum;
		var ttKey = 'wcipc_tt_purchase_fired_' + orderIdNum;

		$(function () {
			setTimeout(function () {
				var purchaseParams = {
					value: Number(data.value) || 0,
					currency: data.currency || 'BDT',
					content_ids: data.contentIds || [],
					contents: data.contents || [],
					tiktokContents: data.tiktokContents || [],
					content_type: data.contentType || 'product',
					num_items: Number(data.numItems) || 1,
					order_id: String(data.orderNumber || data.orderId)
				};

				// 1. Meta Purchase
				if (!isPurchaseAlreadyRecorded(metaKey)) {
					if (dedicatedPixelId && isPixelAlreadyInitialized(dedicatedPixelId)) {
						dedicatedWasSitewide = true;
					}
					if (alreadyTrackedMetaExternally('Purchase')) {
						debugLog.events.Purchase = { source: 'third_party_native_deduped', orderId: data.orderId };
						markPurchaseRecorded(metaKey);
					} else {
						if (dedicatedPixelId && !dedicatedWasSitewide && !alreadyTrackedMetaExternally('PageView')) {
							fireMetaEvent('PageView', {}, data.eventIds ? data.eventIds.pageView : '', false);
						}
						fireMetaEvent('Purchase', purchaseParams, data.eventId, false);
						markPurchaseRecorded(metaKey);
					}
				}

				// 2. TikTok Purchase (isolated via ttq.instance(tiktokPixelId))
				if (tiktokPixelId && !isPurchaseAlreadyRecorded(ttKey)) {
					fireTikTokEvent('PageView', {}, '', false);
					fireTikTokEvent('Purchase', purchaseParams, data.eventId, false);
					markPurchaseRecorded(ttKey);
				}
			}, 600);
		});
		return;
	}

	// =========================================================================
	// MODE D: SITEWIDE GLOBAL PAGEVIEW (HOME, POSTS, REGULAR PAGES)
	// =========================================================================
	if (data.mode === 'global_page') {
		$(function () {
			setTimeout(function () {
				if (data.trackMetaPage && dedicatedPixelId) {
					if (isPixelAlreadyInitialized(dedicatedPixelId)) dedicatedWasSitewide = true;
					if (!dedicatedWasSitewide && !alreadyTrackedMetaExternally('PageView')) {
						fireMetaEvent('PageView', {}, data.eventIds ? data.eventIds.pageView : '', false);
					}
				}
				if (data.trackTtPage && tiktokPixelId) {
					fireTikTokEvent('PageView', {}, '', false);
				}
			}, 450);
		});
		return;
	}

	// =========================================================================
	// MODE B: CATALOG / SHOP / CATEGORY GRID — PageView + AddToCart ON CLICK
	// =========================================================================
	if (data.mode === 'catalog') {
		$(function () {
			setTimeout(function () {
				if (dedicatedPixelId) {
					if (isPixelAlreadyInitialized(dedicatedPixelId)) dedicatedWasSitewide = true;
					if (!dedicatedWasSitewide && !alreadyTrackedMetaExternally('PageView')) {
						fireMetaEvent('PageView', {}, data.eventIds ? data.eventIds.pageView : '', false);
					}
				}
				if (tiktokPixelId) {
					fireTikTokEvent('PageView', {}, '', false);
				}
			}, 450);
		});

		$(document).on('click', 'a.wcipc-catalog-direct-btn', function (e) {
			var $btn = $(this);
			var raw = $btn.attr('data-wcipc-pixel');
			if (!raw) return;
			var p = null;
			try { p = JSON.parse(raw); } catch (err) { return; }
			if (!p || !p.id || p.isVar) return;

			var atcEventId = 'wcipc_cat_atc_' + p.id + '_' + Date.now();
			var atcParams = {
				content_ids: [String(p.id)],
				contents: [{ id: String(p.id), content_id: String(p.id), content_name: p.name || '', quantity: 1, item_price: Number(p.price) || 0, price: Number(p.price) || 0 }],
				content_type: 'product',
				content_name: p.name || '',
				value: Number(p.price) || 0,
				currency: p.currency || data.currency || 'BDT'
			};

			fireMetaEvent('AddToCart', atcParams, atcEventId, true);
			fireTikTokEvent('AddToCart', atcParams, atcEventId, true);

			try {
				if (window.sessionStorage) window.sessionStorage.setItem('wcipc_cat_atc_ts', String(Date.now()));
			} catch (err2) {}

			var href = $btn.attr('href');
			if (href && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey && e.which === 1 && $btn.attr('target') !== '_blank') {
				e.preventDefault();
				setTimeout(function () { window.location.href = href; }, 120);
			}
		});
		return;
	}

	// =========================================================================
	// MODE C: OFFER FUNNEL, SINGLE PRODUCT CHECKOUT & CATALOG DIRECT CHECKOUT
	// =========================================================================
	if (data.mode === 'offer') {
		var funnelType = data.funnelType || 'offer_funnel';
		var products = data.products || {};
		var upsellProducts = data.upsellProducts || {};
		var activeId = String(data.defaultProductId || '');
		var activeQty = Math.max(1, parseInt(data.defaultQuantity, 10) || 1);
		var addPaymentFired = false;
		var hasFiredAtc = false;
		var atcDebounceTimer = null;

		if (funnelType === 'catalog_checkout') {
			try {
				var lastCatTs = window.sessionStorage ? parseInt(window.sessionStorage.getItem('wcipc_cat_atc_ts') || '0', 10) : 0;
				if (lastCatTs > 0 && (Date.now() - lastCatTs) < 15000) {
					hasFiredAtc = true;
					window.sessionStorage.removeItem('wcipc_cat_atc_ts');
				}
			} catch (e) {}
		}

		function getProduct(pid) {
			return products[String(pid)] || products[activeId] || null;
		}

		function getContentId(prod) {
			return prod ? String(prod.contentId || prod.id || '') : '';
		}

		function getCurrentSpQty() {
			var $q = $('#wcipc_sp_qty');
			if ($q.length) {
				var qv = parseInt($q.val(), 10);
				if (!isNaN(qv) && qv >= 1) return qv;
			}
			return activeQty;
		}

		function buildActiveCheckoutSnapshot() {
			if (funnelType === 'catalog_checkout' && Array.isArray(data.cartContents) && data.cartContents.length > 1) {
				return {
					content_ids: data.cartContentIds || [],
					contents: data.cartContents,
					content_type: 'product',
					value: getLiveOrderTotal(Number(data.cartTotal) || 0),
					currency: data.currency || 'BDT',
					num_items: Number(data.cartNumItems) || data.cartContents.length
				};
			}

			var chosenId = $('input[name="direct_checkout_product"]:checked').val() ||
				($('#wcipc_sp_variation_id').val() && parseInt($('#wcipc_sp_variation_id').val(), 10) > 0 ? $('#wcipc_sp_variation_id').val() : '') ||
				activeId;
			var prod = getProduct(chosenId) || getProduct(activeId);
			if (!prod) return null;

			var cid = getContentId(prod) || String(chosenId);
			var qty = (funnelType === 'single_product' || funnelType === 'catalog_checkout') ? getCurrentSpQty() : 1;
			var unitPrice = Number(prod.price) || 0;
			var cIds = [cid];
			var contents = [{ id: cid, content_id: cid, content_name: prod.name || '', quantity: qty, item_price: unitPrice, price: unitPrice }];
			var fallbackSum = unitPrice * qty;

			$('input.wcipc-upsell-checkbox:checked').each(function () {
				var uid = String($(this).val() || '');
				var uprod = upsellProducts[uid] || products[uid] || null;
				if (uprod) {
					var ucid = getContentId(uprod) || uid;
					if (cIds.indexOf(ucid) === -1) {
						cIds.push(ucid);
						contents.push({ id: ucid, content_id: ucid, content_name: uprod.name || '', quantity: 1, item_price: Number(uprod.price) || 0, price: Number(uprod.price) || 0 });
						fallbackSum += Number(uprod.price) || 0;
					}
				}
			});

			var numItems = 0;
			for (var k = 0; k < contents.length; k++) numItems += (contents[k].quantity || 1);

			return {
				content_ids: cIds,
				contents: contents,
				content_type: 'product',
				content_name: prod.name || '',
				value: getLiveOrderTotal(Math.round(fallbackSum * 100) / 100),
				currency: data.currency || 'BDT',
				num_items: Math.max(1, numItems)
			};
		}

		$(function () {
			var defaultProd = getProduct(activeId);
			if (!defaultProd) return;

			setTimeout(function () {
				if (dedicatedPixelId && isPixelAlreadyInitialized(dedicatedPixelId)) {
					dedicatedWasSitewide = true;
				}

				var dCid = getContentId(defaultProd);
				var baseParams = {
					content_ids: [dCid],
					contents: [{ id: dCid, content_id: dCid, content_name: defaultProd.name || '', quantity: activeQty, item_price: Number(defaultProd.price) || 0, price: Number(defaultProd.price) || 0 }],
					content_type: 'product',
					content_name: defaultProd.name || '',
					value: Math.round((Number(defaultProd.price) || 0) * activeQty * 100) / 100,
					currency: data.currency || 'BDT'
				};

				// 1. PageView (Managed Meta Pixel if distinct, + TikTok Pixel)
				if (dedicatedPixelId && !dedicatedWasSitewide && !alreadyTrackedMetaExternally('PageView')) {
					fireMetaEvent('PageView', {}, data.eventIds ? data.eventIds.pageView : '', false);
				}
				fireTikTokEvent('PageView', {}, '', false);

				// 2. ViewContent (Offer Funnels & Single Product pages)
				if (funnelType !== 'catalog_checkout') {
					var vcId = data.eventIds ? data.eventIds.viewContent : '';
					if (alreadyTrackedMetaExternally('ViewContent')) {
						debugLog.events.ViewContent = { source: 'third_party_native_deduped' };
					} else {
						fireMetaEvent('ViewContent', baseParams, vcId, false);
					}
					fireTikTokEvent('ViewContent', baseParams, vcId, false);
				}

				// 3. InitiateCheckout
				var snap = buildActiveCheckoutSnapshot() || $.extend({}, baseParams, {
					value: Number(data.cartTotal) || baseParams.value,
					num_items: activeQty
				});
				var icId = data.eventIds ? data.eventIds.initiateCheckout : '';
				if (alreadyTrackedMetaExternally('InitiateCheckout')) {
					debugLog.events.InitiateCheckout = { source: 'third_party_native_deduped' };
				} else {
					fireMetaEvent('InitiateCheckout', snap, icId, false);
				}
				fireTikTokEvent('InitiateCheckout', snap, icId, false);
			}, 600);

			// 4a. AddToCart on package swap
			$(document).on('change', 'input[name="direct_checkout_product"]', function () {
				var newId = String($(this).val() || '');
				if (!newId || newId === activeId) return;
				activeId = newId;
				var prod = getProduct(newId);
				if (!prod) return;

				hasFiredAtc = true;
				if (atcDebounceTimer) clearTimeout(atcDebounceTimer);
				atcDebounceTimer = setTimeout(function () {
					var pcid = getContentId(prod);
					var eid = 'wcipc_atc_' + pcid + '_' + Date.now();
					var atcParams = {
						content_ids: [pcid],
						contents: [{ id: pcid, content_id: pcid, content_name: prod.name || '', quantity: 1, item_price: Number(prod.price) || 0, price: Number(prod.price) || 0 }],
						content_type: 'product',
						content_name: prod.name || '',
						value: Number(prod.price) || 0,
						currency: data.currency || 'BDT'
					};
					fireMetaEvent('AddToCart', atcParams, eid, true);
					fireTikTokEvent('AddToCart', atcParams, eid, true);
				}, 120);
			});

			// 4b. AddToCart on Upsell check
			$(document).on('change', 'input.wcipc-upsell-checkbox', function () {
				if (!$(this).is(':checked')) return;
				var uid = String($(this).val() || '');
				var uprod = upsellProducts[uid] || products[uid] || null;
				if (!uprod) return;

				hasFiredAtc = true;
				var ucid = getContentId(uprod);
				var eid = 'wcipc_upsell_atc_' + ucid + '_' + Date.now();
				var uParams = {
					content_ids: [ucid],
					contents: [{ id: ucid, content_id: ucid, content_name: uprod.name || '', quantity: 1, item_price: Number(uprod.price) || 0, price: Number(uprod.price) || 0 }],
					content_type: 'product',
					content_name: uprod.name || '',
					value: Number(uprod.price) || 0,
					currency: data.currency || 'BDT'
				};
				fireMetaEvent('AddToCart', uParams, eid, true);
				fireTikTokEvent('AddToCart', uParams, eid, true);
			});

			// 4c. Single Product / Catalog Checkout quantity increase & variation sync
			if (funnelType === 'single_product' || funnelType === 'catalog_checkout') {
				$(document).on('click', '.wcipc-sp-qty-plus', function () {
					hasFiredAtc = true;
					setTimeout(function () {
						var snap = buildActiveCheckoutSnapshot();
						if (!snap) return;
						var eid = 'wcipc_sp_qty_atc_' + Date.now();
						fireMetaEvent('AddToCart', snap, eid, true);
						fireTikTokEvent('AddToCart', snap, eid, true);
					}, 160);
				});

				$('form.variations_form').on('found_variation', function (event, variation) {
					if (!variation || !variation.variation_id) return;
					var vid = String(variation.variation_id);
					var vPrice = Number(variation.display_price) || (defaultProd ? Number(defaultProd.price) : 0);
					products[vid] = {
						id: vid,
						contentId: variation.sku ? String(variation.sku) : vid,
						name: defaultProd ? defaultProd.name : '',
						price: Math.round(vPrice * 100) / 100
					};
					activeId = vid;
					hasFiredAtc = true;
					var qty = getCurrentSpQty();
					var eid = 'wcipc_var_atc_' + vid + '_' + Date.now();
					var vParams = {
						content_ids: [vid],
						contents: [{ id: vid, content_id: vid, content_name: products[vid].name, quantity: qty, item_price: products[vid].price, price: products[vid].price }],
						content_type: 'product',
						content_name: products[vid].name,
						value: Math.round(products[vid].price * qty * 100) / 100,
						currency: data.currency || 'BDT'
					};
					fireMetaEvent('AddToCart', vParams, eid, true);
					fireTikTokEvent('AddToCart', vParams, eid, true);
				});
			}

			// 4d. First-interaction AddToCart
			$(document).on('focus', 'form.checkout #billing_first_name, form.checkout #billing_phone', function () {
				if (hasFiredAtc) return;
				hasFiredAtc = true;
				var snap = buildActiveCheckoutSnapshot();
				if (!snap) return;
				var eid = data.eventIds ? data.eventIds.addToCart : ('wcipc_atc_' + Date.now());
				if (alreadyTrackedMetaExternally('AddToCart')) {
					debugLog.events.AddToCart = { source: 'third_party_native_deduped' };
				} else {
					fireMetaEvent('AddToCart', snap, eid, false);
				}
				fireTikTokEvent('AddToCart', snap, eid, false);
			});

			// 5. AddPaymentInfo strictly ONCE on validated checkout submission
			$(document.body).on('checkout_place_order', function () {
				if (addPaymentFired) return true;
				if (!isCheckoutFormValidForEvent()) {
					debugLog.events.AddPaymentInfo = { source: 'skipped_incomplete_or_invalid_form' };
					return true;
				}
				var snap = buildActiveCheckoutSnapshot();
				if (!snap) return true;

				addPaymentFired = true;
				var eid = data.eventIds ? data.eventIds.addPaymentInfo : ('wcipc_api_' + Date.now());
				if (alreadyTrackedMetaExternally('AddPaymentInfo')) {
					debugLog.events.AddPaymentInfo = { source: 'third_party_native_deduped' };
				} else {
					fireMetaEvent('AddPaymentInfo', snap, eid, false);
				}
				fireTikTokEvent('AddPaymentInfo', snap, eid, false);
				return true;
			});
		});
	}
})(jQuery);
