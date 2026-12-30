jQuery(function ($) {
	'use strict';

	if (typeof wcipcIncompleteCapture === 'undefined' || !wcipcIncompleteCapture.ajaxUrl || !wcipcIncompleteCapture.nonce) {
		return;
	}

	var saveTimer = null;
	var activeXhr = null;
	var orderSubmitting = false;
	var submitClickGuard = false;
	var lastSavedFingerprint = '';

	// Stable per-tab session token so multiple edits from the same visitor update the same lead row cleanly.
	var sessionToken = '';
	try {
		sessionToken = window.sessionStorage ? (window.sessionStorage.getItem('wcipc_inc_sess') || '') : '';
		if (!sessionToken) {
			sessionToken = 'fc' + Math.random().toString(36).substring(2, 12) + Date.now().toString(36);
			if (window.sessionStorage) {
				window.sessionStorage.setItem('wcipc_inc_sess', sessionToken);
			}
		}
	} catch (e) {
		sessionToken = 'fc' + Date.now().toString(36);
	}

	function convertLocalizedDigitsClient(str) {
		if (!str) return '';
		var bn = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
		var ar = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
		var fa = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
		var out = String(str);
		for (var i = 0; i < 10; i++) {
			out = out.split(bn[i]).join(String(i)).split(ar[i]).join(String(i)).split(fa[i]).join(String(i));
		}
		return out;
	}

	function normalizeBdPhoneClient(raw) {
		var ascii = convertLocalizedDigitsClient(raw);
		var d = ascii.replace(/\D+/g, '');
		if (!d) return '';
		if (d.indexOf('00') === 0 && d.length > 11) {
			d = d.slice(2);
		}
		if (d.indexOf('8800') === 0 && d.length >= 13) {
			d = d.slice(3);
		} else if (d.indexOf('880') === 0 && d.length >= 12) {
			d = '0' + d.slice(3);
		} else if (d.length === 10 && /^1[3-9]\d{8}$/.test(d)) {
			d = '0' + d;
		}
		return d;
	}

	function isValidPhoneForCapture(raw) {
		var trimmed = $.trim(convertLocalizedDigitsClient(raw));
		if (!trimmed) return false;
		// Reject alphabetic or unexpected symbols.
		if (/[^0-9\s\+\-\(\)\.]/.test(trimmed)) return false;

		var norm = normalizeBdPhoneClient(trimmed);
		var onlyValidBd = (typeof wcipcIncompleteCapture.onlyValidBd === 'undefined') ? true : (parseInt(wcipcIncompleteCapture.onlyValidBd, 10) === 1);

		if (onlyValidBd) {
			var m = /^01[3-9](\d{8})$/.exec(norm);
			if (!m) return false;
			if (/(\d)\1{5,}/.test(norm)) return false;
			var badSeqs = ['01234567','12345678','23456789','98765432','87654321','76543210','11223344','22334455','44332211','12341234','12344321','00001111','11112222'];
			for (var i = 0; i < badSeqs.length; i++) {
				if (norm.indexOf(badSeqs[i]) !== -1) return false;
			}
			var sub = m[1];
			if (/^(\d)(\d)(\1\2){3}$/.test(sub)) return false;
			if (sub.slice(0, 4) === sub.slice(4) && Object.keys(sub.slice(0, 4).split('').reduce(function (acc, c) { acc[c] = 1; return acc; }, {})).length <= 2) return false;
			var freq = {};
			for (var j = 0; j < sub.length; j++) {
				freq[sub[j]] = (freq[sub[j]] || 0) + 1;
				if (freq[sub[j]] >= 7) return false;
			}
			return true;
		}

		return norm.length >= 8 && norm.length <= 15 && !/(\d)\1{5,}/.test(norm);
	}

	function getFieldVal(selector) {
		var $el = $(selector).first();
		return $el.length ? $.trim(String($el.val() || '')) : '';
	}

	function collectCustomFields() {
		var cf = {};
		var sizeVal = '';
		var colorVal = '';
		var colorNoteVal = '';

		// Legacy selectors from CartFlows / incomplete-order-plugin-v2
		var legacySize = getFieldVal('#billing__________________');
		var legacyColor = getFieldVal('#billing___________________');
		var legacyColorNote = getFieldVal('#billing_______________________________________________________');
		if (legacySize) sizeVal = legacySize;
		if (legacyColor) colorVal = legacyColor;
		if (legacyColorNote) colorNoteVal = legacyColorNote;

		// Dynamic FunnelCrafts custom fields (select, text, textarea, checked radios)
		$('form.checkout .woocommerce-billing-fields [name^="wcipc_"], #custom-direct-checkout-wrapper [name^="wcipc_cf_"], #custom-direct-checkout-wrapper [name^="wcipc_sp_cf_"]').each(function () {
			var $inp = $(this);
			var type = ($inp.attr('type') || '').toLowerCase();
			if (type === 'hidden' || type === 'submit' || type === 'button') return;
			if ((type === 'radio' || type === 'checkbox') && !$inp.is(':checked')) return;

			var val = $.trim(String($inp.val() || ''));
			if (!val) return;

			var $row = $inp.closest('.form-row');
			var label = $.trim($row.find('label').first().clone().children().remove().end().text().replace(/\*/g, '').replace(/:$/, '')) || $inp.attr('name');
			cf[label] = val;

			var crmKey = String($inp.attr('data-wcipc-crm-key') || $row.attr('data-wcipc-crm-key') || '').toLowerCase();
			if (crmKey === 'none') return;
			if (crmKey === 'size') {
				if (!sizeVal) sizeVal = val;
				return;
			}
			if (crmKey === 'color') {
				if (!colorVal) colorVal = val;
				return;
			}
			if (crmKey === 'color_note') {
				if (!colorNoteVal) colorNoteVal = val;
				return;
			}

			var lLow = label.toLowerCase();
			var hasColor = (lLow.indexOf('color') !== -1 || lLow.indexOf('colour') !== -1 || label.indexOf('কালার') !== -1 || label.indexOf('রং') !== -1 || label.indexOf('রঙ') !== -1);
			var hasSize = (lLow.indexOf('size') !== -1 || label.indexOf('সাইজ') !== -1 || label.indexOf('মাপ') !== -1);
			var hasNote = (lLow.indexOf('note') !== -1 || label.indexOf('নোট') !== -1);

			if (hasNote && (hasColor || hasSize)) {
				if (!colorNoteVal) colorNoteVal = val;
			} else if (hasSize) {
				if (!sizeVal) sizeVal = val;
			} else if (hasColor) {
				if (!colorVal) colorVal = val;
			}
		});

		return { fields: cf, size: sizeVal, color: colorVal, colorNote: colorNoteVal };
	}

	function collectLeadData() {
		var firstName = getFieldVal('#billing_first_name');
		var lastName = getFieldVal('#billing_last_name');
		var fullName = $.trim(firstName + (lastName ? ' ' + lastName : ''));

		var addr1 = getFieldVal('#billing_address_1');
		var city = getFieldVal('#billing_city');
		var fullAddress = addr1 + (city && addr1.toLowerCase().indexOf(city.toLowerCase()) === -1 ? (addr1 ? ', ' : '') + city : '');

		var phone = getFieldVal('#billing_phone');
		var cfInfo = collectCustomFields();

		var offerId = parseInt($('input[name="wcipc_offer_id"]').val(), 10) ||
			parseInt($('#custom-direct-checkout-wrapper').attr('data-offer-id'), 10) ||
			parseInt(wcipcIncompleteCapture.activeOfferId, 10) || 0;

		return {
			session_token: sessionToken,
			name: fullName,
			address: fullAddress,
			phone: phone,
			billing_select_size: cfInfo.size,
			billing_color: cfInfo.color,
			billing_color_note: cfInfo.colorNote,
			custom_fields: cfInfo.fields,
			offer_id: offerId,
			source_url: window.location.href
		};
	}

	function syncSessionTokenField() {
		$('#wcipc_inc_session_token').val(sessionToken);
	}
	syncSessionTokenField();
	$(document.body).on('updated_checkout', syncSessionTokenField);

	function sendLead(isUnload) {
		if (orderSubmitting || submitClickGuard) return;

		var lead = collectLeadData();
		if (!isValidPhoneForCapture(lead.phone)) {
			return;
		}
		var digits = normalizeBdPhoneClient(lead.phone);

		var fp = JSON.stringify([lead.name, lead.address, digits, lead.billing_select_size, lead.billing_color, lead.billing_color_note, lead.custom_fields]);
		if (fp === lastSavedFingerprint) {
			return;
		}

		if (isUnload && navigator.sendBeacon && typeof FormData !== 'undefined') {
			try {
				var fd = new FormData();
				fd.append('action', 'wcipc_save_incomplete_order');
				fd.append('security', wcipcIncompleteCapture.nonce);
				fd.append('data[session_token]', lead.session_token);
				fd.append('data[name]', lead.name);
				fd.append('data[address]', lead.address);
				fd.append('data[phone]', lead.phone);
				fd.append('data[billing_select_size]', lead.billing_select_size);
				fd.append('data[billing_color]', lead.billing_color);
				fd.append('data[billing_color_note]', lead.billing_color_note);
				fd.append('data[offer_id]', String(lead.offer_id));
				fd.append('data[source_url]', lead.source_url);
				Object.keys(lead.custom_fields).forEach(function (k) {
					fd.append('data[custom_fields][' + k + ']', lead.custom_fields[k]);
				});
				navigator.sendBeacon(wcipcIncompleteCapture.ajaxUrl, fd);
				lastSavedFingerprint = fp;
			} catch (e) {}
			return;
		}

		if (activeXhr && activeXhr.readyState !== 4) {
			try { activeXhr.abort(); } catch (e) {}
		}
		activeXhr = $.ajax({
			url: wcipcIncompleteCapture.ajaxUrl,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'wcipc_save_incomplete_order',
				security: wcipcIncompleteCapture.nonce,
				data: lead
			},
			success: function (res) {
				if (res && res.success) {
					lastSavedFingerprint = fp;
				}
			}
		});
	}

	function scheduleLeadSave() {
		if (orderSubmitting) return;
		if (saveTimer) {
			clearTimeout(saveTimer);
		}
		var delayMs = Math.max(3, parseInt(wcipcIncompleteCapture.captureDelay, 10) || 15) * 1000;
		saveTimer = setTimeout(function () {
			sendLead(false);
		}, delayMs);
	}

	// Capture on field edits across billing, custom checkout fields, product options & variations.
	$(document).on(
		'input change',
		'form.checkout input[name^="billing_"], form.checkout textarea[name^="billing_"], form.checkout select[name^="billing_"], form.checkout [name^="wcipc_"], #custom-direct-checkout-wrapper [name^="wcipc_"], input[name="direct_checkout_product"], input.wcipc-upsell-checkbox, .wcipc-sp-qty-display',
		scheduleLeadSave
	);
	$(document).on('found_variation', 'form.variations_form', scheduleLeadSave);

	// Fast capture when shopper finishes typing phone, name, or address (so CRM receives full name + address + phone!).
	$(document).on('blur', '#billing_phone, #billing_first_name, #billing_address_1', function () {
		if (orderSubmitting || submitClickGuard) return;
		setTimeout(function () {
			if (orderSubmitting || submitClickGuard) return;
			if (isValidPhoneForCapture(getFieldVal('#billing_phone'))) {
				if (saveTimer) clearTimeout(saveTimer);
				sendLead(false);
			}
		}, 120);
	});

	// Guard against blur-triggered capture when user taps/clicks Place Order button!
	$(document).on('mousedown touchstart', '#place_order, .wc-block-components-checkout-place-order-button', function () {
		submitClickGuard = true;
		if (saveTimer) {
			clearTimeout(saveTimer);
			saveTimer = null;
		}
		if (activeXhr && activeXhr.readyState !== 4) {
			try { activeXhr.abort(); } catch (e) {}
		}
		setTimeout(function () {
			if (!orderSubmitting) submitClickGuard = false;
		}, 1800);
	});

	// Mobile-reliable tab-switch & page-exit capture via sendBeacon (never fires while submitting an order).
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden' && !orderSubmitting && !submitClickGuard) {
			sendLead(true);
		}
	});
	window.addEventListener('beforeunload', function () {
		if (!orderSubmitting && !submitClickGuard) {
			sendLead(true);
		}
	});

	// Cancel pending & in-flight captures immediately when customer submits checkout.
	$(document.body).on('checkout_place_order', function () {
		orderSubmitting = true;
		submitClickGuard = true;
		syncSessionTokenField();
		if (saveTimer) {
			clearTimeout(saveTimer);
			saveTimer = null;
		}
		if (activeXhr && activeXhr.readyState !== 4) {
			try { activeXhr.abort(); } catch (e) {}
		}
		return true;
	});
	$(document.body).on('checkout_error', function () {
		orderSubmitting = false;
		submitClickGuard = false;
	});
});
