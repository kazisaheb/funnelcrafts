jQuery(function ($) {
	var i18n = window.wcipcAdminI18n || {};
	var toastTimer = null;

	function showToast(msg) {
		var $toast = $('#wcipc-toast');
		if (!$toast.length) return;
		$toast.find('.wcipc-toast-msg').text(msg);
		$toast.addClass('is-visible');
		if (toastTimer) clearTimeout(toastTimer);
		toastTimer = setTimeout(function () {
			$toast.removeClass('is-visible');
		}, 2400);
	}

	var isFormDirty = false;
	var allowUnload = false;
	var dirtyReady = false;
	var dirtyFormEl = null;
	var activeModalCallbacks = { onConfirm: null, onExtra: null };
	var csEditors = {};
	var initDynamicIdeWindow = null;
	var TRACKED_FORMS_SELECTOR = '#wcipc-offer-form, #wcipc-sp-settings-form, #wcipc-catalog-form, #wcipc-inc-settings-form, #wcipc-global-pixel-form, #wcipc-custom-scripts-form, #wcipc-protection-form';

	setTimeout(function () {
		dirtyReady = true;
	}, 350);

	var modalIcons = {
		warning: '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
		danger:  '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>',
		info:    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>',
		export:  '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>'
	};

	function escapeHtml(str) {
		return String(str || '').replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function closeModal() {
		$('#wcipc-modal-backdrop').removeClass('is-open').attr('aria-hidden', 'true');
		activeModalCallbacks = { onConfirm: null, onExtra: null };
	}

	function openModal(opts) {
		var $backdrop = $('#wcipc-modal-backdrop');
		if (!$backdrop.length) return;

		var tone = opts.tone || 'info';
		var iconKey = opts.icon || tone;
		$('#wcipc-modal-icon')
			.attr('class', 'wcipc-modal-icon wcipc-modal-icon--' + tone)
			.html(modalIcons[iconKey] || modalIcons[tone] || modalIcons.info);

		$('#wcipc-modal-title').text(opts.title || '');
		$('#wcipc-modal-desc').html(opts.descHtml || escapeHtml(opts.desc || ''));
		$('#wcipc-modal-cancel').text(opts.cancelText || i18n.cancel || 'Cancel');

		var $confirm = $('#wcipc-modal-confirm');
		$confirm
			.attr('class', 'wcipc-btn ' + (opts.confirmClass || 'wcipc-btn--primary'))
			.text(opts.confirmText || 'Confirm');

		var $extra = $('#wcipc-modal-extra');
		if (opts.extraText && typeof opts.onExtra === 'function') {
			$extra
				.attr('class', 'wcipc-btn ' + (opts.extraClass || 'wcipc-btn--danger-ghost'))
				.text(opts.extraText)
				.show();
		} else {
			$extra.hide();
		}

		activeModalCallbacks.onConfirm = opts.onConfirm || null;
		activeModalCallbacks.onExtra = opts.onExtra || null;

		$backdrop.addClass('is-open').attr('aria-hidden', 'false');
		setTimeout(function () { $confirm.trigger('focus'); }, 40);
	}

	$(document).on('click', '#wcipc-modal-cancel, #wcipc-modal-close-x', closeModal);
	$(document).on('click', '#wcipc-modal-backdrop', function (e) {
		if ($(e.target).is('#wcipc-modal-backdrop')) {
			closeModal();
		}
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('#wcipc-modal-backdrop').hasClass('is-open')) {
			closeModal();
		}
	});
	$(document).on('click', '#wcipc-modal-confirm', function () {
		var cb = activeModalCallbacks.onConfirm;
		closeModal();
		if (typeof cb === 'function') cb();
	});
	$(document).on('click', '#wcipc-modal-extra', function () {
		var cb = activeModalCallbacks.onExtra;
		closeModal();
		if (typeof cb === 'function') cb();
	});

	function resolveTrackedForm(sourceEl) {
		if (sourceEl && sourceEl.nodeType === 1) {
			var $src = $(sourceEl);
			if ($src.is(TRACKED_FORMS_SELECTOR)) {
				return sourceEl;
			}
			var $closest = $src.closest(TRACKED_FORMS_SELECTOR);
			if ($closest.length) {
				return $closest[0];
			}
		}
		var $first = $(TRACKED_FORMS_SELECTOR).first();
		return $first.length ? $first[0] : null;
	}

	function markDirty(sourceEl) {
		if (!dirtyReady) return;
		var targetForm = resolveTrackedForm(sourceEl && sourceEl.target ? sourceEl.target : sourceEl);
		if (!targetForm) return;
		dirtyFormEl = targetForm;
		isFormDirty = true;
		$('.wcipc-dirty-pill').addClass('is-dirty');
	}

	function syncCodeMirrorEditors() {
		Object.keys(csEditors).forEach(function (fid) {
			try { csEditors[fid].save(); } catch (e) {}
		});
	}

	// Track input/change across ALL FunnelCrafts panels & settings forms
	$(document).on('change input', TRACKED_FORMS_SELECTOR, function (e) {
		var $t = $(e.target);
		if ($t.is('input, select, textarea') && !$t.prop('readonly') && $t.attr('type') !== 'hidden') {
			markDirty(this);
		}
	});

	// Allow clean submit without unsaved warning on any tracked panel form
	$(document).on('submit', TRACKED_FORMS_SELECTOR, function () {
		syncCodeMirrorEditors();
		allowUnload = true;
		isFormDirty = false;
		$('.wcipc-dirty-pill').removeClass('is-dirty');
	});

	// Intercept leaving ANY panel with unsaved changes via any internal link (topbar, tabs, WP sidebar)
	$(document).on('click', 'a[href]', function (e) {
		if (!isFormDirty || allowUnload) return;
		var $link = $(this);
		var href = $link.attr('href') || '';
		var target = ($link.attr('target') || '').toLowerCase();

		if (!href || href === '#' || href.indexOf('javascript:') === 0 || target === '_blank') {
			return;
		}

		e.preventDefault();
		closeTopbarDropdown();
		openModal({
			tone: 'warning',
			title: i18n.unsavedTitle || 'Unsaved Changes',
			desc: i18n.unsavedDesc || 'You have unsaved changes on this page. Leaving now will discard your recent edits.',
			cancelText: i18n.stayEditing || 'Stay & Keep Editing',
			extraText: i18n.discardLeave || 'Discard & Leave',
			extraClass: 'wcipc-btn--danger-ghost',
			confirmText: i18n.saveNow || 'Save Changes',
			confirmClass: 'wcipc-btn--primary',
			onExtra: function () {
				allowUnload = true;
				isFormDirty = false;
				window.location.href = href;
			},
			onConfirm: function () {
				syncCodeMirrorEditors();
				allowUnload = true;
				isFormDirty = false;
				var formEl = dirtyFormEl || resolveTrackedForm(null);
				if (formEl) {
					if (typeof formEl.requestSubmit === 'function') {
						formEl.requestSubmit();
					} else {
						$(formEl).trigger('submit');
					}
				}
			}
		});
	});

	// Browser fallback guard if closing tab or hitting refresh with unsaved edits
	$(window).on('beforeunload', function (e) {
		if (isFormDirty && !allowUnload) {
			e.preventDefault();
			e.returnValue = '';
			return '';
		}
	});

	// Professional Confirmation Modal for Deleting a Funnel
	$(document).on('click', '.wcipc-confirm-delete', function (e) {
		e.preventDefault();
		closeAllRowMenus();
		var href = $(this).attr('href');
		var offerName = $(this).data('offer-name') || 'this funnel';
		var offerId = $(this).data('offer-id');
		var labelHtml = '<strong>' + escapeHtml(offerName) + '</strong>' + (offerId ? ' (#' + escapeHtml(offerId) + ')' : '');

		openModal({
			tone: 'danger',
			title: i18n.deleteTitle || 'Delete Funnel?',
			descHtml: escapeHtml(i18n.deleteDescPrefix || 'Are you sure you want to permanently delete') + ' ' + labelHtml + '? ' + escapeHtml(i18n.deleteDescSuffix || 'Pages using its shortcode will stop rendering this offer. This action cannot be undone.'),
			cancelText: i18n.cancel || 'Cancel',
			confirmText: i18n.deleteConfirm || 'Yes, Delete Funnel',
			confirmClass: 'wcipc-btn--danger',
			onConfirm: function () {
				window.location.href = href;
			}
		});
	});

	// Professional Confirmation Modal for Duplicating a Funnel
	$(document).on('click', '.wcipc-confirm-duplicate', function (e) {
		e.preventDefault();
		closeAllRowMenus();
		var href = $(this).attr('href');
		var offerName = $(this).data('offer-name') || 'this funnel';
		var offerId = $(this).data('offer-id');
		var labelHtml = '<strong>' + escapeHtml(offerName) + '</strong>' + (offerId ? ' (#' + escapeHtml(offerId) + ')' : '');

		openModal({
			tone: 'info',
			title: i18n.dupTitle || 'Duplicate Funnel?',
			descHtml: escapeHtml(i18n.dupDescPrefix || 'Create a complete copy of') + ' ' + labelHtml + ' ' + escapeHtml(i18n.dupDescSuffix || 'including all products, billing fields, custom titles, button styling, Thank You settings, and a new dedicated landing page?'),
			cancelText: i18n.cancel || 'Cancel',
			confirmText: i18n.dupConfirm || 'Yes, Duplicate Funnel',
			confirmClass: 'wcipc-btn--primary',
			onConfirm: function () {
				window.location.href = href;
			}
		});
	});


	// Collapsible 3-Dot Row Actions Dropdown (Viewport-Positioned — Never Clipped by Table Overflow)
	function closeAllRowMenus() {
		$('.wcipc-row-menu.is-open').removeClass('is-open');
		$('.wcipc-kebab-btn[aria-expanded="true"]').attr('aria-expanded', 'false');
	}

	$(document).on('click', '.wcipc-kebab-btn', function (e) {
		e.preventDefault();
		e.stopPropagation();

		var $btn = $(this);
		var $menu = $btn.siblings('.wcipc-row-menu');
		var wasOpen = $menu.hasClass('is-open');

		closeAllRowMenus();
		if (wasOpen) {
			return;
		}

		$menu.addClass('is-open');
		$btn.attr('aria-expanded', 'true');

		var rect = $btn[0].getBoundingClientRect();
		var menuW = $menu.outerWidth() || 176;
		var menuH = $menu.outerHeight() || 168;
		var vw = window.innerWidth || document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;

		var left = rect.right - menuW;
		if (left < 10) left = 10;
		if (left + menuW > vw - 10) left = vw - menuW - 10;

		var top = rect.bottom + 6;
		if (top + menuH > vh - 12 && rect.top - menuH - 6 > 10) {
			top = rect.top - menuH - 6;
		}

		$menu.css({ top: Math.round(top) + 'px', left: Math.round(left) + 'px' });
	});

	$(document).on('click', function (e) {
		if (!$(e.target).closest('.wcipc-kebab-wrap').length) {
			closeAllRowMenus();
		}
	});

	$(document).on('keydown', function (e) {
		if (e.key === 'Escape') {
			closeAllRowMenus();
		}
	});

	$(window).on('scroll resize', closeAllRowMenus);
	$('.wcipc-table-scroll').on('scroll', closeAllRowMenus);

	// Professional Confirmation Modal for Exporting a Funnel as JSON
	$(document).on('click', '.wcipc-confirm-export', function (e) {
		e.preventDefault();
		closeAllRowMenus();

		var href = $(this).attr('href');
		var offerName = $(this).data('offer-name') || 'this funnel';
		var offerId = $(this).data('offer-id');
		var labelHtml = '<strong>' + escapeHtml(offerName) + '</strong>' + (offerId ? ' (#' + escapeHtml(offerId) + ')' : '');

		openModal({
			tone: 'info',
			icon: 'export',
			title: i18n.exportTitle || 'Export Funnel as JSON?',
			descHtml: escapeHtml(i18n.exportDescPrefix || 'Download a complete portable JSON export of') + ' ' + labelHtml + ' ' + escapeHtml(i18n.exportDescSuffix || 'including all offer settings, products, images, Elementor landing page, and Thank You page?'),
			cancelText: i18n.cancel || 'Cancel',
			confirmText: i18n.exportConfirm || 'Yes, Export JSON',
			confirmClass: 'wcipc-btn--primary',
			onConfirm: function () {
				showToast(i18n.exportingToast || 'Preparing funnel JSON download…');
				window.location.href = href;
			}
		});
	});

	// 1. Topbar 3-Dot More Dropdown (License Active & Support) + Collapsible License Drawer Toggle
	function closeTopbarDropdown() {
		$('#wcipc-topbar-dropdown').removeClass('is-open').attr('aria-hidden', 'true');
		$('#wcipc-topbar-more-toggle').attr('aria-expanded', 'false');
	}

	$(document).on('click', '#wcipc-topbar-more-toggle', function (e) {
		e.preventDefault();
		e.stopPropagation();
		var $dd = $('#wcipc-topbar-dropdown');
		var willOpen = !$dd.hasClass('is-open');
		closeAllRowMenus();
		$dd.toggleClass('is-open', willOpen).attr('aria-hidden', willOpen ? 'false' : 'true');
		$(this).attr('aria-expanded', willOpen ? 'true' : 'false');
	});

	$(document).on('click', function (e) {
		if (!$(e.target).closest('.wcipc-topbar-more-wrap').length) {
			closeTopbarDropdown();
		}
	});

	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('#wcipc-topbar-dropdown').hasClass('is-open')) {
			closeTopbarDropdown();
		}
	});

	$(document).on('click', '#wcipc-license-pill-toggle, #wcipc-license-drawer-close', function () {
		closeTopbarDropdown();
		var $drawer = $('#wcipc-license-drawer');
		var isOpen = $drawer.is(':visible');
		$drawer.slideToggle(180);
		$('#wcipc-license-pill-toggle').attr('aria-expanded', isOpen ? 'false' : 'true');
	});

	// 2. Dotted License Key Visibility Eye Toggle
	$(document).on('click', '#wcipc-toggle-key-vis', function () {
		var $input = $('#wcipc_license_key_input');
		var $btn = $(this);
		if ($input.attr('type') === 'password') {
			$input.attr('type', 'text').css('letter-spacing', 'normal');
			$btn.attr('aria-label', i18n.hideKey || 'Hide license key').addClass('is-shown');
		} else {
			$input.attr('type', 'password').css('letter-spacing', '2px');
			$btn.attr('aria-label', i18n.showKey || 'Show license key').removeClass('is-shown');
		}
	});

	// 3. Client-Side Instant Search Filter for Offers Directory
	$(document).on('input', '#wcipc-offer-search', function () {
		var q = $(this).val().toLowerCase().trim();
		$('#wcipc-offers-table tbody tr').each(function () {
			var txt = $(this).text().toLowerCase();
			$(this).toggle(q === '' || txt.indexOf(q) !== -1);
		});
	});

	// 4. Horizontal Studio Tab Switcher + Visual Funnel Flow Stepper Sync
	function refreshIdeEditorsInPanel($panel) {
		if (!$panel || !$panel.length) return;
		$panel.find('.wcipc-ide-window').each(function () {
			var fid = String($(this).data('editor-id') || '');
			var cm = fid ? csEditors[fid] : null;
			if (!cm) return;
			try { cm.refresh(); } catch (e) {}
			if (cm._wcipcPendingAutoCollapse && typeof cm._wcipcAutoCollapse === 'function') {
				cm._wcipcPendingAutoCollapse = false;
				try { cm._wcipcAutoCollapse(); } catch (e) {}
			} else if (typeof cm._wcipcRefreshFoldGutter === 'function') {
				try { cm._wcipcRefreshFoldGutter(); } catch (e) {}
			}
			if (typeof cm._wcipcRefreshMinimap === 'function') {
				try { cm._wcipcRefreshMinimap(); } catch (e) {}
			}
		});
	}

	function toggleCollapsibleScriptCard($card, forceExpand) {
		if (!$card || !$card.length) return;
		var $body = $card.children('.wcipc-collapsible-body').first();
		if (!$body.length) {
			$body = $card.find('.wcipc-collapsible-body').first();
		}
		var $btn = $card.children('.wcipc-collapsible-head').find('.wcipc-collapsible-toggle').first();
		if (!$btn.length) {
			$btn = $card.find('.wcipc-collapsible-toggle').first();
		}
		if (!$body.length) return;

		var isCurrentlyCollapsed = $card.hasClass('is-collapsed');
		var willExpand = (typeof forceExpand === 'boolean') ? forceExpand : isCurrentlyCollapsed;
		if (willExpand === !isCurrentlyCollapsed) {
			return;
		}
		$card.toggleClass('is-collapsed', !willExpand);
		if ($btn.length) {
			$btn.attr('aria-expanded', willExpand ? 'true' : 'false');
			$btn.find('.wcipc-collapsible-toggle-text').text(willExpand ? 'Collapse' : 'Expand');
		}

		if (willExpand) {
			$body.stop(true, true).slideDown(150, function () {
				refreshIdeEditorsInPanel($body);
				if ($body.find('.wc-enhanced-select, .wc-product-search').length) {
					$body.find('.select2-container').css('width', '100%');
					$(document.body).trigger('wc-enhanced-select-init');
				}
				var ssInst = $card.data('ssPreviewInst');
				if (ssInst && typeof ssInst.evaluateMode === 'function') {
					ssInst.evaluateMode(false);
				}
			});
			setTimeout(function () {
				refreshIdeEditorsInPanel($body);
			}, 30);
		} else {
			$body.stop(true, true).slideUp(130);
		}
	}

	function initCollapsibleAdminSections() {
		var toggleBtnHtml =
			'<button type="button" class="wcipc-collapsible-toggle" aria-expanded="false">' +
				'<span class="wcipc-collapsible-toggle-text">Expand</span>' +
				'<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>' +
			'</button>';

		$('.wcipc-studio .wcipc-settings-card').each(function () {
			var $card = $(this);
			if ($card.hasClass('wcipc-collapsible-card') || $card.closest('.wcipc-modal').length || $card.is('#wcipc-inc-settings-drawer, #wcipc-inc-studio-card')) {
				return;
			}
			var $head = $card.children('.wcipc-settings-card-head').first();
			if (!$head.length) {
				return;
			}

			var $bodySiblings = $head.nextAll();
			if (!$bodySiblings.length) {
				return;
			}

			var $bodyWrap = $('<div class="wcipc-collapsible-body" style="display:none;"></div>');
			$bodyWrap.append($bodySiblings);
			$card.append($bodyWrap);
			$card.addClass('wcipc-collapsible-card is-collapsed');
			$head.addClass('wcipc-collapsible-head');

			if (!$head.children('.wcipc-collapsible-head-meta').length) {
				var $meta = $('<div class="wcipc-collapsible-head-meta"></div>');
				var $rightControls = $head.children().slice(1);
				if ($rightControls.length) {
					$meta.append($rightControls);
				}
				$meta.append(toggleBtnHtml);
				$head.append($meta);
			}
		});
	}

	initCollapsibleAdminSections();

	$(document).on('click', '.wcipc-collapsible-head', function (e) {
		var $head = $(this);
		var $card = $head.closest('.wcipc-collapsible-card');
		if (!$card.length) return;
		if ($(e.target).closest('a, input, select, textarea, label, .wcipc-switch, button:not(.wcipc-collapsible-toggle)').length) {
			return;
		}
		if ($(e.target).closest('.wcipc-collapsible-toggle').length) {
			e.preventDefault();
		}
		e.stopPropagation();
		toggleCollapsibleScriptCard($card);
	});

	// Auto-expand collapsed section smoothly if a user turns ON a card's master toggle switch directly from its header.
	$(document).on('change', '.wcipc-collapsible-head > .wcipc-collapsible-head-meta input[type="checkbox"]', function () {
		if ($(this).is(':checked')) {
			var $card = $(this).closest('.wcipc-collapsible-card');
			if ($card.hasClass('is-collapsed')) {
				toggleCollapsibleScriptCard($card, true);
			}
		}
	});

	function activateSubtab(target) {
		if (!target) return;
		$('.wcipc-tab-btn').removeClass('is-active');
		$('.wcipc-tab-btn[data-subtab="' + target + '"]').addClass('is-active');
		$('.wcipc-sub-panel').hide();
		var $targetPanel = $('.wcipc-sub-panel[data-subpanel="' + target + '"]');
		$targetPanel.fadeIn(110, function () {
			refreshIdeEditorsInPanel($targetPanel);
		});
		setTimeout(function () {
			refreshIdeEditorsInPanel($targetPanel);
		}, 25);
		$('#wcipc_subtab_field').val(target);

		// Sync 2-step funnel visualizer active ring
		$('.wcipc-flow-card').removeClass('is-step-active');
		if (target === 'thankyou') {
			$('.wcipc-flow-card[data-flow-step="thankyou"]').addClass('is-step-active');
		} else {
			$('.wcipc-flow-card[data-flow-step="checkout"]').addClass('is-step-active');
		}

		if (target === 'products' || target === 'upsell') {
			$(document.body).trigger('wc-enhanced-select-init');
		}
	}

	$(document).on('click', '.wcipc-tab-btn', function () {
		activateSubtab($(this).data('subtab'));
	});

	// Clicking a step in the 2-step funnel visualizer jumps directly to its tab
	$(document).on('click', '.wcipc-flow-card', function (e) {
		if ($(e.target).closest('a, button').length) {
			return;
		}
		var step = $(this).data('flow-step');
		activateSubtab(step === 'thankyou' ? 'thankyou' : 'products');
	});

	// Mark unsaved changes dot on form edits inside Offer Editor
	// Offer form inputs are tracked via unified TRACKED_FORMS_SELECTOR above.

	// 5. WP Color Pickers
	if ($.fn.wpColorPicker) {
		$('.wcipc-color-field').wpColorPicker({
			change: function () { markDirty(); }
		});
		$('.wcipc-btn-color-field').wpColorPicker({
			change: function () { markDirty(); setTimeout(updateButtonPreview, 40); },
			clear: function () { markDirty(); setTimeout(updateButtonPreview, 40); }
		});
	}

	// 6. Offer Product Rows
	function syncDefaultRadios() {
		$('#wcipc-items-table tbody tr').each(function () {
			var pid = $(this).find('.wcipc-product-select').val() || '';
			$(this).find('.wcipc-default-radio').val(pid);
		});
	}

	var rowIndex = $('#wcipc-items-table tbody tr').length;

	$('#wcipc-add-row').on('click', function () {
		var html =
			'<tr class="wcipc-item-row">' +
				'<td style="text-align:center;"><span class="wcipc-drag-handle" title="' + (i18n.dragToReorder || 'Drag to reorder') + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="5" r="1.8"/><circle cx="15" cy="5" r="1.8"/><circle cx="9" cy="12" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="9" cy="19" r="1.8"/><circle cx="15" cy="19" r="1.8"/></svg></span></td>' +
				'<td style="text-align:center;">' +
					'<input type="radio" name="wcipc_default_id" class="wcipc-default-radio" value="">' +
				'</td>' +
				'<td>' +
					'<div class="wcipc-prod-picker-wrap">' +
						'<img src="' + escapeHtml(i18n.placeholderImg || '') + '" alt="" width="38" height="38" class="wcipc-row-prod-thumb">' +
						'<div style="flex:1;min-width:0;">' +
							'<select class="wc-product-search wcipc-product-select" style="width:100%;" name="wcipc_items[' + rowIndex + '][product_id]" data-placeholder="' + (i18n.searchProduct || 'Search for a product or variation…') + '" data-action="woocommerce_json_search_products_and_variations"></select>' +
						'</div>' +
					'</div>' +
				'</td>' +
				'<td>' +
					'<input type="text" class="wcipc-input wcipc-badge-input" name="wcipc_items[' + rowIndex + '][badge]" value="" placeholder="' + (i18n.badgePlaceholder || 'e.g. Best Value, Most Popular') + '">' +
				'</td>' +
				'<td>' +
					'<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-row">' + (i18n.remove || 'Remove') + '</button>' +
				'</td>' +
			'</tr>';

		$('#wcipc-items-table tbody').append(html);
		rowIndex++;
		$(document.body).trigger('wc-enhanced-select-init');
		reindexProductRows();
		markDirty();
	});

	$(document).on('click', '.wcipc-remove-row', function () {
		if ($('#wcipc-items-table tbody tr').length > 1) {
			$(this).closest('tr').remove();
			reindexProductRows();
			markDirty();
		}
	});

	$(document).on('change', '.wcipc-product-select', syncDefaultRadios);

	
	// 6b. Per-Offer Upsell Toggle, Dynamic Product Rows & Reindexing
	$('#wcipc_upsell_enabled').on('change', function () {
		if ($(this).is(':checked')) {
			$('#wcipc-upsell-settings-body').slideDown(160, function () {
				$(document.body).trigger('wc-enhanced-select-init');
			});
		} else {
			$('#wcipc-upsell-settings-body').slideUp(160);
		}
	});

	function reindexUpsellRows() {
		$('#wcipc-upsell-items-table tbody tr.wcipc-upsell-item-row').each(function (idx) {
			$(this).find('.wcipc-upsell-select').attr('name', 'wcipc_upsell_items[' + idx + '][product_id]');
			$(this).find('.wcipc-upsell-badge-input').attr('name', 'wcipc_upsell_items[' + idx + '][badge]');
		});
	}

	var upsellRowIndex = $('#wcipc-upsell-items-table tbody tr').length;

	$('#wcipc-add-upsell-row').on('click', function () {
		var html =
			'<tr class="wcipc-upsell-item-row">' +
				'<td style="text-align:center;"><span class="wcipc-drag-handle" title="' + (i18n.dragToReorder || 'Drag to reorder') + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="5" r="1.8"/><circle cx="15" cy="5" r="1.8"/><circle cx="9" cy="12" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="9" cy="19" r="1.8"/><circle cx="15" cy="19" r="1.8"/></svg></span></td>' +
				'<td>' +
					'<select class="wc-product-search wcipc-upsell-select" style="width:100%;" name="wcipc_upsell_items[' + upsellRowIndex + '][product_id]" data-placeholder="' + (i18n.searchProduct || 'Search for a product or variation…') + '" data-action="woocommerce_json_search_products_and_variations"></select>' +
				'</td>' +
				'<td>' +
					'<input type="text" class="wcipc-input wcipc-upsell-badge-input" name="wcipc_upsell_items[' + upsellRowIndex + '][badge]" value="" placeholder="e.g. Special Add-On, Save 30%">' +
				'</td>' +
				'<td>' +
					'<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-upsell-row">' + (i18n.remove || 'Remove') + '</button>' +
				'</td>' +
			'</tr>';

		$('#wcipc-upsell-items-table tbody').append(html);
		upsellRowIndex++;
		$(document.body).trigger('wc-enhanced-select-init');
		reindexUpsellRows();
		markDirty();
	});

	$(document).on('click', '.wcipc-remove-upsell-row', function () {
		if ($('#wcipc-upsell-items-table tbody tr').length > 1) {
			$(this).closest('tr').remove();
			reindexUpsellRows();
			markDirty();
		} else {
			$(this).closest('tr').find('.wcipc-upsell-select').val(null).trigger('change');
			$(this).closest('tr').find('.wcipc-upsell-badge-input').val('');
			markDirty();
		}
	});

	// 7. Copy Shortcode + Toast Notification
	$(document).on('click', '.wcipc-copy-inline-sc', function () {
		var sc = $(this).data('shortcode');
		var $btn = $(this);
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(sc);
		} else {
			var $tmp = $('<input>').val(sc).appendTo('body').select();
			document.execCommand('copy');
			$tmp.remove();
		}
		var $labelTarget = $btn.find('span').length ? $btn.find('span').first() : $btn;
		var oldText = $labelTarget.text();
		$labelTarget.text(i18n.copied || 'Copied!');
		showToast((i18n.copiedToast || 'Copied shortcode:') + ' ' + sc);
		setTimeout(function () {
			$labelTarget.text(oldText);
		}, 1400);
	});

	// 8. Per-Offer Thank You Page Toggle & Dynamic Buttons
	$('#wcipc_ty_enabled').on('change', function () {
		if ($(this).is(':checked')) {
			$('#wcipc-ty-settings-body').slideDown(160);
		} else {
			$('#wcipc-ty-settings-body').slideUp(160);
		}
	});

	var tyBtnIndex = $('#wcipc-ty-buttons-table tbody tr').length;

	$('#wcipc-add-ty-btn').on('click', function () {
		var defaultColor = $('#wcipc_theme_color').val() || '#16a34a';
		var html =
			'<tr class="wcipc-ty-btn-row">' +
				'<td><input type="text" class="wcipc-input" name="wcipc_ty_buttons[' + tyBtnIndex + '][label]" value="" placeholder="' + (i18n.btnLabelPh || 'e.g. Back to Shop') + '"></td>' +
				'<td><input type="text" class="wcipc-input" name="wcipc_ty_buttons[' + tyBtnIndex + '][url]" value="" placeholder="https://…"></td>' +
				'<td><select class="wcipc-select" name="wcipc_ty_buttons[' + tyBtnIndex + '][style]"><option value="solid">' + (i18n.solid || 'Solid') + '</option><option value="outline">' + (i18n.outline || 'Outline') + '</option></select></td>' +
				'<td><input type="color" name="wcipc_ty_buttons[' + tyBtnIndex + '][bg_color]" value="' + defaultColor + '" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>' +
				'<td><input type="color" name="wcipc_ty_buttons[' + tyBtnIndex + '][text_color]" value="#ffffff" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>' +
				'<td style="text-align:center;"><label class="wcipc-switch"><input type="checkbox" name="wcipc_ty_buttons[' + tyBtnIndex + '][new_tab]" value="1"><span class="wcipc-switch-slider"></span></label></td>' +
				'<td><button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-ty-btn">' + (i18n.remove || 'Remove') + '</button></td>' +
			'</tr>';
		$('#wcipc-ty-buttons-table tbody').append(html);
		tyBtnIndex++;
		markDirty();
	});

	$(document).on('click', '.wcipc-remove-ty-btn', function () {
		$(this).closest('tr').remove();
		markDirty();
	});

	// 9. Custom Checkout Fields Builder (with Drag Handle, Default Value & CRM Key Mapping)
	function buildCrmKeySelectHtml(inputName, selectedKey) {
		var key = selectedKey || 'auto';
		return (
			'<div class="wcipc-cf-crm-map-row" style="margin-top:6px;display:flex;align-items:center;gap:6px;">' +
				'<span style="font-size:11px;font-weight:600;color:#64748b;white-space:nowrap;">CRM Key:</span>' +
				'<select class="wcipc-select" name="' + escapeHtml(inputName) + '" style="height:30px !important;min-height:30px !important;font-size:12px !important;flex:1;">' +
					'<option value="auto"' + (key === 'auto' ? ' selected' : '') + '>Auto-detect (Size / Color / Note)</option>' +
					'<option value="size"' + (key === 'size' ? ' selected' : '') + '>Size (CRM: size)</option>' +
					'<option value="color"' + (key === 'color' ? ' selected' : '') + '>Color (CRM: color)</option>' +
					'<option value="color_note"' + (key === 'color_note' ? ' selected' : '') + '>Color Note (CRM: color_note)</option>' +
					'<option value="none"' + (key === 'none' ? ' selected' : '') + '>None (Order Dashboard Only)</option>' +
				'</select>' +
			'</div>'
		);
	}

	var cfIndex = $('#wcipc-custom-fields-table tbody tr').length;

	function appendCustomFieldRow(preset) {
		preset = preset || {};
		var count = $('#wcipc-custom-fields-table tbody tr.wcipc-cf-row').length;
		var prio = preset.priority || (120 + (count * 10));
		var fType = preset.type || 'wcipc_radio_icon';
		var fWidth = preset.width || 'full';
		var isReq = preset.required ? ' checked="checked"' : '';
		var crmKey = preset.crmKey || 'auto';
		var html =
			'<tr class="wcipc-cf-row">' +
				'<td style="text-align:center;"><span class="wcipc-drag-handle" title="' + (i18n.dragToReorder || 'Drag to reorder') + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="5" r="1.8"/><circle cx="15" cy="5" r="1.8"/><circle cx="9" cy="12" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="9" cy="19" r="1.8"/><circle cx="15" cy="19" r="1.8"/></svg></span></td>' +
				'<td>' +
					'<input type="hidden" name="wcipc_custom_fields[' + cfIndex + '][key]" value="">' +
					'<input type="text" class="wcipc-input" name="wcipc_custom_fields[' + cfIndex + '][label]" value="' + escapeHtml(preset.label || '') + '" placeholder="' + (i18n.cfLabelPh || 'e.g. Select Size') + '">' +
				'</td>' +
				'<td>' +
					'<select class="wcipc-select" name="wcipc_custom_fields[' + cfIndex + '][type]">' +
						'<option value="wcipc_radio_icon"' + (fType === 'wcipc_radio_icon' ? ' selected' : '') + '>' + (i18n.typeRadioIcon || 'Radio (with Icons)') + '</option>' +
						'<option value="select"' + (fType === 'select' ? ' selected' : '') + '>' + (i18n.typeSelect || 'Select Dropdown') + '</option>' +
						'<option value="radio"' + (fType === 'radio' ? ' selected' : '') + '>' + (i18n.typeRadio || 'Standard Radio') + '</option>' +
						'<option value="text"' + (fType === 'text' ? ' selected' : '') + '>' + (i18n.typeText || 'Text Input') + '</option>' +
						'<option value="textarea"' + (fType === 'textarea' ? ' selected' : '') + '>' + (i18n.typeTextarea || 'Textarea') + '</option>' +
					'</select>' +
				'</td>' +
				'<td>' +
					'<textarea rows="2" class="wcipc-textarea" name="wcipc_custom_fields[' + cfIndex + '][options]" placeholder="🚚 | Inside Dhaka&#10;✈️ | Outside Dhaka">' + escapeHtml(preset.options || '') + '</textarea>' +
					'<input type="text" class="wcipc-input" style="margin-top:6px;" name="wcipc_custom_fields[' + cfIndex + '][default]" value="' + escapeHtml(preset.defVal || '') + '" placeholder="' + (i18n.defaultValueOpt || 'Default Value (optional, e.g. 36)') + '">' +
					buildCrmKeySelectHtml('wcipc_custom_fields[' + cfIndex + '][crm_key]', crmKey) +
				'</td>' +
				'<td style="text-align:center;">' +
					'<label class="wcipc-switch"><input type="checkbox" name="wcipc_custom_fields[' + cfIndex + '][required]" value="1"' + isReq + '><span class="wcipc-switch-slider"></span></label>' +
				'</td>' +
				'<td>' +
					'<select class="wcipc-select" name="wcipc_custom_fields[' + cfIndex + '][width]">' +
						'<option value="full"' + (fWidth === 'full' ? ' selected' : '') + '>' + (i18n.fullWidth || 'Full Width') + '</option>' +
						'<option value="half"' + (fWidth === 'half' ? ' selected' : '') + '>' + (i18n.halfWidth || 'Half Width') + '</option>' +
					'</select>' +
				'</td>' +
				'<td>' +
					'<input type="number" class="wcipc-input wcipc-cf-priority-input" style="width:68px;" name="wcipc_custom_fields[' + cfIndex + '][priority]" value="' + prio + '">' +
				'</td>' +
				'<td>' +
					'<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-remove-cf-row">' + (i18n.remove || 'Remove') + '</button>' +
				'</td>' +
			'</tr>';

		$('#wcipc-custom-fields-table tbody').append(html);
		cfIndex++;
		reindexCustomFieldRows(false);
		markDirty();
	}

	$('#wcipc-add-cf-row').on('click', function () {
		appendCustomFieldRow({ width: 'full' });
	});

	$('#wcipc-cf-quick-size').on('click', function () {
		appendCustomFieldRow({
			label: 'সাইজ (Size)',
			type: 'select',
			options: 'S, M, L, XL, XXL',
			defVal: 'L',
			required: true,
			width: 'half',
			crmKey: 'size'
		});
		showToast('Size field added — mapped to CRM Size.');
	});

	$('#wcipc-cf-quick-color').on('click', function () {
		appendCustomFieldRow({
			label: 'কালার (Color)',
			type: 'select',
			options: 'ব্ল্যাক, স্কিন, ব্রাউন',
			defVal: 'ব্ল্যাক',
			required: true,
			width: 'half',
			crmKey: 'color'
		});
		showToast('Color field added — mapped to CRM Color.');
	});

	$('#wcipc-cf-quick-color-note').on('click', function () {
		appendCustomFieldRow({
			label: 'কালার নোট (Color Note)',
			type: 'text',
			options: '',
			defVal: '',
			required: false,
			width: 'full',
			crmKey: 'color_note'
		});
		showToast('Color Note field added — mapped to CRM Color Note.');
	});

	$(document).on('click', '.wcipc-remove-cf-row', function () {
		$(this).closest('tr').remove();
		reindexCustomFieldRows(false);
		markDirty();
	});

	// 10. Drag-and-Drop Row Reordering (Products, Billing Fields & Custom Checkout Fields)
	function reindexProductRows() {
		$('#wcipc-items-table tbody tr.wcipc-item-row').each(function (idx) {
			$(this).find('.wcipc-product-select').attr('name', 'wcipc_items[' + idx + '][product_id]');
			$(this).find('.wcipc-badge-input').attr('name', 'wcipc_items[' + idx + '][badge]');
		});
		syncDefaultRadios();
	}

	function recalculateBillingPriorities() {
		$('#wcipc-billing-fields-table tbody tr.wcipc-billing-row').each(function (idx) {
			$(this).find('.wcipc-priority-input').val((idx + 1) * 10);
		});
	}

	function reindexCustomFieldRows(updatePriorities) {
		$('#wcipc-custom-fields-table tbody tr.wcipc-cf-row').each(function (idx) {
			$(this).find('input, select, textarea').each(function () {
				var name = $(this).attr('name');
				if (name && name.indexOf('wcipc_custom_fields[') === 0) {
					$(this).attr('name', name.replace(/wcipc_custom_fields\[\d+\]/, 'wcipc_custom_fields[' + idx + ']'));
				}
			});
			if (updatePriorities) {
				$(this).find('.wcipc-cf-priority-input').val(120 + (idx * 10));
			}
		});
	}

	function initSortableTables() {
		if (!$.fn.sortable) return;

		$('.wcipc-sortable-tbody').each(function () {
			var $tbody = $(this);
			var sortType = $tbody.data('sort-type');

			$tbody.sortable({
				handle: '.wcipc-drag-handle',
				axis: 'y',
				cursor: 'grabbing',
				opacity: 0.92,
				placeholder: 'wcipc-sort-placeholder',
				forcePlaceholderSize: true,
				tolerance: 'pointer',
				helper: function (e, ui) {
					ui.children().each(function () {
						$(this).width($(this).width());
					});
					return ui;
				},
				start: function (e, ui) {
					ui.placeholder.height(ui.item.outerHeight());
				},
				update: function () {
					if (sortType === 'products') {
						reindexProductRows();
					} else if (sortType === 'upsells') {
						reindexUpsellRows();
					} else if (sortType === 'billing') {
						recalculateBillingPriorities();
					} else if (sortType === 'custom_fields') {
						reindexCustomFieldRows(true);
					} else if (sortType === 'sp_billing') {
						recalculateSpBillingPriorities();
						updateSpPreview();
					} else if (sortType === 'sp_custom_fields') {
						reindexSpCustomFieldRows(true);
						updateSpPreview();
					} else if (sortType === 'sp_rule_fields') {
						reindexSpRuleFieldRows($tbody.closest('.wcipc-sp-rule-card'), true);
						updateSpPreview();
					}
					markDirty();
					showToast(i18n.reorderedToast || 'Order updated — remember to save changes.');
				}
			});
		});
	}

	// Visual toggle for Vertical / Horizontal Product Options Layout Picker
	$(document).on('change', '.wcipc-layout-opt input[type="radio"]', function () {
		$(this).closest('.wcipc-layout-picker').find('.wcipc-layout-opt').removeClass('is-active');
		$(this).closest('.wcipc-layout-opt').addClass('is-active');
	});

	// 11. Live Place Order Button & COD Note Preview
	function updateButtonPreview() {
		var $preview = $('#wcipc-btn-live-preview');
		if (!$preview.length) return;

		var text = $('#wcipc_btn_text').val().trim() || (i18n.defaultPlaceOrder || 'Place order');
		var size = $('#wcipc_btn_size').val();
		var full = $('#wcipc_btn_full_width').is(':checked');
		var align = $('input[name="wcipc_btn_align"]:checked').val() || 'center';
		var bg = $('#wcipc_btn_bg_color').val() || '#16a34a';
		var color = $('#wcipc_btn_text_color').val() || '#ffffff';
		var radius = parseInt($('#wcipc_btn_radius').val(), 10);
		if (isNaN(radius)) radius = 10;

		$('#wcipc_btn_align_field').toggle(!full);
		$('#wcipc-btn-preview-wrap').css('text-align', full ? 'center' : align);

		var sizeMap = {
			small:  { pad: '10px 18px', font: '14px' },
			medium: { pad: '13px 24px', font: '16px' },
			large:  { pad: '15px 28px', font: '17px' },
			xlarge: { pad: '18px 34px', font: '19px' }
		};
		var cfg = sizeMap[size] || sizeMap.large;

		$preview
			.text(text)
			.css({
				backgroundColor: bg,
				color: color,
				padding: cfg.pad,
				fontSize: cfg.font,
				borderRadius: radius + 'px',
				width: full ? '100%' : 'auto',
				display: full ? 'block' : 'inline-block'
			});
	}

	function updateCodPreview() {
		var $preview = $('#wcipc-cod-live-preview');
		if (!$preview.length) return;
		var show = $('#wcipc_show_cod_before_submit').is(':checked');
		var txt = $('#wcipc_cod_before_submit_text').val().trim();
		if (show && txt) {
			$preview.text(txt).show();
		} else {
			$preview.hide();
		}
	}

	$(document).on('change', '.wcipc-btn-align-opt input[type="radio"]', function () {
		$(this).closest('.wcipc-align-picker').find('.wcipc-btn-align-opt').removeClass('is-active');
		$(this).closest('.wcipc-btn-align-opt').addClass('is-active');
		updateButtonPreview();
	});
	$(document).on('input change', '#wcipc_btn_text, #wcipc_btn_size, #wcipc_btn_full_width, #wcipc_btn_radius, input[name="wcipc_btn_align"]', updateButtonPreview);
	$(document).on('input change', '#wcipc_show_cod_before_submit, #wcipc_cod_before_submit_text', updateCodPreview);


	// Quick Product Image Size Preset Chips (Regular & Upsell)
	$(document).on('click', '.wcipc-size-chip', function () {
		var $btn = $(this);
		var size = parseInt($btn.data('size'), 10) || 56;
		var $group = $btn.closest('.wcipc-size-presets');
		var targetSel = $group.data('target');
		if (targetSel) {
			$(targetSel).val(size).trigger('change');
		}
		$group.find('.wcipc-size-chip').removeClass('is-active');
		$btn.addClass('is-active');
	});

	$(document).on('input change', '.wcipc-size-input', function () {
		var val = parseInt($(this).val(), 10);
		var $control = $(this).closest('.wcipc-size-control');
		$control.find('.wcipc-size-chip').each(function () {
			$(this).toggleClass('is-active', parseInt($(this).data('size'), 10) === val);
		});
	});


	// 12. Professional Import Funnel Modal (.json) with Drag-and-Drop & Instant Pre-Import Preview
	function closeImportModal() {
		$('#wcipc-import-modal-backdrop').removeClass('is-open').attr('aria-hidden', 'true');
	}

	function resetImportModal() {
		var $form = $('#wcipc-import-form');
		if ($form.length) $form[0].reset();
		$('#wcipc-import-dropzone').removeClass('is-ready is-dragover');
		$('#wcipc-dropzone-text').text('Click to choose or drag & drop .json file');
		$('#wcipc-dropzone-sub').text('Supports FunnelCrafts funnel exports up to 20 MB');
		$('#wcipc-import-preview').hide().empty();
		$('#wcipc-import-error-inline').hide().empty();
		$('#wcipc-import-progress').hide();
		$('#wcipc-import-cancel, #wcipc-import-close-x').prop('disabled', false);
		$('#wcipc-import-submit').prop('disabled', true);
		$('#wcipc-toggle-import-name').attr('aria-expanded', 'false');
		$('#wcipc-import-name-wrap').hide();
	}

	$(document).on('click', '#wcipc-toggle-import-name', function () {
		var $btn = $(this);
		var expanded = $btn.attr('aria-expanded') === 'true';
		$btn.attr('aria-expanded', expanded ? 'false' : 'true');
		$('#wcipc-import-name-wrap').slideToggle(150, function () {
			if (!expanded) {
				$('#wcipc_import_name').trigger('focus');
			}
		});
	});

	function inspectImportFile(file) {
		var $err = $('#wcipc-import-error-inline');
		var $prev = $('#wcipc-import-preview');
		var $submit = $('#wcipc-import-submit');
		var $zone = $('#wcipc-import-dropzone');

		$err.hide().empty();
		$prev.hide().empty();
		$submit.prop('disabled', true);
		$zone.removeClass('is-ready');

		if (!file) return;

		if (!/\.json$/i.test(file.name)) {
			$err.text(i18n.invalidJsonFile || 'Please select a valid FunnelCrafts .json funnel file.').show();
			return;
		}

		var reader = new FileReader();
		reader.onload = function (ev) {
			try {
				var parsed = JSON.parse(String(ev.target.result || ''));
				var validSchemas = ['funnelcrafts-funnel-v1', 'FunnelCrafts-funnel-v1', 'wocompilot-funnel-v1', 'WocomPilot-funnel-v1', 'woomaster-funnel-v1', 'funnelcraft-funnel-v1', 'instakarta-funnel-v1'];
				if (!parsed || validSchemas.indexOf(parsed.schema) === -1 || !parsed.offer) {
					$err.text(i18n.invalidJsonFile || 'Please select a valid FunnelCrafts .json funnel file.').show();
					return;
				}

				var offerName = parsed.offer.name || 'Imported Funnel';
				var prodCount = Array.isArray(parsed.products) ? parsed.products.length : 0;
				var sliderCount = Array.isArray(parsed.sliders) ? parsed.sliders.length : 0;
				var totalSlides = 0;
				if (sliderCount > 0) {
					parsed.sliders.forEach(function (sl) {
						if (sl && Array.isArray(sl.slides)) totalSlides += sl.slides.length;
					});
				}
				var upsellCount = (parsed.offer.upsell_enabled && Array.isArray(parsed.offer.upsell_items)) ? parsed.offer.upsell_items.length : 0;
				var hasLanding = !!(parsed.landing_page && parsed.landing_page.post_title);
				var hasTy = !!(parsed.thankyou_page && parsed.thankyou_page.post_title);
				var elSections = (parsed.landing_page && Array.isArray(parsed.landing_page.elementor_data)) ? parsed.landing_page.elementor_data.length : 0;
				var elTag = (parsed.landing_page && (parsed.landing_page.elementor_edit_mode === 'builder' || elSections > 0))
					? (elSections > 0 ? ' (Elementor · ' + elSections + ' sections)' : ' (Elementor)')
					: '';
				var tyElTag = (parsed.thankyou_page && (parsed.thankyou_page.elementor_edit_mode === 'builder' || (Array.isArray(parsed.thankyou_page.elementor_data) && parsed.thankyou_page.elementor_data.length > 0)))
					? ' (Elementor)'
					: '';

				$zone.addClass('is-ready');
				$('#wcipc-dropzone-text').text(file.name);
				$('#wcipc-dropzone-sub').text((file.size / 1024).toFixed(1) + ' KB · Valid FunnelCrafts Funnel');

				var pillsHtml =
					'<span class="wcipc-import-preview-pill">' + escapeHtml(i18n.productsLabel || 'Products') + ': ' + prodCount + '</span>' +
					(sliderCount > 0 ? '<span class="wcipc-import-preview-pill">' + escapeHtml(i18n.slidersLabel || 'Sliders') + ': ' + sliderCount + (totalSlides > 0 ? ' (' + totalSlides + ' ' + escapeHtml(i18n.slidesLabel || 'slides') + ')' : '') + '</span>' : '') +
					(upsellCount > 0 ? '<span class="wcipc-import-preview-pill">' + escapeHtml(i18n.upsellsLabel || 'Upsells') + ': ' + upsellCount + '</span>' : '') +
					'<span class="wcipc-import-preview-pill">' + escapeHtml(i18n.landingPageLabel || 'Landing Page') + ': ' + escapeHtml(hasLanding ? (i18n.includedLabel || 'Included') + elTag : (i18n.autoCreateLabel || 'Auto-create')) + '</span>' +
					'<span class="wcipc-import-preview-pill">' + escapeHtml(i18n.thankyouPageLabel || 'Thank You Page') + ': ' + escapeHtml(hasTy ? (i18n.includedLabel || 'Included') + tyElTag : (i18n.builtInLabel || 'Built-in')) + '</span>';

				$prev
					.html('<div class="wcipc-import-preview-title">' + escapeHtml(offerName) + '</div><div class="wcipc-import-preview-pills">' + pillsHtml + '</div>')
					.show();

				$submit.prop('disabled', false);
			} catch (e) {
				$err.text(i18n.invalidJsonFile || 'Please select a valid FunnelCrafts .json funnel file.').show();
			}
		};
		reader.readAsText(file);
	}

	$(document).on('click', '#wcipc-open-import-modal, .wcipc-open-import-trigger', function () {
		resetImportModal();
		$('#wcipc-import-modal-backdrop').addClass('is-open').attr('aria-hidden', 'false');
	});

	$(document).on('click', '#wcipc-import-cancel, #wcipc-import-close-x', closeImportModal);
	$(document).on('click', '#wcipc-import-modal-backdrop', function (e) {
		if ($(e.target).is('#wcipc-import-modal-backdrop')) {
			closeImportModal();
		}
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('#wcipc-import-modal-backdrop').hasClass('is-open')) {
			closeImportModal();
		}
	});

	$(document).on('change', '#wcipc_import_file', function () {
		var files = this.files;
		inspectImportFile(files && files[0] ? files[0] : null);
	});

	$(document).on('dragover dragenter', '#wcipc-import-dropzone', function (e) {
		e.preventDefault();
		$(this).addClass('is-dragover');
	});
	$(document).on('dragleave drop', '#wcipc-import-dropzone', function (e) {
		e.preventDefault();
		$(this).removeClass('is-dragover');
		if (e.type === 'drop' && e.originalEvent && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files.length) {
			var fileInput = document.getElementById('wcipc_import_file');
			if (fileInput) {
				fileInput.files = e.originalEvent.dataTransfer.files;
				inspectImportFile(fileInput.files[0]);
			}
		}
	});

	function setImportProgress(pct, label) {
		var p = Math.max(0, Math.min(100, Math.round(pct)));
		$('#wcipc-import-progress').show();
		$('#wcipc-import-progress-pct').text(p + '%');
		$('#wcipc-import-progress-fill').css('width', p + '%');
		if (label) {
			$('#wcipc-import-progress-label').text(label);
		}
	}

	function failChunkedImport(msg) {
		$('#wcipc-import-progress').hide();
		$('#wcipc-import-error-inline').text(msg || 'Import failed. Please try again.').show();
		$('#wcipc-import-submit').prop('disabled', false).find('span').text('Import Complete Funnel');
		$('#wcipc-import-cancel, #wcipc-import-close-x').prop('disabled', false);
	}

	$(document).on('submit', '#wcipc-import-form', function (e) {
		var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
		if (!ajaxUrl || typeof window.FormData === 'undefined') {
			$('#wcipc-import-submit').prop('disabled', true).find('span').text(i18n.importingLabel || 'Importing Funnel & Media…');
			return;
		}

		e.preventDefault();

		var formEl = this;
		var nonce = $(formEl).find('input[name="_wpnonce"]').val() || '';
		var $btn = $('#wcipc-import-submit');

		$('#wcipc-import-error-inline').hide().empty();
		$btn.prop('disabled', true).find('span').text(i18n.importingLabel || 'Importing Funnel & Media…');
		$('#wcipc-import-cancel, #wcipc-import-close-x').prop('disabled', true);
		setImportProgress(5, 'Step 1/4: Uploading & validating funnel JSON…');

		var fd = new FormData(formEl);
		fd.set('action', 'wcipc_import_init');

		function runFinalize(jobId) {
			setImportProgress(90, 'Step 4/4: Building sliders, Elementor pages & linking funnel…');
			$.ajax({
				url: ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: { action: 'wcipc_import_finalize', _wpnonce: nonce, job_id: jobId },
				success: function (res) {
					if (!res || !res.success || !res.data) {
						failChunkedImport((res && res.data && res.data.message) ? res.data.message : 'Failed to finalize funnel import.');
						return;
					}
					setImportProgress(100, 'Import complete! Redirecting…');
					window.location.href = res.data.redirect_url;
				},
				error: function (xhr) {
					var errMsg = 'Server error during funnel finalization (HTTP ' + (xhr.status || '0') + ').';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errMsg = xhr.responseJSON.data.message;
					}
					failChunkedImport(errMsg);
				}
			});
		}

		function runProductsBatch(jobId, totalProducts) {
			if (!totalProducts || totalProducts <= 0) {
				runFinalize(jobId);
				return;
			}
			$.ajax({
				url: ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: { action: 'wcipc_import_products_batch', _wpnonce: nonce, job_id: jobId },
				success: function (res) {
					if (!res || !res.success || !res.data) {
						failChunkedImport((res && res.data && res.data.message) ? res.data.message : 'Failed to import products.');
						return;
					}
					var doneCount = res.data.processed || 0;
					var tot = res.data.total || totalProducts;
					var pct = 65 + Math.round((doneCount / Math.max(1, tot)) * 22);
					setImportProgress(pct, 'Step 3/4: Importing products (' + doneCount + ' / ' + tot + ')…');
					if (res.data.done) {
						runFinalize(jobId);
					} else {
						runProductsBatch(jobId, tot);
					}
				},
				error: function (xhr) {
					var errMsg = 'Server error while importing products (HTTP ' + (xhr.status || '0') + ').';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errMsg = xhr.responseJSON.data.message;
					}
					failChunkedImport(errMsg);
				}
			});
		}

		function runMediaBatch(jobId, totalImages, totalProducts) {
			if (!totalImages || totalImages <= 0) {
				setImportProgress(65, 'Step 3/4: Importing products…');
				runProductsBatch(jobId, totalProducts);
				return;
			}
			$.ajax({
				url: ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: { action: 'wcipc_import_media_batch', _wpnonce: nonce, job_id: jobId },
				success: function (res) {
					if (!res || !res.success || !res.data) {
						failChunkedImport((res && res.data && res.data.message) ? res.data.message : 'Failed to sync media images.');
						return;
					}
					var doneCount = res.data.processed || 0;
					var tot = res.data.total || totalImages;
					var pct = 12 + Math.round((doneCount / Math.max(1, tot)) * 52);
					setImportProgress(pct, 'Step 2/4: Syncing images (' + doneCount + ' / ' + tot + ')…');
					if (res.data.done) {
						runProductsBatch(jobId, totalProducts);
					} else {
						runMediaBatch(jobId, tot, totalProducts);
					}
				},
				error: function (xhr) {
					var errMsg = 'Server error while syncing images (HTTP ' + (xhr.status || '0') + ').';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errMsg = xhr.responseJSON.data.message;
					}
					failChunkedImport(errMsg);
				}
			});
		}

		$.ajax({
			url: ajaxUrl,
			type: 'POST',
			data: fd,
			processData: false,
			contentType: false,
			dataType: 'json',
			success: function (res) {
				if (!res || !res.success || !res.data || !res.data.job_id) {
					failChunkedImport((res && res.data && res.data.message) ? res.data.message : 'Could not stage funnel JSON for import.');
					return;
				}
				var d = res.data;
				if (d.total_images > 0) {
					setImportProgress(12, 'Step 2/4: Syncing images (0 / ' + d.total_images + ')…');
					runMediaBatch(d.job_id, d.total_images, d.total_products);
				} else {
					setImportProgress(65, 'Step 3/4: Importing products…');
					runProductsBatch(d.job_id, d.total_products);
				}
			},
			error: function (xhr) {
				var errMsg = 'Upload error (HTTP ' + (xhr.status || '0') + '). Check your server upload_max_filesize or try again.';
				if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					errMsg = xhr.responseJSON.data.message;
				}
				failChunkedImport(errMsg);
			}
		});
	});


	// 13. Product Page Direct Checkout: Sortable Fields, Product-Specific Field Rules Engine, Thank You Buttons & Live Preview
	function recalculateSpBillingPriorities() {
		$('#wcipc-sp-billing-table tbody tr.wcipc-sp-billing-row').each(function (idx) {
			$(this).find('.wcipc-sp-b-prio').val((idx + 1) * 10);
		});
	}

	function reindexSpRuleFieldRows($card, updatePriorities) {
		if (!$card || !$card.length) return;
		var ruleIdx = $card.attr('data-rule-idx');
		$card.find('tbody tr.wcipc-sp-cf-row').each(function (idx) {
			$(this).find('input, select, textarea').each(function () {
				var name = $(this).attr('name');
				if (name && name.indexOf('wcipc_sp_product_rules[') === 0) {
					$(this).attr(
						'name',
						name.replace(/wcipc_sp_product_rules\[\d+\]\[fields\]\[\d+\]/, 'wcipc_sp_product_rules[' + ruleIdx + '][fields][' + idx + ']')
					);
				}
			});
			if (updatePriorities) {
				$(this).find('.wcipc-sp-cf-prio').val(120 + (idx * 10));
			}
		});
	}

	var spRuleFieldPresets = {
		size:       { label: 'সাইজ (Size)', type: 'select', options: 'S, M, L, XL, XXL', defVal: 'L', required: true, width: 'half', crmKey: 'size' },
		color:      { label: 'কালার (Color)', type: 'select', options: 'ব্ল্যাক, স্কিন, ব্রাউন', defVal: 'ব্ল্যাক', required: true, width: 'half', crmKey: 'color' },
		color_note: { label: 'কালার নোট (Color Note)', type: 'text', options: '', defVal: '', required: false, width: 'full', crmKey: 'color_note' },
		blank:      { label: '', type: 'select', options: '', defVal: '', required: false, width: 'full', crmKey: 'auto' }
	};

	function buildSpRuleFieldRowHtml(ruleIdx, fieldIdx, preset) {
		preset = preset || {};
		var prio = preset.priority || (120 + (fieldIdx * 10));
		var fType = preset.type || 'select';
		var fWidth = preset.width || 'full';
		var isReq = preset.required ? ' checked="checked"' : '';
		var prefix = 'wcipc_sp_product_rules[' + ruleIdx + '][fields][' + fieldIdx + ']';

		return (
			'<tr class="wcipc-sp-cf-row">' +
				'<td style="text-align:center;"><span class="wcipc-drag-handle" title="' + escapeHtml(i18n.dragToReorder || 'Drag to reorder') + '"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="5" r="1.8"/><circle cx="15" cy="5" r="1.8"/><circle cx="9" cy="12" r="1.8"/><circle cx="15" cy="12" r="1.8"/><circle cx="9" cy="19" r="1.8"/><circle cx="15" cy="19" r="1.8"/></svg></span></td>' +
				'<td>' +
					'<input type="hidden" name="' + prefix + '[key]" value="">' +
					'<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-label" name="' + prefix + '[label]" value="' + escapeHtml(preset.label || '') + '" placeholder="e.g. সাইজ / Size">' +
				'</td>' +
				'<td>' +
					'<select class="wcipc-select wcipc-sp-live-input wcipc-sp-cf-type" name="' + prefix + '[type]">' +
						'<option value="select"' + (fType === 'select' ? ' selected' : '') + '>' + escapeHtml(i18n.typeSelect || 'Select Dropdown') + '</option>' +
						'<option value="wcipc_radio_icon"' + (fType === 'wcipc_radio_icon' ? ' selected' : '') + '>' + escapeHtml(i18n.typeRadioIcon || 'Radio (with Icons)') + '</option>' +
						'<option value="radio"' + (fType === 'radio' ? ' selected' : '') + '>' + escapeHtml(i18n.typeRadio || 'Standard Radio') + '</option>' +
						'<option value="text"' + (fType === 'text' ? ' selected' : '') + '>' + escapeHtml(i18n.typeText || 'Text Input') + '</option>' +
						'<option value="textarea"' + (fType === 'textarea' ? ' selected' : '') + '>' + escapeHtml(i18n.typeTextarea || 'Textarea') + '</option>' +
					'</select>' +
				'</td>' +
				'<td>' +
					'<textarea rows="2" class="wcipc-textarea wcipc-sp-live-input wcipc-sp-cf-options" name="' + prefix + '[options]" placeholder="e.g. 32, 34, 36, 38, 40">' + escapeHtml(preset.options || '') + '</textarea>' +
					'<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-default" style="margin-top:6px;" name="' + prefix + '[default]" value="' + escapeHtml(preset.defVal || '') + '" placeholder="' + escapeHtml(i18n.defaultValueOpt || 'Default Value (optional, e.g. 36)') + '">' +
					buildCrmKeySelectHtml(prefix + '[crm_key]', preset.crmKey || 'auto') +
				'</td>' +
				'<td style="text-align:center;">' +
					'<label class="wcipc-switch"><input type="checkbox" class="wcipc-sp-live-input wcipc-sp-cf-req" name="' + prefix + '[required]" value="1"' + isReq + '><span class="wcipc-switch-slider"></span></label>' +
				'</td>' +
				'<td>' +
					'<select class="wcipc-select wcipc-sp-live-input wcipc-sp-cf-width" name="' + prefix + '[width]">' +
						'<option value="full"' + (fWidth === 'full' ? ' selected' : '') + '>' + escapeHtml(i18n.fullWidth || 'Full Width') + '</option>' +
						'<option value="half"' + (fWidth === 'half' ? ' selected' : '') + '>' + escapeHtml(i18n.halfWidth || 'Half Width') + '</option>' +
					'</select>' +
				'</td>' +
				'<td>' +
					'<input type="number" class="wcipc-input wcipc-sp-live-input wcipc-sp-cf-prio" style="width:68px;" name="' + prefix + '[priority]" value="' + prio + '">' +
				'</td>' +
				'<td>' +
					'<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-cf-row">' + escapeHtml(i18n.remove || 'Remove') + '</button>' +
				'</td>' +
			'</tr>'
		);
	}

	function computeSpRuleDisplayInfo($card) {
		var scope = $card.find('.wcipc-sp-rule-scope').val() || 'specific_products';
		if (scope === 'all') {
			return { title: 'All Products (Global Override)', hasTarget: true, badge: 'Global', badgeCls: 'wcipc-pill--amber' };
		}
		if (scope === 'categories') {
			var catNames = [];
			$card.find('.wcipc-sp-rule-cats option:selected').each(function () {
				var txt = $(this).text().replace(/\s*\(\d+\)\s*$/, '').trim();
				if (txt) catNames.push(txt);
			});
			if (!catNames.length) {
				return { title: 'Select Product Categories First', hasTarget: false, badge: 'No category selected', badgeCls: 'wcipc-pill--amber' };
			}
			var catTitle = catNames.length === 1 ? catNames[0] : (catNames[0] + ' (+' + (catNames.length - 1) + (catNames.length - 1 === 1 ? ' category)' : ' categories)'));
			return { title: catTitle, hasTarget: true, badge: '', badgeCls: '' };
		}

		var prodNames = [];
		$card.find('.wcipc-sp-rule-products option:selected').each(function () {
			var t = $(this).text().trim();
			if (t) prodNames.push(t);
		});
		if (!prodNames.length) {
			return { title: 'Search & Select Product(s) First', hasTarget: false, badge: 'No product selected', badgeCls: 'wcipc-pill--amber' };
		}
		var prodTitle = prodNames.length === 1 ? prodNames[0] : (prodNames[0] + ' (+' + (prodNames.length - 1) + ' more)');
		return { title: prodTitle, hasTarget: true, badge: '', badgeCls: '' };
	}

	function syncSpRuleHeaderSummary($card) {
		if (!$card || !$card.length) return;
		var info = computeSpRuleDisplayInfo($card);
		var $title = $card.find('.wcipc-sp-rule-display-title');
		$title.text(info.title).toggleClass('is-placeholder', !info.hasTarget);

		var $pill = $card.find('.wcipc-sp-rule-status-pill');
		if (info.badge) {
			$pill.text(info.badge).attr('class', 'wcipc-pill wcipc-sp-rule-status-pill ' + (info.badgeCls || '')).show();
		} else {
			$pill.hide();
		}

		var fCount = $card.find('tbody tr.wcipc-sp-cf-row').length;
		$card.find('.wcipc-sp-rule-field-count')
			.text(fCount + (fCount === 1 ? ' field' : ' fields'))
			.toggleClass('is-has-code', fCount > 0);

		$card.find('.wcipc-sp-search-first-notice').toggle(!info.hasTarget);
	}

	function buildSpRuleCardHtml(ruleIdx) {
		var catOptions = $('#wcipc-sp-cat-options-tpl').html() || '';
		var ruleId = 'rule_' + (ruleIdx + 1) + '_' + Date.now();
		var prefix = 'wcipc_sp_product_rules[' + ruleIdx + ']';
		var bodyId = 'wcipc_sp_rule_body_' + ruleIdx;
		var defaultSizeRow = buildSpRuleFieldRowHtml(ruleIdx, 0, spRuleFieldPresets.size);

		return (
			'<div class="wcipc-sp-rule-card wcipc-collapsible-card" data-rule-idx="' + ruleIdx + '">' +
				'<input type="hidden" class="wcipc-sp-rule-id" name="' + prefix + '[id]" value="' + escapeHtml(ruleId) + '">' +
				'<div class="wcipc-sp-rule-head wcipc-collapsible-head">' +
					'<div class="wcipc-sp-rule-title-wrap">' +
						'<label class="wcipc-switch" title="Enable Rule">' +
							'<input type="checkbox" class="wcipc-sp-live-input wcipc-sp-rule-enabled" name="' + prefix + '[enabled]" value="1" checked="checked">' +
							'<span class="wcipc-switch-slider"></span>' +
						'</label>' +
						'<span class="wcipc-sp-rule-display-title is-placeholder">Search &amp; Select Product(s) First</span>' +
						'<span class="wcipc-pill wcipc-sp-rule-status-pill wcipc-pill--amber">No product selected</span>' +
					'</div>' +
					'<div class="wcipc-collapsible-head-meta">' +
						'<span class="wcipc-collapsible-status wcipc-sp-rule-field-count is-has-code">1 field</span>' +
						'<button type="button" class="wcipc-collapsible-toggle" aria-expanded="true" aria-controls="' + bodyId + '">' +
							'<span class="wcipc-collapsible-toggle-text">Collapse</span>' +
							'<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>' +
						'</button>' +
					'</div>' +
				'</div>' +
				'<div id="' + bodyId + '" class="wcipc-sp-rule-body wcipc-collapsible-body">' +
					'<div class="wcipc-sp-search-first-notice">' +
						'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
						'<span>Step 1: Search for a target product (by Name, SKU, or ID) or paste Product ID(s) first before adding fields below.</span>' +
					'</div>' +
					'<div class="wcipc-sp-rule-target-bar">' +
						'<div class="wcipc-sp-rule-scope-col">' +
							'<label>Apply Fields To</label>' +
							'<select class="wcipc-select wcipc-sp-rule-scope" name="' + prefix + '[scope]">' +
								'<option value="specific_products" selected="selected">Specific Product(s) (Recommended)</option>' +
								'<option value="categories">Specific Product Categories</option>' +
								'<option value="all">All Products (Global Override)</option>' +
							'</select>' +
							'<div style="margin-top:10px;">' +
								'<label>Optional Note / Group Name</label>' +
								'<input type="text" class="wcipc-input wcipc-sp-live-input wcipc-sp-rule-label" name="' + prefix + '[label]" value="" placeholder="e.g. Summer Drop / Trouser">' +
							'</div>' +
						'</div>' +
						'<div class="wcipc-sp-rule-target-panel" data-scope-panel="specific_products">' +
							'<label>Search Target Product(s) First (Name, SKU, or Product ID)</label>' +
							'<select class="wc-product-search wcipc-sp-rule-products" multiple="multiple" style="width:100%;" name="' + prefix + '[product_ids][]" data-placeholder="Search for a product first by name, SKU, or ID…" data-action="woocommerce_json_search_products"></select>' +
							'<div class="wcipc-sp-id-quick-row">' +
								'<input type="text" class="wcipc-input wcipc-sp-id-quick-input" placeholder="Or quickly paste Product IDs (e.g. 101, 205, 310)">' +
								'<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-id-quick-add">Add IDs</button>' +
							'</div>' +
						'</div>' +
						'<div class="wcipc-sp-rule-target-panel" data-scope-panel="categories" style="display:none;">' +
							'<label>Select Product Categories First</label>' +
							'<select class="wc-enhanced-select wcipc-sp-rule-cats" multiple="multiple" style="width:100%;" name="' + prefix + '[category_ids][]" data-placeholder="Select categories…">' + catOptions + '</select>' +
						'</div>' +
						'<div class="wcipc-sp-rule-target-panel" data-scope-panel="all" style="display:none;">' +
							'<p class="wcipc-help" style="margin:6px 0 0;color:#b45309;">This rule applies to ALL WooCommerce products. Switch to Specific Product(s) or Categories to target specific items.</p>' +
						'</div>' +
					'</div>' +
					'<div class="wcipc-sp-rule-fields-toolbar">' +
						'<strong>Step 2: Configure Size, Color &amp; Custom Fields</strong>' +
						'<div class="wcipc-sp-rule-head-actions">' +
							'<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="size">+ Size</button>' +
							'<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="color">+ Color</button>' +
							'<button type="button" class="wcipc-btn wcipc-btn--secondary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="color_note">+ Color Note</button>' +
							'<button type="button" class="wcipc-btn wcipc-btn--primary wcipc-btn--sm wcipc-sp-rule-quick-add" data-preset="blank">+ Field</button>' +
							'<button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-rule">' + escapeHtml(i18n.remove || 'Remove Rule') + '</button>' +
						'</div>' +
					'</div>' +
					'<div class="wcipc-inner-table-box" style="margin-bottom:0;">' +
						'<table class="wcipc-table wcipc-table-sm wcipc-sp-rule-fields-table">' +
							'<thead><tr>' +
								'<th style="width:36px;text-align:center;"></th>' +
								'<th style="width:165px;">Label</th>' +
								'<th style="width:160px;">Field Type</th>' +
								'<th>Options / Default Value / CRM Key</th>' +
								'<th style="width:76px;text-align:center;">Required</th>' +
								'<th style="width:116px;">Width</th>' +
								'<th style="width:74px;">Order</th>' +
								'<th style="width:84px;">Action</th>' +
							'</tr></thead>' +
							'<tbody class="wcipc-sortable-tbody" data-sort-type="sp_rule_fields">' + defaultSizeRow + '</tbody>' +
						'</table>' +
					'</div>' +
				'</div>' +
			'</div>'
		);
	}

	$('#wcipc-sp-add-rule-btn').on('click', function () {
		var $parentCard = $('#wcipc-sp-product-rules');
		if ($parentCard.hasClass('is-collapsed')) {
			toggleCollapsibleScriptCard($parentCard, true);
		}
		var $container = $('#wcipc-sp-rules-container');
		if (!$container.length) return;
		var ruleIdx = parseInt($container.attr('data-next-rule-idx') || '0', 10);
		$container.attr('data-next-rule-idx', ruleIdx + 1);
		$container.find('.wcipc-sp-rules-empty').remove();
		var $newRule = $(buildSpRuleCardHtml(ruleIdx));
		$container.append($newRule);
		$(document.body).trigger('wc-enhanced-select-init');
		initSortableTables();
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
		showToast('Search for a product first, then customize its Size & Color fields.');
		setTimeout(function () {
			var $searchField = $newRule.find('.select2-search__field').first();
			if ($searchField.length) {
				$searchField.trigger('focus');
			}
		}, 120);
	});

	$(document).on('click', '.wcipc-sp-rule-quick-add', function () {
		var $card = $(this).closest('.wcipc-sp-rule-card');
		var ruleIdx = $card.attr('data-rule-idx');
		var presetKey = $(this).data('preset') || 'blank';
		var preset = spRuleFieldPresets[presetKey] || spRuleFieldPresets.blank;
		var $tbody = $card.find('.wcipc-sp-rule-fields-table tbody');
		var nextFieldIdx = $tbody.find('tr.wcipc-sp-cf-row').length;
		$tbody.append(buildSpRuleFieldRowHtml(ruleIdx, nextFieldIdx, preset));
		reindexSpRuleFieldRows($card, false);
		syncSpRuleHeaderSummary($card);
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	$(document).on('click', '.wcipc-sp-remove-rule', function () {
		var $card = $(this).closest('.wcipc-sp-rule-card');
		var $container = $('#wcipc-sp-rules-container');
		$card.remove();
		if (!$container.find('.wcipc-sp-rule-card').length) {
			$container.html('<div class="wcipc-sp-rules-empty"><p>No product-specific Size, Color, or Custom Selection rules added yet. Click "+ Add Product Field Rule" above to attach custom fields to specific product IDs or categories.</p></div>');
		}
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	$(document).on('change', '.wcipc-sp-rule-products, .wcipc-sp-rule-cats', function () {
		var $card = $(this).closest('.wcipc-sp-rule-card');
		syncSpRuleHeaderSummary($card);
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	$(document).on('change', '.wcipc-sp-rule-scope', function () {
		var $card = $(this).closest('.wcipc-sp-rule-card');
		var val = $(this).val();
		$card.find('[data-scope-panel]').hide();
		$card.find('[data-scope-panel="' + val + '"]').show();
		$(document.body).trigger('wc-enhanced-select-init');
		syncSpRuleHeaderSummary($card);
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	function resolveQuickProductIds($card) {
		var $input = $card.find('.wcipc-sp-id-quick-input');
		var $btn = $card.find('.wcipc-sp-id-quick-add');
		var $select = $card.find('.wcipc-sp-rule-products');
		var rawIds = ($input.val() || '').trim();
		if (!rawIds || !i18n.ajaxUrl) return;

		$btn.prop('disabled', true);
		$.post(i18n.ajaxUrl, {
			action: 'wcipc_resolve_product_ids',
			nonce: i18n.prodResolveNonce || '',
			ids: rawIds
		}).done(function (res) {
			if (!res || !res.success || !res.data) {
				showToast('Could not verify product IDs.');
				return;
			}
			var found = res.data.products || [];
			var missing = res.data.missing || [];
			if (!found.length) {
				showToast('No matching products found for IDs: ' + rawIds);
				return;
			}
			for (var i = 0; i < found.length; i++) {
				var item = found[i];
				var idStr = String(item.id);
				var $existing = $select.find('option[value="' + idStr + '"]');
				if ($existing.length) {
					$existing.prop('selected', true);
				} else {
					var opt = new Option(item.label, idStr, true, true);
					$select.append(opt);
				}
			}
			$select.trigger('change');
			$input.val('');
			markDirty(document.getElementById('wcipc-sp-settings-form'));
			var msg = 'Added ' + found.length + ' product(s).';
			if (missing.length) {
				msg += ' Not found IDs: ' + missing.join(', ');
			}
			showToast(msg);
		}).fail(function () {
			showToast('Network error while checking product IDs.');
		}).always(function () {
			$btn.prop('disabled', false);
		});
	}

	$(document).on('click', '.wcipc-sp-id-quick-add', function () {
		resolveQuickProductIds($(this).closest('.wcipc-sp-rule-card'));
	});

	$(document).on('keydown', '.wcipc-sp-id-quick-input', function (e) {
		if (e.key === 'Enter') {
			e.preventDefault();
			resolveQuickProductIds($(this).closest('.wcipc-sp-rule-card'));
		}
	});

	$(document).on('click', '.wcipc-sp-remove-cf-row', function () {
		var $card = $(this).closest('.wcipc-sp-rule-card');
		$(this).closest('tr').remove();
		if ($card.length) {
			reindexSpRuleFieldRows($card, false);
			syncSpRuleHeaderSummary($card);
		}
		updateSpPreview();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	// Product Checkout Thank You Page toggle & dynamic action buttons
	$('#wcipc_sp_ty_enabled').on('change', function () {
		if ($(this).is(':checked')) {
			$('#wcipc-sp-ty-body').slideDown(160);
		} else {
			$('#wcipc-sp-ty-body').slideUp(160);
		}
	});

	var spTyBtnIndex = $('#wcipc-sp-ty-buttons-table tbody tr.wcipc-sp-ty-btn-row').length;

	$('#wcipc-sp-add-ty-btn').on('click', function () {
		var defaultColor = $('#wcipc_sp_accent_color').val() || '#ea580c';
		var html =
			'<tr class="wcipc-sp-ty-btn-row">' +
				'<td><input type="text" class="wcipc-input" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][label]" value="" placeholder="' + escapeHtml(i18n.btnLabelPh || 'e.g. Back to Shop') + '"></td>' +
				'<td><input type="text" class="wcipc-input" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][url]" value="" placeholder="https://…"></td>' +
				'<td><select class="wcipc-select" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][style]"><option value="solid">' + escapeHtml(i18n.solid || 'Solid') + '</option><option value="outline">' + escapeHtml(i18n.outline || 'Outline') + '</option></select></td>' +
				'<td><input type="color" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][bg_color]" value="' + escapeHtml(defaultColor) + '" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>' +
				'<td><input type="color" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][text_color]" value="#ffffff" style="width:100%;height:36px;padding:2px;border-radius:6px;border:1px solid #d1d5db;"></td>' +
				'<td style="text-align:center;"><label class="wcipc-switch"><input type="checkbox" name="wcipc_sp_ty_buttons[' + spTyBtnIndex + '][new_tab]" value="1"><span class="wcipc-switch-slider"></span></label></td>' +
				'<td><button type="button" class="wcipc-btn wcipc-btn--danger-ghost wcipc-btn--sm wcipc-sp-remove-ty-btn">' + escapeHtml(i18n.remove || 'Remove') + '</button></td>' +
			'</tr>';
		$('#wcipc-sp-ty-buttons-table tbody').append(html);
		spTyBtnIndex++;
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	$(document).on('click', '.wcipc-sp-remove-ty-btn', function () {
		$(this).closest('tr').remove();
		markDirty(document.getElementById('wcipc-sp-settings-form'));
	});

	function updateSpPreview() {
		if (!$('#wcipc-sp-settings-form').length) return;

		var heading = $('#wcipc_sp_form_heading').val().trim();
		$('#wcipc-sp-prev-heading').text(heading || 'Direct Order').toggle(heading !== '');

		// Gather active rules for live preview selector
		var $ruleCards = $('#wcipc-sp-rules-container .wcipc-sp-rule-card');
		var $ruleSelWrap = $('#wcipc-sp-prev-rule-wrap');
		var $ruleSel = $('#wcipc-sp-prev-rule-select');
		var selectedRuleVal = $ruleSel.val();

		if ($ruleCards.length && $ruleSel.length) {
			var optsHtml = '<option value="__none__">Preview: Product without extra fields</option>';
			var firstEnabledIdx = '';
			$ruleCards.each(function () {
				var $rc = $(this);
				if (!$rc.find('.wcipc-sp-rule-enabled').is(':checked')) return;
				var rIdx = String($rc.attr('data-rule-idx'));
				if (!firstEnabledIdx) firstEnabledIdx = rIdx;
				var rInfo = computeSpRuleDisplayInfo($rc);
				var fCnt = $rc.find('tbody tr.wcipc-sp-cf-row').length;
				optsHtml += '<option value="' + escapeHtml(rIdx) + '">Preview: ' + escapeHtml(rInfo.title) + ' (' + fCnt + ')</option>';
			});
			$ruleSel.html(optsHtml);
			if (selectedRuleVal && $ruleSel.find('option[value="' + selectedRuleVal + '"]').length) {
				$ruleSel.val(selectedRuleVal);
			} else if (firstEnabledIdx) {
				$ruleSel.val(firstEnabledIdx);
			} else {
				$ruleSel.val('__none__');
			}
			$ruleSelWrap.toggle(Boolean(firstEnabledIdx));
		} else if ($ruleSelWrap.length) {
			$ruleSelWrap.hide();
		}

		// Gather all billing + selected rule custom fields and sort by priority!
		var fields = [];

		$('#wcipc-sp-billing-table tbody tr.wcipc-sp-billing-row').each(function (idx) {
			var $tr = $(this);
			var $enabled = $tr.find('.wcipc-sp-b-enabled');
			if ($enabled.length && !$enabled.is(':checked')) {
				return;
			}
			fields.push({
				label: $tr.find('.wcipc-sp-b-label').val().trim() || $tr.data('field-key'),
				ph: $tr.find('.wcipc-sp-b-ph').val() || '',
				req: $tr.find('.wcipc-sp-b-req').is(':checked'),
				width: $tr.find('.wcipc-sp-b-width').val() || 'full',
				prio: parseInt($tr.find('.wcipc-sp-b-prio').val(), 10) || ((idx + 1) * 10),
				type: ($tr.data('field-key') === 'billing_country' || $tr.data('field-key') === 'billing_state') ? 'select' : 'text',
				options: ($tr.data('field-key') === 'billing_country') ? 'Bangladesh' : (($tr.data('field-key') === 'billing_state') ? 'Dhaka' : ''),
				defVal: ''
			});
		});

		var activeRuleIdx = $ruleSel.length ? $ruleSel.val() : '';
		var $previewRuleCard = (activeRuleIdx && activeRuleIdx !== '__none__')
			? $('#wcipc-sp-rules-container .wcipc-sp-rule-card[data-rule-idx="' + activeRuleIdx + '"]')
			: $();

		$previewRuleCard.find('tbody tr.wcipc-sp-cf-row').each(function (idx) {
			var $tr = $(this);
			var lbl = $tr.find('.wcipc-sp-cf-label').val().trim();
			if (!lbl) return;
			fields.push({
				label: lbl,
				ph: '',
				req: $tr.find('.wcipc-sp-cf-req').is(':checked'),
				width: $tr.find('.wcipc-sp-cf-width').val() || 'full',
				prio: parseInt($tr.find('.wcipc-sp-cf-prio').val(), 10) || (120 + (idx * 10)),
				type: $tr.find('.wcipc-sp-cf-type').val() || 'select',
				options: $tr.find('.wcipc-sp-cf-options').val() || '',
				defVal: $tr.find('.wcipc-sp-cf-default').val().trim()
			});
		});

		fields.sort(function (a, b) { return a.prio - b.prio; });

		var fieldsHtml = '';
		for (var i = 0; i < fields.length; i++) {
			var f = fields[i];
			var wClass = (f.width === 'half') ? 'is-half' : 'is-full';
			var reqMark = f.req ? ' <span style="color:#e11d48;">*</span>' : '';
			var controlHtml = '';

			if (f.type === 'select' || f.type === 'radio' || f.type === 'wcipc_radio_icon') {
				var rawOpts = f.options.replace(/\r\n/g, '\n');
				var parts = rawOpts.indexOf('\n') !== -1 ? rawOpts.split('\n') : rawOpts.split(',');
				var firstOpt = f.defVal || '';
				if (!firstOpt) {
					for (var j = 0; j < parts.length; j++) {
						var p = parts[j].trim();
						if (p) { firstOpt = p.replace('|', ' '); break; }
					}
				}
				controlHtml = '<select disabled><option>' + escapeHtml(firstOpt || 'Select an option…') + '</option></select>';
			} else {
				controlHtml = '<input type="text" readonly placeholder="' + escapeHtml(f.defVal || f.ph) + '">';
			}

			fieldsHtml += '<div class="wcipc-sp-prev-field ' + wClass + '"><label>' + escapeHtml(f.label) + reqMark + '</label>' + controlHtml + '</div>';
		}

		$('#wcipc-sp-prev-fields').html(fieldsHtml);

		$('#wcipc-sp-prev-lbl-ship').text($('#wcipc_sp_label_shipping').val().trim() || 'Delivery Charge');
		$('#wcipc-sp-prev-lbl-total').text($('#wcipc_sp_label_total').val().trim() || 'Total');

		var showCod = $('#wcipc_sp_show_cod').is(':checked');
		var codTxt = $('#wcipc_sp_cod_text').val().trim();
		if (showCod && codTxt) {
			$('#wcipc-sp-prev-cod').text(codTxt).show();
		} else {
			$('#wcipc-sp-prev-cod').hide();
		}

		var accent = $('#wcipc_sp_accent_color').val() || '#ea580c';
		$('#wcipc-sp-prev-ship-active').css('border-color', accent);

		var btnText = $('#wcipc_sp_btn_text').val().trim() || 'Direct Order';
		var btnSize = $('#wcipc_sp_btn_size').val();
		var btnFull = $('#wcipc_sp_btn_full_width').is(':checked');
		var btnBg = $('#wcipc_sp_btn_bg_color').val() || '#ea580c';
		var btnColor = $('#wcipc_sp_btn_text_color').val() || '#ffffff';
		var btnRadius = parseInt($('#wcipc_sp_btn_radius').val(), 10);
		if (isNaN(btnRadius)) btnRadius = 10;

		var sizeMap = {
			small:  { pad: '9px 16px', font: '13.5px' },
			medium: { pad: '11px 22px', font: '15px' },
			large:  { pad: '13px 26px', font: '16px' },
			xlarge: { pad: '16px 32px', font: '18px' }
		};
		var cfg = sizeMap[btnSize] || sizeMap.large;

		$('#wcipc-sp-prev-btn')
			.text(btnText)
			.css({
				backgroundColor: btnBg,
				color: btnColor,
				padding: cfg.pad,
				fontSize: cfg.font,
				borderRadius: btnRadius + 'px',
				width: btnFull ? '100%' : 'auto',
				display: btnFull ? 'block' : 'inline-block'
			});
	}

	if ($.fn.wpColorPicker && $('.wcipc-sp-color-field').length) {
		$('.wcipc-sp-color-field').wpColorPicker({
			change: function () { markDirty(document.getElementById('wcipc-sp-settings-form')); setTimeout(updateSpPreview, 40); },
			clear: function () { markDirty(document.getElementById('wcipc-sp-settings-form')); setTimeout(updateSpPreview, 40); }
		});
	}

	$(document).on('input change', '.wcipc-sp-live-input, #wcipc_sp_show_cod, #wcipc_sp_btn_full_width, #wcipc-sp-prev-rule-select', updateSpPreview);
	updateSpPreview();


	// 14. Catalog & Category Customizer Live Grid Preview (Desktop 2–6 / Mobile 1–3 Per Row + Live Hover)
	var catPreviewVp = 'desktop';

	function updateCatalogPreview() {
		if (!$('#wcipc-catalog-form').length) return;

		var isMobile = (catPreviewVp === 'mobile');
		var deskCols = parseInt($('#wcipc_cat_cols_desktop').val(), 10);
		if (isNaN(deskCols) || deskCols < 2 || deskCols > 6) deskCols = 4;
		var mobCols = parseInt($('#wcipc_cat_cols_mobile').val(), 10);
		if (isNaN(mobCols) || mobCols < 1 || mobCols > 3) mobCols = 2;

		var activeCols = isMobile ? mobCols : deskCols;

		// Sync grid pills toolbar & mobile phone frame
		$('#wcipc-cat-grid-bar-label').text(isMobile ? 'Mobile Per Row:' : 'Desktop Per Row:');
		$('#wcipc-cat-cols-pills-desktop').toggle(!isMobile);
		$('#wcipc-cat-cols-pills-mobile').toggle(isMobile);

		$('.wcipc-cat-col-pill').removeClass('is-active');
		$('.wcipc-cat-col-pill[data-device="desktop"][data-cols="' + deskCols + '"]').addClass('is-active');
		$('.wcipc-cat-col-pill[data-device="mobile"][data-cols="' + mobCols + '"]').addClass('is-active');

		$('#wcipc-cat-prev-stage').toggleClass('is-mobile-frame', isMobile);

		var $grid = $('#wcipc-cat-prev-grid');
		$grid
			.css('gridTemplateColumns', 'repeat(' + activeCols + ', minmax(0, 1fr))')
			.toggleClass('is-dense', (!isMobile && activeCols >= 4) || (isMobile && activeCols >= 3));

		// Show clean balanced rows of sample cards matching the selected column count
		var visibleCount = activeCols;
		if (isMobile && activeCols === 1) visibleCount = 2;
		else if (isMobile && activeCols === 2) visibleCount = 4;
		else if (!isMobile && activeCols === 2) visibleCount = 4;
		else if (!isMobile && activeCols === 3) visibleCount = 3;

		$grid.find('.wcipc-cat-prev-card').each(function (idx) {
			$(this).toggle(idx < visibleCount);
		});

		var btnText = $('#wcipc_cat_btn_text').val().trim() || 'Order Now';
		var varBtnText = $('#wcipc_cat_var_btn_text').val().trim() || btnText;
		var btnBg = $('#wcipc_cat_btn_bg').val() || '#ea580c';
		var btnHoverBg = $('#wcipc_cat_btn_hover_bg').val() || '#c2410c';
		var btnColor = $('#wcipc_cat_btn_text_color').val() || '#ffffff';
		var btnHoverColor = $('#wcipc_cat_btn_hover_text_color').val() || '#ffffff';
		var btnFs = parseInt($('#wcipc_cat_btn_font_size').val(), 10) || 14;
		var btnFw = $('#wcipc_cat_btn_weight').val() || '700';
		var btnPy = parseInt($('#wcipc_cat_btn_pad_y').val(), 10) || 10;
		var btnRad = parseInt($('#wcipc_cat_btn_radius').val(), 10);
		if (isNaN(btnRad)) btnRad = 8;
		var btnFull = $('#wcipc_cat_btn_full_width').is(':checked');

		var tColor = $('#wcipc_cat_title_color').val() || '#0f172a';
		var tHover = $('#wcipc_cat_title_hover_color').val() || '#ea580c';
		var tFs = parseInt($(isMobile ? '#wcipc_cat_title_size_mobile' : '#wcipc_cat_title_size').val(), 10) || (isMobile ? 14 : 16);
		var tFw = $('#wcipc_cat_title_weight').val() || '600';
		var tClamp = $('#wcipc_cat_title_clamp').is(':checked');

		var pColor = $('#wcipc_cat_price_color').val() || '#ea580c';
		var pOld = $('#wcipc_cat_price_old_color').val() || '#94a3b8';
		var pFs = parseInt($(isMobile ? '#wcipc_cat_price_size_mobile' : '#wcipc_cat_price_size').val(), 10) || (isMobile ? 14 : 16);
		var pFw = $('#wcipc_cat_price_weight').val() || '700';

		var saleBg = $('#wcipc_cat_sale_bg').val() || '#e11d48';
		var saleTxt = $('#wcipc_cat_sale_text').val() || '#ffffff';
		var centered = $('#wcipc_cat_center_cards').is(':checked');
		var boxed = $('#wcipc_cat_card_box').is(':checked');
		var cardRad = parseInt($('#wcipc_cat_card_radius').val(), 10);
		if (isNaN(cardRad)) cardRad = 12;

		// Gentle proportional scaling only when fitting 4-6 desktop columns inside the narrow sidebar preview box
		var scale = (!isMobile && activeCols >= 5) ? 0.78 : ((!isMobile && activeCols === 4) ? 0.86 : ((isMobile && activeCols === 3) ? 0.82 : 1));
		var prevTitleFs = Math.max(10, Math.round(tFs * scale));
		var prevPriceFs = Math.max(10, Math.round(pFs * scale));
		var prevBtnFs   = Math.max(10, Math.round(btnFs * scale));
		var prevBtnPy   = Math.max(5, Math.round(btnPy * scale));

		$('.wcipc-cat-prev-card')
			.toggleClass('is-centered', centered)
			.toggleClass('is-boxed', boxed)
			.css('borderRadius', cardRad + 'px');

		$('.wcipc-cat-prev-img').css('borderRadius', Math.max(0, cardRad - 4) + 'px');

		$('.wcipc-cat-prev-sale').css({
			backgroundColor: saleBg,
			color: saleTxt
		});

		$('.wcipc-cat-prev-title')
			.data('color', tColor)
			.data('hoverColor', tHover)
			.css({
				color: tColor,
				fontSize: prevTitleFs + 'px',
				fontWeight: tFw,
				display: tClamp ? '-webkit-box' : 'block',
				webkitLineClamp: tClamp ? '2' : 'unset',
				webkitBoxOrient: tClamp ? 'vertical' : 'unset',
				overflow: tClamp ? 'hidden' : 'visible'
			});

		$('.wcipc-cat-prev-ins').css({
			color: pColor,
			fontSize: prevPriceFs + 'px',
			fontWeight: pFw
		});

		$('.wcipc-cat-prev-del').css({
			color: pOld,
			fontSize: Math.max(9, prevPriceFs - 2) + 'px'
		});

		$('.wcipc-cat-prev-btn--simple').text(btnText);
		$('.wcipc-cat-prev-btn--var').text(varBtnText);

		$('.wcipc-cat-prev-btn')
			.data('bg', btnBg)
			.data('hoverBg', btnHoverBg)
			.data('color', btnColor)
			.data('hoverColor', btnHoverColor)
			.css({
				backgroundColor: btnBg,
				color: btnColor,
				fontSize: prevBtnFs + 'px',
				fontWeight: btnFw,
				padding: prevBtnPy + 'px 12px',
				borderRadius: btnRad + 'px',
				width: btnFull ? '100%' : 'auto',
				display: btnFull ? 'block' : 'inline-block'
			});
	}

	if ($.fn.wpColorPicker && $('.wcipc-cat-color-field').length) {
		$('.wcipc-cat-color-field').wpColorPicker({
			change: function () { markDirty(document.getElementById('wcipc-catalog-form')); setTimeout(updateCatalogPreview, 40); },
			clear: function () { markDirty(document.getElementById('wcipc-catalog-form')); setTimeout(updateCatalogPreview, 40); }
		});
	}

	$(document).on('click', '.wcipc-cat-vp-btn', function () {
		catPreviewVp = $(this).data('vp') || 'desktop';
		$('.wcipc-cat-vp-btn').removeClass('is-active');
		$(this).addClass('is-active');
		updateCatalogPreview();
	});

	// Clicking a Per-Row pill inside the Live Preview updates the actual saved Desktop/Mobile grid setting!
	$(document).on('click', '.wcipc-cat-col-pill', function () {
		var dev = $(this).data('device');
		var cols = $(this).data('cols');
		if (dev === 'mobile') {
			$('#wcipc_cat_cols_mobile').val(String(cols));
		} else {
			$('#wcipc_cat_cols_desktop').val(String(cols));
		}
		updateCatalogPreview();
		markDirty(document.getElementById('wcipc-catalog-form'));
	});

	$(document).on('mouseenter', '.wcipc-cat-prev-btn', function () {
		$(this).css({
			backgroundColor: $(this).data('hoverBg') || '#c2410c',
			color: $(this).data('hoverColor') || '#ffffff'
		});
	}).on('mouseleave', '.wcipc-cat-prev-btn', function () {
		$(this).css({
			backgroundColor: $(this).data('bg') || '#ea580c',
			color: $(this).data('color') || '#ffffff'
		});
	});

	$(document).on('mouseenter', '.wcipc-cat-prev-title', function () {
		$(this).css('color', $(this).data('hoverColor') || '#ea580c');
	}).on('mouseleave', '.wcipc-cat-prev-title', function () {
		$(this).css('color', $(this).data('color') || '#0f172a');
	});

	$(document).on('input change', '.wcipc-cat-live-input', updateCatalogPreview);
	updateCatalogPreview();


	// Live product thumbnail preview when changing any Offer Product dropdown
	$(document).on('change', '.wcipc-product-select', function () {
		var $sel = $(this);
		var pid = parseInt($sel.val(), 10) || 0;
		var $img = $sel.closest('.wcipc-prod-picker-wrap').find('.wcipc-row-prod-thumb');
		if (!$img.length) return;
		if (!pid) {
			if (i18n.placeholderImg) $img.attr('src', i18n.placeholderImg);
			return;
		}
		var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
		if (!ajaxUrl || !i18n.thumbNonce) return;
		$.post(ajaxUrl, {
			action: 'wcipc_get_product_thumb',
			nonce: i18n.thumbNonce,
			product_id: pid
		}, function (res) {
			if (res && res.success && res.data && res.data.url) {
				$img.attr('src', res.data.url);
			}
		});
	});


	// 15. Incomplete Orders Recovery Studio Dashboard Controller (v7.15.0)
	if ($('#wcipc-inc-studio-card').length) {
		var incPage = 1;
		var incStatus = '';
		var incSearchTimer = null;
		var incCurr = '৳';

		function formatLocalLeadTimes($scope) {
			var $els = $scope ? $scope.find('.wcipc-inc-local-time[data-utc-ts]') : $('.wcipc-inc-local-time[data-utc-ts]');
			$els.each(function () {
				var ts = parseInt($(this).attr('data-utc-ts'), 10);
				if (!ts || isNaN(ts)) return;
				try {
					var dt = new Date(ts * 1000);
					if (isNaN(dt.getTime())) return;
					var shortStr = new Intl.DateTimeFormat(undefined, {
						month: 'short',
						day: 'numeric',
						hour: 'numeric',
						minute: '2-digit',
						hour12: true
					}).format(dt);
					var fullStr = new Intl.DateTimeFormat(undefined, {
						year: 'numeric',
						month: 'short',
						day: 'numeric',
						hour: 'numeric',
						minute: '2-digit',
						second: '2-digit',
						hour12: true,
						timeZoneName: 'short'
					}).format(dt);
					$(this).text(shortStr).attr('title', fullStr);
				} catch (e) {}
			});
		}

		function updateIncKpis(stats, curr) {
			if (!stats) return;
			if (curr) incCurr = curr;
			$('#wcipc-kpi-total').text(stats.total || 0);
			$('#wcipc-kpi-today').text(stats.today || 0);
			$('#wcipc-kpi-incomplete').text(stats.incomplete || 0);
			$('#wcipc-kpi-hold').text(stats.hold || 0);
			$('#wcipc-kpi-confirm').text(stats.confirm || 0);
			$('#wcipc-nav-inc-count')
				.text(stats.incomplete || 0)
				.toggleClass('is-alert', (stats.incomplete || 0) > 0);
			var recFmt = stats.recovered_value_formatted || (incCurr + Math.round(stats.recovered_value || 0).toLocaleString());
			var pendFmt = stats.pending_value_formatted || (incCurr + Math.round(stats.pending_value || 0).toLocaleString());
			$('#wcipc-kpi-recovered-val').text(recFmt + ' recovered');
			$('#wcipc-kpi-pending-val').text(pendFmt);
			var invCnt = parseInt(stats.invalid_count, 10) || 0;
			var $cleanBtn = $('#wcipc-inc-clean-invalid');
			if ($cleanBtn.length) {
				if (invCnt > 0) {
					$cleanBtn.text('Clean Invalid BD (' + invCnt + ')').show();
				} else {
					$cleanBtn.hide();
				}
			}
			var dupCnt = parseInt(stats.duplicate_count, 10) || 0;
			var $dupBtn = $('#wcipc-inc-dedupe');
			if ($dupBtn.length) {
				if (dupCnt > 0) {
					$dupBtn.text('Remove Duplicates (' + dupCnt + ')').show();
				} else {
					$dupBtn.hide();
				}
			}
		}

		function syncIncSelection() {
			var count = $('.wcipc-inc-checkbox:checked').length;
			var total = $('.wcipc-inc-checkbox').length;
			$('#wcipc-inc-selected-count').text(count + ' selected');
			$('#wcipc-inc-export-csv, #wcipc-inc-export-json, #wcipc-inc-delete-selected').prop('disabled', count === 0);
			$('#wcipc-inc-select-all').prop('checked', total > 0 && count === total);
		}

		function fetchIncompleteOrders(page) {
			incPage = page || 1;
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			if (!ajaxUrl || !i18n.incNonce) return;

			$('#wcipc-inc-table-container').css('opacity', '0.55');
			$.post(ajaxUrl, {
				action: 'wcipc_fetch_incomplete_orders',
				nonce: i18n.incNonce,
				search: $('#wcipc-inc-search').val() || '',
				status: incStatus,
				start_date: $('#wcipc-inc-start-date').val() || '',
				end_date: $('#wcipc-inc-end-date').val() || '',
				paged: incPage
			}, function (res) {
				$('#wcipc-inc-table-container').css('opacity', '1');
				if (res && res.success && res.data) {
					var $wrap = $('#wcipc-inc-table-container').html(res.data.html || '');
					formatLocalLeadTimes($wrap);
					updateIncKpis(res.data.stats, res.data.currency);
					syncIncSelection();
				} else {
					var msg = (res && res.data && res.data.message) ? res.data.message : 'Unable to load incomplete orders.';
					$('#wcipc-inc-table-container').html('<div style="padding:32px;text-align:center;color:#dc2626;">' + escapeHtml(msg) + '</div>');
				}
			}).fail(function () {
				$('#wcipc-inc-table-container').css('opacity', '1').html('<div style="padding:32px;text-align:center;color:#dc2626;">Error loading incomplete orders. Please try again.</div>');
			});
		}

		function triggerDownload(filename, content, mime) {
			var blob = new Blob([content], { type: mime });
			var url = window.URL.createObjectURL(blob);
			var a = document.createElement('a');
			a.href = url;
			a.download = filename;
			document.body.appendChild(a);
			a.click();
			document.body.removeChild(a);
			window.URL.revokeObjectURL(url);
		}

		function csvCell(val) {
			var s = String(val == null ? '' : val);
			// Neutralize spreadsheet formula injection (DDE / CSV injection) in Excel & Google Sheets.
			if (/^[=+\-@\t\r]/.test(s)) {
				s = "'" + s;
			}
			return '"' + s.replace(/"/g, '""') + '"';
		}

		function exportSelectedLeads(format) {
			var ids = $('.wcipc-inc-checkbox:checked').map(function () { return $(this).val(); }).get();
			if (!ids.length) return;
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			$.post(ajaxUrl, {
				action: 'wcipc_export_incomplete_orders',
				nonce: i18n.incNonce,
				order_ids: ids
			}, function (res) {
				if (!res || !res.success || !res.data || !Array.isArray(res.data.data)) {
					showToast('Export failed.');
					return;
				}
				var rows = res.data.data;
				if (format === 'json') {
					triggerDownload('FunnelCrafts-incomplete-orders.json', JSON.stringify(rows, null, 2), 'application/json');
					showToast('Exported ' + rows.length + ' lead(s) as JSON.');
				} else {
					var lines = [['ID', 'Name', 'Phone', 'Address', 'Cart Total', 'Status', 'Items', 'Created At'].map(csvCell).join(',')];
					rows.forEach(function (r) {
						var itemsStr = '';
						try {
							var parsed = JSON.parse(r.cart_items || '[]');
							if (Array.isArray(parsed)) {
								itemsStr = parsed.map(function (it) {
									return (it.product_name || '') + ' x' + (it.quantity || 1) + (it.variation_size ? ' [Size:' + it.variation_size + ']' : '') + (it.variation_color ? ' [Color:' + it.variation_color + ']' : '');
								}).join(' | ');
							}
						} catch (e) {}
						lines.push([r.id, r.name, r.phone_normalized || r.phone, r.address, r.cart_total, r.status, itemsStr, r.created_at].map(csvCell).join(','));
					});
					triggerDownload('FunnelCrafts-incomplete-orders.csv', '\uFEFF' + lines.join('\r\n'), 'text/csv;charset=utf-8;');
					showToast('Exported ' + rows.length + ' lead(s) as CSV.');
				}
			});
		}

		$('#wcipc-inc-toggle-settings').on('click', function () {
			$('#wcipc-inc-settings-drawer').slideToggle(180);
		});

		$('#wcipc-inc-refresh').on('click', function () {
			fetchIncompleteOrders(incPage);
		});

		$('#wcipc-inc-filter-form').on('submit', function (e) {
			e.preventDefault();
			fetchIncompleteOrders(1);
		});

		$('#wcipc-inc-search').on('input', function () {
			clearTimeout(incSearchTimer);
			incSearchTimer = setTimeout(function () { fetchIncompleteOrders(1); }, 280);
		});

		// Unified single-calendar date range picker for Incomplete Orders Recovery Studio.
		var drpMonths = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
		var drpShortMonths = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
		var $drpWrap = $('#wcipc-inc-drp');
		var $drpTrigger = $('#wcipc-inc-drp-trigger');
		var $drpLabel = $('#wcipc-inc-drp-label');
		var $drpClearInline = $('#wcipc-inc-drp-clear-inline');
		var $drpPopover = $('#wcipc-inc-drp-popover');
		var $drpDays = $('#wcipc-inc-drp-days');
		var $drpMonthLabel = $('#wcipc-inc-drp-month-label');
		var $drpPreview = $('#wcipc-inc-drp-preview');
		var todayDate = new Date();
		todayDate = new Date(todayDate.getFullYear(), todayDate.getMonth(), todayDate.getDate());
		var drpViewYear = todayDate.getFullYear();
		var drpViewMonth = todayDate.getMonth();
		var drpCommittedStart = '';
		var drpCommittedEnd = '';
		var drpDraftStart = '';
		var drpDraftEnd = '';
		var drpHoverDate = '';

		function drpPad(n) {
			return n < 10 ? '0' + n : String(n);
		}

		function drpFormatYmd(dt) {
			return dt.getFullYear() + '-' + drpPad(dt.getMonth() + 1) + '-' + drpPad(dt.getDate());
		}

		function drpParseYmd(str) {
			if (!str || !/^\d{4}-\d{2}-\d{2}$/.test(str)) return null;
			var parts = str.split('-');
			return new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
		}

		function drpFormatPretty(str) {
			var dt = drpParseYmd(str);
			if (!dt) return '';
			return drpShortMonths[dt.getMonth()] + ' ' + dt.getDate() + ', ' + dt.getFullYear();
		}

		function drpSyncTriggerLabel() {
			if (drpCommittedStart && drpCommittedEnd) {
				var txt = drpCommittedStart === drpCommittedEnd
					? drpFormatPretty(drpCommittedStart)
					: drpFormatPretty(drpCommittedStart) + ' – ' + drpFormatPretty(drpCommittedEnd);
				$drpLabel.text(txt).removeClass('is-placeholder');
				$drpClearInline.show();
			} else if (drpCommittedStart) {
				$drpLabel.text(drpFormatPretty(drpCommittedStart)).removeClass('is-placeholder');
				$drpClearInline.show();
			} else {
				$drpLabel.text('Select date range').addClass('is-placeholder');
				$drpClearInline.hide();
			}
		}

		function drpUpdatePreview() {
			if (drpDraftStart && drpDraftEnd) {
				$drpPreview.text(
					drpDraftStart === drpDraftEnd
						? drpFormatPretty(drpDraftStart)
						: drpFormatPretty(drpDraftStart) + ' – ' + drpFormatPretty(drpDraftEnd)
				);
			} else if (drpDraftStart) {
				$drpPreview.text(drpFormatPretty(drpDraftStart) + ' – select end date');
			} else {
				$drpPreview.text('Pick a start and end date');
			}
		}

		function drpRenderCalendar() {
			if (!$drpWrap.length) return;
			$drpMonthLabel.text(drpMonths[drpViewMonth] + ' ' + drpViewYear);
			var firstDay = new Date(drpViewYear, drpViewMonth, 1);
			var startOffset = firstDay.getDay();
			var gridStart = new Date(drpViewYear, drpViewMonth, 1 - startOffset);
			var todayStr = drpFormatYmd(todayDate);

			var rStart = drpDraftStart;
			var rEnd = drpDraftEnd;
			if (rStart && !rEnd && drpHoverDate) {
				rEnd = drpHoverDate;
			}
			if (rStart && rEnd && rStart > rEnd) {
				var tmp = rStart;
				rStart = rEnd;
				rEnd = tmp;
			}

			var html = '';
			for (var i = 0; i < 42; i++) {
				var d = new Date(gridStart.getFullYear(), gridStart.getMonth(), gridStart.getDate() + i);
				var ymd = drpFormatYmd(d);
				var cls = ['wcipc-drp-day'];
				if (d.getMonth() !== drpViewMonth) cls.push('is-outside');
				if (ymd === todayStr) cls.push('is-today');
				if (rStart && rEnd) {
					if (ymd === rStart && ymd === rEnd) {
						cls.push('is-range-start', 'is-range-end');
					} else if (ymd === rStart) {
						cls.push('is-range-start');
					} else if (ymd === rEnd) {
						cls.push('is-range-end');
					} else if (ymd > rStart && ymd < rEnd) {
						cls.push('is-in-range');
					}
				} else if (rStart && ymd === rStart) {
					cls.push('is-range-start', 'is-range-end');
				}
				html += '<button type="button" class="' + cls.join(' ') + '" data-date="' + ymd + '" aria-label="' + drpFormatPretty(ymd) + '">' + d.getDate() + '</button>';
			}
			$drpDays.html(html);
			drpUpdatePreview();
		}

		function drpOpen() {
			if (!$drpPopover.length) return;
			drpDraftStart = drpCommittedStart;
			drpDraftEnd = drpCommittedEnd;
			drpHoverDate = '';
			var anchorDt = drpParseYmd(drpCommittedEnd || drpCommittedStart) || todayDate;
			drpViewYear = anchorDt.getFullYear();
			drpViewMonth = anchorDt.getMonth();
			drpRenderCalendar();
			$drpPopover.show();
			$drpTrigger.attr('aria-expanded', 'true').addClass('is-open');
		}

		function drpClose() {
			if (!$drpPopover.length) return;
			$drpPopover.hide();
			$drpTrigger.attr('aria-expanded', 'false').removeClass('is-open');
			drpHoverDate = '';
		}

		function drpCommit(startYmd, endYmd, shouldFetch) {
			if (startYmd && !endYmd) {
				endYmd = startYmd;
			}
			if (startYmd && endYmd && startYmd > endYmd) {
				var swap = startYmd;
				startYmd = endYmd;
				endYmd = swap;
			}
			drpCommittedStart = startYmd || '';
			drpCommittedEnd = endYmd || '';
			drpDraftStart = drpCommittedStart;
			drpDraftEnd = drpCommittedEnd;
			$('#wcipc-inc-start-date').val(drpCommittedStart);
			$('#wcipc-inc-end-date').val(drpCommittedEnd);
			drpSyncTriggerLabel();
			drpClose();
			if (shouldFetch) {
				fetchIncompleteOrders(1);
			}
		}

		$drpTrigger.on('click', function (e) {
			if ($(e.target).closest('#wcipc-inc-drp-clear-inline').length) return;
			if ($drpPopover.is(':visible')) drpClose();
			else drpOpen();
		});

		$drpClearInline.on('click keydown', function (e) {
			if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
			e.preventDefault();
			e.stopPropagation();
			$drpWrap.find('.wcipc-drp-preset').removeClass('is-active');
			drpCommit('', '', true);
		});

		$('#wcipc-inc-drp-prev').on('click', function () {
			drpViewMonth--;
			if (drpViewMonth < 0) {
				drpViewMonth = 11;
				drpViewYear--;
			}
			drpRenderCalendar();
		});

		$('#wcipc-inc-drp-next').on('click', function () {
			drpViewMonth++;
			if (drpViewMonth > 11) {
				drpViewMonth = 0;
				drpViewYear++;
			}
			drpRenderCalendar();
		});

		$drpDays.on('click', '.wcipc-drp-day', function () {
			var picked = String($(this).attr('data-date') || '');
			if (!picked) return;
			$drpWrap.find('.wcipc-drp-preset').removeClass('is-active');
			if (!drpDraftStart || (drpDraftStart && drpDraftEnd)) {
				drpDraftStart = picked;
				drpDraftEnd = '';
				drpHoverDate = '';
			} else {
				drpDraftEnd = picked;
				if (drpDraftStart > drpDraftEnd) {
					var tmp = drpDraftStart;
					drpDraftStart = drpDraftEnd;
					drpDraftEnd = tmp;
				}
				drpHoverDate = '';
			}
			drpRenderCalendar();
		});

		$drpDays.on('mouseenter', '.wcipc-drp-day', function () {
			if (!drpDraftStart || drpDraftEnd) return;
			var hovered = String($(this).attr('data-date') || '');
			if (hovered && hovered !== drpHoverDate) {
				drpHoverDate = hovered;
				drpRenderCalendar();
			}
		});

		$drpDays.on('mouseleave', function () {
			if (drpHoverDate) {
				drpHoverDate = '';
				drpRenderCalendar();
			}
		});

		$drpWrap.on('click', '.wcipc-drp-preset', function () {
			var preset = String($(this).attr('data-preset') || '');
			var s = new Date(todayDate.getFullYear(), todayDate.getMonth(), todayDate.getDate());
			var e = new Date(todayDate.getFullYear(), todayDate.getMonth(), todayDate.getDate());
			if (preset === 'yesterday') {
				s.setDate(s.getDate() - 1);
				e.setDate(e.getDate() - 1);
			} else if (preset === 'last7') {
				s.setDate(s.getDate() - 6);
			} else if (preset === 'last30') {
				s.setDate(s.getDate() - 29);
			} else if (preset === 'this_month') {
				s = new Date(todayDate.getFullYear(), todayDate.getMonth(), 1);
			} else if (preset === 'last_month') {
				s = new Date(todayDate.getFullYear(), todayDate.getMonth() - 1, 1);
				e = new Date(todayDate.getFullYear(), todayDate.getMonth(), 0);
			}
			$drpWrap.find('.wcipc-drp-preset').removeClass('is-active');
			$(this).addClass('is-active');
			drpCommit(drpFormatYmd(s), drpFormatYmd(e), true);
		});

		$('#wcipc-inc-drp-clear').on('click', function () {
			$drpWrap.find('.wcipc-drp-preset').removeClass('is-active');
			drpCommit('', '', true);
		});

		$('#wcipc-inc-drp-apply').on('click', function () {
			drpCommit(drpDraftStart, drpDraftEnd, true);
		});

		$(document).on('mousedown', function (e) {
			if ($drpPopover.is(':visible') && !$(e.target).closest('#wcipc-inc-drp').length) {
				drpClose();
			}
		});

		$(document).on('keydown', function (e) {
			if (e.key === 'Escape' && $drpPopover.is(':visible')) {
				drpClose();
			}
		});

		drpSyncTriggerLabel();

		$('#wcipc-inc-reset-filter').on('click', function () {
			$('#wcipc-inc-search').val('');
			$drpWrap.find('.wcipc-drp-preset').removeClass('is-active');
			drpCommit('', '', false);
			incStatus = '';
			$('.wcipc-inc-status-pill').removeClass('is-active').first().addClass('is-active');
			fetchIncompleteOrders(1);
		});

		$(document).on('click', '.wcipc-inc-status-pill', function () {
			incStatus = String($(this).data('status') || '');
			$('.wcipc-inc-status-pill').removeClass('is-active');
			$(this).addClass('is-active');
			fetchIncompleteOrders(1);
		});

		$(document).on('click', '.wcipc-inc-page-btn', function () {
			var p = parseInt($(this).data('page'), 10) || 1;
			fetchIncompleteOrders(p);
		});

		$(document).on('change', '#wcipc-inc-select-all', function () {
			$('.wcipc-inc-checkbox').prop('checked', $(this).is(':checked'));
			syncIncSelection();
		});

		$(document).on('change', '.wcipc-inc-checkbox', syncIncSelection);

		$(document).on('change', '.wcipc-inc-status-select', function () {
			var $tr = $(this).closest('tr');
			var st = String($(this).val() || 'Incomplete').toLowerCase();
			$tr.removeClass('wcipc-inc-row--incomplete wcipc-inc-row--hold wcipc-inc-row--confirm wcipc-inc-row--reject').addClass('wcipc-inc-row--' + st);
		});

		$(document).on('click', '.wcipc-inc-save-status', function () {
			var $btn = $(this);
			var leadId = $btn.data('lead-id');
			var status = $btn.closest('tr').find('.wcipc-inc-status-select').val();
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			$btn.prop('disabled', true).text('Saving…');
			$.post(ajaxUrl, {
				action: 'wcipc_update_incomplete_status',
				nonce: i18n.incNonce,
				order_id: leadId,
				status: status
			}, function (res) {
				if (res && res.success) {
					if (res.data && res.data.stats) updateIncKpis(res.data.stats);
					showToast((res.data && res.data.message) ? res.data.message : 'Status updated.');
				} else {
					showToast((res && res.data && res.data.message) ? res.data.message : 'Failed to update status.');
				}
			}).always(function () {
				$btn.prop('disabled', false).text('Save');
			});
		});

		$(document).on('click', '.wcipc-inc-copy-phone', function () {
			var ph = String($(this).data('phone') || '');
			if (!ph) return;
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(ph).then(function () { showToast('Copied ' + ph); });
			} else {
				var $t = $('<input>').val(ph).appendTo('body').select();
				document.execCommand('copy');
				$t.remove();
				showToast('Copied ' + ph);
			}
		});

		function deleteLeads(ids) {
			if (!ids || !ids.length) return;
			if (!window.confirm('Delete ' + ids.length + ' selected incomplete order lead(s)?')) return;
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			$.post(ajaxUrl, {
				action: 'wcipc_delete_incomplete_orders',
				nonce: i18n.incNonce,
				order_ids: ids
			}, function (res) {
				if (res && res.success) {
					showToast((res.data && res.data.message) ? res.data.message : 'Deleted.');
					fetchIncompleteOrders(incPage);
				} else {
					showToast('Delete failed.');
				}
			});
		}

		$(document).on('click', '.wcipc-inc-delete-single', function () {
			deleteLeads([$(this).data('lead-id')]);
		});

		$('#wcipc-inc-delete-selected').on('click', function () {
			var ids = $('.wcipc-inc-checkbox:checked').map(function () { return $(this).val(); }).get();
			deleteLeads(ids);
		});

		$('#wcipc-inc-export-csv').on('click', function () { exportSelectedLeads('csv'); });
		$('#wcipc-inc-export-json').on('click', function () { exportSelectedLeads('json'); });

		$('#wcipc-inc-dedupe').on('click', function () {
			if (!window.confirm('Remove duplicate phone rows and keep only the newest unique lead per phone number?')) return;
			var $btn = $(this);
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			$btn.prop('disabled', true).text('Removing…');
			$.post(ajaxUrl, {
				action: 'wcipc_dedupe_incomplete_orders',
				nonce: i18n.incNonce
			}, function (res) {
				if (res && res.success) {
					showToast((res.data && res.data.message) ? res.data.message : 'Duplicates removed.');
					fetchIncompleteOrders(1);
				} else {
					showToast('Duplicate cleanup failed.');
				}
			}).always(function () {
				$btn.prop('disabled', false);
			});
		});

		$('#wcipc-inc-clean-invalid').on('click', function () {
			if (!window.confirm('Delete all existing incomplete leads with invalid Bangladeshi phone numbers? Valid BD leads will NOT be affected.')) return;
			var $btn = $(this);
			var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';
			$btn.prop('disabled', true).text('Cleaning…');
			$.post(ajaxUrl, {
				action: 'wcipc_clean_invalid_incomplete',
				nonce: i18n.incNonce
			}, function (res) {
				if (res && res.success) {
					showToast((res.data && res.data.message) ? res.data.message : 'Cleaned invalid leads.');
					fetchIncompleteOrders(1);
				} else {
					showToast('Cleanup failed.');
				}
			}).always(function () {
				$btn.prop('disabled', false);
			});
		});

		fetchIncompleteOrders(1);
	}


	// Format static UTC timestamps (e.g., Blocked Attempts Log) into exact local browser time
	$('.wcipc-inc-local-time[data-utc-ts]').each(function () {
		var ts = parseInt($(this).attr('data-utc-ts'), 10);
		if (!ts || isNaN(ts)) return;
		try {
			var dt = new Date(ts * 1000);
			if (isNaN(dt.getTime())) return;
			$(this).text(new Intl.DateTimeFormat(undefined, {
				month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true
			}).format(dt));
		} catch (e) {}
	});


	// 16. 1-Click Live Server-Side Test Event for Meta CAPI v27.0 & TikTok Events API v1.3 (v8.0.0)
	$(document).on('click', '.wcipc-test-pixel-btn', function () {
		var $btn = $(this);
		var platform = String($btn.data('platform') || '');
		var pixelId = $.trim(String($($btn.data('pixel-input')).val() || ''));
		var token = $.trim(String($($btn.data('token-input')).val() || ''));
		var testCode = $.trim(String($($btn.data('code-input')).val() || ''));
		var $out = $($btn.data('result'));
		var ajaxUrl = i18n.ajaxUrl || window.ajaxurl || '';

		if (!pixelId || !token) {
			$out.removeClass('is-ok').addClass('is-err').text('Please enter both Pixel ID and Access Token first.').show();
			return;
		}
		if (!ajaxUrl || !i18n.testPixelNonce) return;

		var origTxt = $btn.text();
		$btn.prop('disabled', true).text('Sending Test…');
		$out.hide();

		$.post(ajaxUrl, {
			action: 'wcipc_test_pixel_capi',
			nonce: i18n.testPixelNonce,
			platform: platform,
			pixel_id: pixelId,
			token: token,
			test_code: testCode
		}, function (res) {
			if (res && res.success && res.data && res.data.message) {
				$out.removeClass('is-err').addClass('is-ok').text('✓ ' + res.data.message).show();
			} else {
				var msg = (res && res.data && res.data.message) ? res.data.message : 'Test event failed.';
				$out.removeClass('is-ok').addClass('is-err').text('✕ ' + msg).show();
			}
		}).fail(function (xhr) {
			var msg = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) ? xhr.responseJSON.data.message : 'Server error while sending test event.';
			$out.removeClass('is-ok').addClass('is-err').text('✕ ' + msg).show();
		}).always(function () {
			$btn.prop('disabled', false).text(origTxt);
		});
	});


	// 17. Custom Scripts & CSS Dark IDE Editors (Global Header/Footer & Per-Funnel Before/After Checkout)
	var $ideWindows = $('.wcipc-ide-window');
	if ($ideWindows.length) {
		var cmSettings = (i18n && i18n.codeEditor && typeof i18n.codeEditor === 'object') ? i18n.codeEditor : null;

		var CM = (window.wp && window.wp.CodeMirror) ? window.wp.CodeMirror : window.CodeMirror;
		var IDE_FONT_STORAGE_KEY = 'wcipc_ide_font_size';
		var IDE_FONT_MIN = 11;
		var IDE_FONT_MAX = 24;
		var IDE_FONT_DEFAULT = 13;

		function getSavedIdeFontSize() {
			try {
				var raw = parseInt(window.localStorage.getItem(IDE_FONT_STORAGE_KEY), 10);
				if (!isNaN(raw) && raw >= IDE_FONT_MIN && raw <= IDE_FONT_MAX) {
					return raw;
				}
			} catch (e) {}
			return IDE_FONT_DEFAULT;
		}

		var currentIdeFontSize = getSavedIdeFontSize();

		function applyIdeFontSize(nextSize) {
			var size = Math.max(IDE_FONT_MIN, Math.min(IDE_FONT_MAX, parseInt(nextSize, 10) || IDE_FONT_DEFAULT));
			currentIdeFontSize = size;
			try {
				window.localStorage.setItem(IDE_FONT_STORAGE_KEY, String(size));
			} catch (e) {}

			$('.wcipc-ide-window').css('--wcipc-ide-font-size', size + 'px');
			$('.wcipc-cs-font-reset').text(size + 'px');
			$('.wcipc-cs-font-dec').prop('disabled', size <= IDE_FONT_MIN);
			$('.wcipc-cs-font-inc').prop('disabled', size >= IDE_FONT_MAX);

			Object.keys(csEditors).forEach(function (fid) {
				var ed = csEditors[fid];
				if (!ed) return;
				try { ed.refresh(); } catch (e) {}
				if (typeof ed._wcipcRefreshMinimap === 'function') {
					try { ed._wcipcRefreshMinimap(); } catch (e) {}
				}
			});
		}

		var IDE_THEME_STORAGE_KEY = 'wcipc_ide_theme';

		function getSavedIdeTheme() {
			try {
				var raw = window.localStorage.getItem(IDE_THEME_STORAGE_KEY);
				if (raw === 'light' || raw === 'dark') {
					return raw;
				}
			} catch (e) {}
			return 'dark';
		}

		var currentIdeTheme = getSavedIdeTheme();

		function applyIdeTheme(nextTheme) {
			var theme = (nextTheme === 'light') ? 'light' : 'dark';
			var isLight = (theme === 'light');
			currentIdeTheme = theme;
			try {
				window.localStorage.setItem(IDE_THEME_STORAGE_KEY, theme);
			} catch (e) {}

			$('.wcipc-ide-window').toggleClass('is-light-theme', isLight);
			$(document.body).toggleClass('wcipc-ide-theme-light', isLight);

			var $themeBtns = $('.wcipc-cs-theme-btn');
			$themeBtns.toggleClass('is-active', isLight);
			$themeBtns.find('span').text(isLight ? 'Dark' : 'Light');
			$themeBtns.attr('title', isLight ? 'Switch to Dark code editor theme' : 'Switch to Light code editor theme');

			Object.keys(csEditors).forEach(function (fid) {
				var ed = csEditors[fid];
				if (!ed) return;
				try { ed.refresh(); } catch (e) {}
				if (typeof ed._wcipcRefreshMinimap === 'function') {
					try { ed._wcipcRefreshMinimap(); } catch (e) {}
				}
			});
		}

		// Context-aware HTML / CSS / JavaScript Code Suggestion Engine (normal & Expand fullscreen)
		var HTML_TAGS = [
			'section', 'div', 'span', 'header', 'footer', 'main', 'article', 'aside', 'nav',
			'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'a', 'button', 'img', 'picture', 'source',
			'video', 'audio', 'svg', 'path', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
			'form', 'input', 'label', 'select', 'option', 'textarea', 'strong', 'em', 'small', 'br', 'hr',
			'blockquote', 'details', 'summary', 'figure', 'figcaption', 'canvas', 'style', 'script',
			'link', 'meta', 'noscript', 'iframe'
		];
		var HTML_ATTRS = [
			'class', 'id', 'style', 'type', 'href', 'src', 'alt', 'title', 'target', 'rel',
			'width', 'height', 'loading', 'decoding', 'name', 'value', 'placeholder',
			'required', 'disabled', 'readonly', 'checked', 'selected', 'aria-label', 'role', 'data-'
		];
		var HTML_ATTR_VALUES = {
			'class': [
				'wcipc-lp-section', 'wcipc-lp-container', 'wcipc-lp-hero', 'wcipc-lp-grid',
				'wcipc-lp-card', 'wcipc-lp-btn', 'wcipc-offer-wrapper', 'product-option-card',
				'woocommerce-billing-fields', 'wcipc-upsell-selector', 'wcipc-cod-before-submit'
			],
			'id': ['custom-direct-checkout-wrapper', 'customer_details', 'order_review', 'place_order'],
			'type': ['button', 'submit', 'text', 'tel', 'email', 'number', 'checkbox', 'radio', 'hidden', 'text/css', 'text/javascript', 'module'],
			'target': ['_blank', '_self'],
			'rel': ['noopener noreferrer', 'stylesheet', 'preload', 'nofollow'],
			'loading': ['lazy', 'eager'],
			'decoding': ['async', 'sync', 'auto'],
			'method': ['post', 'get']
		};
		var HTML_SNIPPETS = [
			{ label: 'section', text: '<section class="wcipc-lp-section">\n  <div class="wcipc-lp-container">\n    <h2></h2>\n  </div>\n</section>', badge: 'HTML' },
			{ label: 'div', text: '<div class=""></div>', badge: 'HTML' },
			{ label: 'style', text: '<style>\n  \n</style>', badge: 'CSS' },
			{ label: 'script', text: '<script>\n  \n</script>', badge: 'JS' },
			{ label: 'button', text: '<button type="button" class=""></button>', badge: 'HTML' },
			{ label: 'a (anchor)', text: '<a href="#" class=""></a>', badge: 'HTML' },
			{ label: 'img', text: '<img src="" alt="" loading="lazy">', badge: 'HTML' },
			{ label: 'h1', text: '<h1></h1>', badge: 'HTML' },
			{ label: 'h2', text: '<h2></h2>', badge: 'HTML' },
			{ label: 'h3', text: '<h3></h3>', badge: 'HTML' },
			{ label: 'p', text: '<p></p>', badge: 'HTML' },
			{ label: 'ul', text: '<ul>\n  <li></li>\n</ul>', badge: 'HTML' },
			{ label: 'span', text: '<span></span>', badge: 'HTML' },
			{ label: 'link (stylesheet)', text: '<link rel="stylesheet" href="">', badge: 'HTML' },
			{ label: 'meta', text: '<meta name="" content="">', badge: 'HTML' },
			{ label: 'noscript', text: '<noscript></noscript>', badge: 'HTML' }
		];
		var CSS_PROPS = [
			'display', 'position', 'top', 'right', 'bottom', 'left', 'inset', 'z-index',
			'width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
			'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
			'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
			'flex', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content', 'gap', 'row-gap', 'column-gap',
			'grid', 'grid-template-columns', 'grid-template-rows', 'grid-column',
			'background', 'background-color', 'background-image', 'background-size', 'background-position', 'background-repeat',
			'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing',
			'text-align', 'text-decoration', 'text-transform', 'white-space',
			'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color', 'border-width', 'border-style', 'border-radius',
			'box-shadow', 'box-sizing', 'opacity', 'overflow', 'overflow-x', 'overflow-y',
			'cursor', 'pointer-events', 'visibility', 'transition', 'transform', 'animation', 'object-fit', 'aspect-ratio', 'filter', 'backdrop-filter'
		];
		var CSS_PROP_VALUES = {
			'display': ['flex', 'grid', 'inline-flex', 'block', 'inline-block', 'none', 'contents'],
			'position': ['relative', 'absolute', 'fixed', 'sticky', 'static'],
			'flex-direction': ['row', 'column', 'row-reverse', 'column-reverse'],
			'flex-wrap': ['wrap', 'nowrap', 'wrap-reverse'],
			'justify-content': ['center', 'space-between', 'space-around', 'space-evenly', 'flex-start', 'flex-end'],
			'align-items': ['center', 'flex-start', 'flex-end', 'stretch', 'baseline'],
			'text-align': ['center', 'left', 'right', 'justify'],
			'text-transform': ['uppercase', 'lowercase', 'capitalize', 'none'],
			'text-decoration': ['none', 'underline', 'line-through'],
			'font-weight': ['400', '500', '600', '700', '800', 'bold', 'normal'],
			'cursor': ['pointer', 'default', 'not-allowed', 'text'],
			'overflow': ['hidden', 'auto', 'scroll', 'visible'],
			'box-sizing': ['border-box', 'content-box'],
			'object-fit': ['cover', 'contain', 'fill', 'scale-down'],
			'grid-template-columns': ['repeat(2, minmax(0, 1fr))', 'repeat(3, minmax(0, 1fr))', 'repeat(auto-fit, minmax(240px, 1fr))', '1fr']
		};
		var CSS_UNIVERSAL_VALUES = ['var(--brand-color)', 'var(--badge-color)', '!important', 'inherit', 'transparent', 'auto', 'none', '100%', '0 auto', 'linear-gradient(135deg, #ea580c, #f97316)', 'rgba(0, 0, 0, 0.08)'];
		var CSS_SELECTORS = [
			{ text: '#custom-direct-checkout-wrapper', badge: 'WC' },
			{ text: '.wcipc-offer-wrapper', badge: 'WC' },
			{ text: '.wcipc-offer-before-checkout', badge: 'WC' },
			{ text: '.wcipc-offer-after-checkout', badge: 'WC' },
			{ text: '.custom-product-selector', badge: 'WC' },
			{ text: '.product-options-list', badge: 'WC' },
			{ text: '.product-option-card', badge: 'WC' },
			{ text: '.product-option-card.is-selected', badge: 'WC' },
			{ text: '.product-option-badge', badge: 'WC' },
			{ text: '.product-option-title', badge: 'WC' },
			{ text: '.product-option-price', badge: 'WC' },
			{ text: '.woocommerce-billing-fields', badge: 'WC' },
			{ text: '.wcipc-upsell-selector', badge: 'WC' },
			{ text: '#order_review', badge: 'WC' },
			{ text: '#place_order', badge: 'WC' },
			{ text: '.wcipc-cod-before-submit', badge: 'WC' },
			{ text: '.wcipc-lp-section', badge: 'WC' },
			{ text: '.wcipc-lp-container', badge: 'WC' },
			{ text: '@media (max-width: 768px) {\n  \n}', badge: 'CSS' },
			{ text: '@media (min-width: 769px) {\n  \n}', badge: 'CSS' },
			{ text: ':hover', badge: 'CSS' },
			{ text: ':focus', badge: 'CSS' },
			{ text: '::before', badge: 'CSS' },
			{ text: '::after', badge: 'CSS' },
			{ text: ':root', badge: 'CSS' }
		];
		var JS_KEYWORDS_AND_GLOBALS = [
			{ text: 'const ', displayText: 'const', badge: 'JS' },
			{ text: 'let ', displayText: 'let', badge: 'JS' },
			{ text: 'var ', displayText: 'var', badge: 'JS' },
			{ text: 'function ', displayText: 'function', badge: 'JS' },
			{ text: 'async ', displayText: 'async', badge: 'JS' },
			{ text: 'await ', displayText: 'await', badge: 'JS' },
			{ text: 'return ', displayText: 'return', badge: 'JS' },
			{ text: 'if () {\n  \n}', displayText: 'if (...) { ... }', badge: 'JS' },
			{ text: 'else {\n  \n}', displayText: 'else { ... }', badge: 'JS' },
			{ text: 'for (let i = 0; i < len; i++) {\n  \n}', displayText: 'for (let i = 0; ...)', badge: 'JS' },
			{ text: 'try {\n  \n} catch (err) {\n  \n}', displayText: 'try { ... } catch', badge: 'JS' },
			{ text: 'document', badge: 'DOM' },
			{ text: 'window', badge: 'DOM' },
			{ text: 'console', badge: 'JS' },
			{ text: 'localStorage', badge: 'DOM' },
			{ text: 'sessionStorage', badge: 'DOM' },
			{ text: 'fetch', badge: 'DOM' },
			{ text: 'JSON', badge: 'JS' },
			{ text: 'Math', badge: 'JS' },
			{ text: 'Promise', badge: 'JS' },
			{ text: 'Intl', badge: 'JS' },
			{ text: 'setTimeout', badge: 'JS' },
			{ text: 'setInterval', badge: 'JS' },
			{ text: 'clearTimeout', badge: 'JS' },
			{ text: 'clearInterval', badge: 'JS' },
			{ text: 'jQuery', badge: 'JS' },
			{ text: 'fbq', badge: 'WC' },
			{ text: 'ttq', badge: 'WC' },
			{ text: 'dataLayer', badge: 'WC' },
			{ text: "document.addEventListener('DOMContentLoaded', function () {\n  \n});", displayText: 'DOMContentLoaded listener', badge: 'DOM' },
			{ text: 'jQuery(function ($) {\n  \n});', displayText: 'jQuery(function ($) { ... })', badge: 'JS' },
			{ text: "$(document.body).on('updated_checkout', function () {\n  \n});", displayText: 'wc: updated_checkout', badge: 'WC' },
			{ text: "$(document.body).on('checkout_place_order', function () {\n  \n});", displayText: 'wc: checkout_place_order', badge: 'WC' },
			{ text: "$(document.body).trigger('update_checkout');", displayText: 'wc: trigger update_checkout', badge: 'WC' }
		];
		var JS_MEMBER_MAP = {
			'document': ['querySelector', 'querySelectorAll', 'getElementById', 'getElementsByClassName', 'createElement', 'addEventListener', 'body', 'head', 'documentElement', 'cookie', 'title', 'readyState'],
			'window': ['addEventListener', 'location', 'scrollTo', 'scrollY', 'innerWidth', 'innerHeight', 'localStorage', 'sessionStorage', 'setTimeout', 'setInterval', 'fetch', 'jQuery', 'fbq', 'ttq', 'dataLayer'],
			'console': ['log', 'warn', 'error', 'info', 'table', 'dir'],
			'localStorage': ['getItem', 'setItem', 'removeItem', 'clear'],
			'sessionStorage': ['getItem', 'setItem', 'removeItem', 'clear'],
			'JSON': ['parse', 'stringify'],
			'Math': ['round', 'floor', 'ceil', 'max', 'min', 'abs', 'random'],
			'Array': ['from', 'isArray'],
			'Object': ['keys', 'values', 'entries', 'assign'],
			'ttq': ['track', 'page', 'identify', 'instance'],
			'jQuery': ['ajax', 'post', 'get', 'each', 'extend', 'trim'],
			'$': ['ajax', 'post', 'get', 'each', 'extend', 'trim']
		};
		var JS_COMMON_METHODS = [
			'addEventListener', 'removeEventListener', 'querySelector', 'querySelectorAll', 'closest',
			'classList', 'getAttribute', 'setAttribute', 'removeAttribute', 'hasAttribute',
			'innerHTML', 'textContent', 'innerText', 'value', 'checked', 'disabled', 'style',
			'focus', 'blur', 'click', 'scrollIntoView', 'appendChild', 'remove',
			'forEach', 'map', 'filter', 'find', 'some', 'every', 'includes', 'indexOf',
			'push', 'pop', 'slice', 'splice', 'split', 'join', 'trim', 'replace', 'toLowerCase', 'toUpperCase', 'length',
			'on', 'off', 'trigger', 'find', 'closest', 'addClass', 'removeClass', 'toggleClass', 'hasClass',
			'val', 'text', 'html', 'attr', 'prop', 'css', 'show', 'hide', 'slideToggle', 'fadeIn', 'fadeOut'
		];

		function renderHintItem(elt, data, cur) {
			var label = cur.displayText || cur.text || '';
			var lblSpan = document.createElement('span');
			lblSpan.className = 'wcipc-hint-label';
			lblSpan.textContent = label;
			elt.appendChild(lblSpan);

			if (cur.badge) {
				var badgeSpan = document.createElement('span');
				var bType = String(cur.badgeType || cur.badge || '').toLowerCase();
				badgeSpan.className = 'wcipc-hint-badge wcipc-hint-badge--' + bType;
				badgeSpan.textContent = cur.badge;
				elt.appendChild(badgeSpan);
			}
		}

		function detectCodeContext(cm, cursor) {
			var tok = cm.getTokenAt(cursor);
			if (CM && typeof CM.innerMode === 'function' && tok && tok.state) {
				try {
					var inner = CM.innerMode(cm.getMode(), tok.state);
					if (inner && inner.mode) {
						var mName = inner.mode.name || '';
						var hType = inner.mode.helperType || '';
						if (mName === 'css' || hType === 'css') return 'css';
						if (mName === 'javascript' || hType === 'javascript') return 'javascript';
					}
				} catch (e) {}
			}
			var startLine = Math.max(0, cursor.line - 80);
			var textBefore = cm.getRange({ line: startLine, ch: 0 }, cursor);
			var lineBefore = (cm.getLine(cursor.line) || '').slice(0, cursor.ch);
			var lastLt = textBefore.lastIndexOf('<');
			var lastGt = textBefore.lastIndexOf('>');
			if (lastLt > lastGt && /^<[a-zA-Z!/]/.test(textBefore.slice(lastLt))) {
				return 'html';
			}
			if (!/<[a-zA-Z!/]/.test(textBefore)) {
				var openBraces = (textBefore.match(/\{/g) || []).length;
				var closeBraces = (textBefore.match(/\}/g) || []).length;
				if (openBraces > closeBraces) {
					var beforeLastBrace = textBefore.slice(0, textBefore.lastIndexOf('{'));
					if (/\b(?:function|if|else|for|while|switch|try|catch|finally|const|let|var|return)\b[^;{}]*$|=>\s*$/.test(beforeLastBrace)) {
						return 'javascript';
					}
					return 'css';
				}
				if (/^\s*(?:\.|#|@media\b|@keyframes\b|:root\b)/.test(lineBefore)) {
					return 'css';
				}
				if (/\b(?:const|let|var|function|async|await|document|window|console|jQuery|localStorage|sessionStorage|setTimeout|setInterval|fetch)\b/.test(textBefore) || /\$\(/.test(textBefore) || /^\s*[a-zA-Z_$][\w$]*\.[a-zA-Z_$]*$/.test(lineBefore)) {
					return 'javascript';
				}
			}
			return 'html';
		}

		function collectNativeHints(helperFn, cm, options, badgeLabel, badgeType) {
			if (typeof helperFn !== 'function') return null;
			try {
				var res = helperFn(cm, options);
				if (!res || !Array.isArray(res.list) || !res.list.length) return null;
				var items = [];
				for (var i = 0; i < res.list.length; i++) {
					var raw = res.list[i];
					var txt = (typeof raw === 'string') ? raw : (raw && raw.text ? raw.text : '');
					if (!txt) continue;
					items.push({
						text: txt,
						displayText: (raw && raw.displayText) ? raw.displayText : txt,
						badge: badgeLabel,
						badgeType: badgeType,
						from: (raw && raw.from) ? raw.from : res.from,
						to: (raw && raw.to) ? raw.to : res.to,
						render: renderHintItem
					});
				}
				return { list: items, from: res.from, to: res.to };
			} catch (e) {
				return null;
			}
		}

		function buildMergedHintResult(prefix, fromPos, toPos, customItems, nativeRes, cm, options, includeAnyword) {
			var pLower = String(prefix || '').toLowerCase();
			var seen = {};
			var startsWith = [];
			var contains = [];

			function addCandidate(item) {
				var txt = item && item.text ? String(item.text) : '';
				if (!txt || seen[txt]) return;
				var cmp = String(item.displayText || txt).toLowerCase();
				if (pLower && cmp.indexOf(pLower) === -1 && txt.toLowerCase().indexOf(pLower) === -1) {
					return;
				}
				seen[txt] = true;
				var entry = {
					text: txt,
					displayText: item.displayText || txt,
					badge: item.badge || '',
					badgeType: item.badgeType || item.badge || '',
					from: fromPos,
					to: toPos,
					render: renderHintItem
				};
				if (typeof item.hint === 'function') {
					entry.hint = item.hint;
				}
				if (!pLower || cmp.indexOf(pLower) === 0 || txt.toLowerCase().indexOf(pLower) === 0) {
					startsWith.push(entry);
				} else {
					contains.push(entry);
				}
			}

			for (var i = 0; i < customItems.length; i++) {
				addCandidate(customItems[i]);
			}
			if (nativeRes && Array.isArray(nativeRes.list)) {
				for (var j = 0; j < nativeRes.list.length; j++) {
					var nItem = nativeRes.list[j];
					var nFrom = nItem.from || nativeRes.from;
					if (nFrom && fromPos && (nFrom.line !== fromPos.line || nFrom.ch !== fromPos.ch)) {
						continue;
					}
					addCandidate(nItem);
				}
			}
			if (includeAnyword && pLower.length >= 2 && CM && CM.hint && typeof CM.hint.anyword === 'function') {
				var anyRes = collectNativeHints(CM.hint.anyword, cm, $.extend({}, options, { word: /[\w$-]+/ }), 'WORD', 'word');
				if (anyRes && anyRes.list) {
					for (var k = 0; k < anyRes.list.length; k++) {
						if (anyRes.list[k].text !== prefix) {
							addCandidate(anyRes.list[k]);
						}
					}
				}
			}

			var combined = startsWith.concat(contains).slice(0, 45);
			return {
				list: combined,
				from: (nativeRes && nativeRes.from && !combined.length) ? nativeRes.from : fromPos,
				to: toPos
			};
		}

		function smartCodeHint(cm, options) {
			var cursor = cm.getCursor();
			var line = cm.getLine(cursor.line) || '';
			var lineBefore = line.slice(0, cursor.ch);
			var ctx = detectCodeContext(cm, cursor);
			var Pos = (CM && CM.Pos) ? CM.Pos : function (l, c) { return { line: l, ch: c }; };

			if (ctx === 'css') {
				var nativeCss = (CM && CM.hint) ? collectNativeHints(CM.hint.css, cm, options, 'CSS', 'css') : null;
				var textBefore = cm.getRange({ line: Math.max(0, cursor.line - 80), ch: 0 }, cursor);
				var openB = (textBefore.match(/\{/g) || []).length;
				var closeB = (textBefore.match(/\}/g) || []).length;
				var insideRule = openB > closeB;

				if (insideRule) {
					var declSlice = lineBefore.slice(Math.max(lineBefore.lastIndexOf('{'), lineBefore.lastIndexOf(';')) + 1);
					var valMatch = declSlice.match(/([a-zA-Z-]+)\s*:\s*([^;{}]*)$/);
					if (valMatch) {
						var propName = valMatch[1].toLowerCase();
						var valTail = valMatch[2].match(/([a-zA-Z0-9_#%()-]*)$/);
						var valPrefix = valTail ? valTail[1] : '';
						var vFrom = Pos(cursor.line, cursor.ch - valPrefix.length);
						var customVals = [];
						var specific = CSS_PROP_VALUES[propName] || [];
						for (var vi = 0; vi < specific.length; vi++) {
							customVals.push({ text: specific[vi], badge: 'VAL', badgeType: 'val' });
						}
						for (var ui = 0; ui < CSS_UNIVERSAL_VALUES.length; ui++) {
							customVals.push({ text: CSS_UNIVERSAL_VALUES[ui], badge: 'VAL', badgeType: 'val' });
						}
						return buildMergedHintResult(valPrefix, vFrom, cursor, customVals, nativeCss, cm, options, true);
					}
					var propMatch = declSlice.match(/([a-zA-Z-]*)$/);
					var propPrefix = propMatch ? propMatch[1] : '';
					var pFrom = Pos(cursor.line, cursor.ch - propPrefix.length);
					var customProps = [];
					for (var pi = 0; pi < CSS_PROPS.length; pi++) {
						customProps.push({ text: CSS_PROPS[pi], badge: 'CSS', badgeType: 'css' });
					}
					return buildMergedHintResult(propPrefix, pFrom, cursor, customProps, nativeCss, cm, options, false);
				}

				var selMatch = lineBefore.match(/([.#@:a-zA-Z0-9_-]*)$/);
				var selPrefix = selMatch ? selMatch[1] : '';
				var sFrom = Pos(cursor.line, cursor.ch - selPrefix.length);
				var cssSelList = CSS_SELECTORS.slice();
				var cssCustomId = String($('#wcipc_checkout_form_id').val() || '').trim().replace(/^#+/, '').replace(/[^A-Za-z0-9_-]/g, '');
				if (cssCustomId) {
					cssSelList.unshift({ text: '#' + cssCustomId, badge: 'WC' });
				}
				return buildMergedHintResult(selPrefix, sFrom, cursor, cssSelList, nativeCss, cm, options, true);
			}

			if (ctx === 'javascript') {
				var nativeJs = (CM && CM.hint) ? collectNativeHints(CM.hint.javascript, cm, options, 'JS', 'js') : null;
				var dotMatch = lineBefore.match(/\b([a-zA-Z_$][\w$]*)\.([a-zA-Z_$][\w$]*)?$/);
				if (dotMatch) {
					var objName = dotMatch[1];
					var memPrefix = dotMatch[2] || '';
					var mFrom = Pos(cursor.line, cursor.ch - memPrefix.length);
					var memItems = [];
					var mapped = JS_MEMBER_MAP[objName] || [];
					for (var mi = 0; mi < mapped.length; mi++) {
						memItems.push({ text: mapped[mi], badge: 'DOM', badgeType: 'dom' });
					}
					for (var ci = 0; ci < JS_COMMON_METHODS.length; ci++) {
						memItems.push({ text: JS_COMMON_METHODS[ci], badge: 'JS', badgeType: 'js' });
					}
					return buildMergedHintResult(memPrefix, mFrom, cursor, memItems, nativeJs, cm, options, true);
				}
				var idMatch = lineBefore.match(/([a-zA-Z_$][\w$]*)$/);
				var idPrefix = idMatch ? idMatch[1] : '';
				var jFrom = Pos(cursor.line, cursor.ch - idPrefix.length);
				return buildMergedHintResult(idPrefix, jFrom, cursor, JS_KEYWORDS_AND_GLOBALS, nativeJs, cm, options, true);
			}

			// HTML context
			var nativeHtml = (CM && CM.hint) ? collectNativeHints(CM.hint.html, cm, options, 'HTML', 'html') : null;
			var htmlBefore = cm.getRange({ line: Math.max(0, cursor.line - 25), ch: 0 }, cursor);
			var lastTagOpen = htmlBefore.lastIndexOf('<');
			var lastTagClose = htmlBefore.lastIndexOf('>');
			var insideOpenTag = (lastTagOpen > lastTagClose && /^<[a-zA-Z!/]/.test(htmlBefore.slice(lastTagOpen)));

			if (insideOpenTag) {
				var closeMatch = lineBefore.match(/<\/([a-zA-Z0-9-]*)$/);
				if (closeMatch) {
					if (nativeHtml && nativeHtml.list && nativeHtml.list.length) {
						return nativeHtml;
					}
					var cPrefix = closeMatch[1] || '';
					var cFrom = Pos(cursor.line, cursor.ch - cPrefix.length);
					var closeItems = HTML_TAGS.map(function (t) { return { text: t + '>', displayText: '</' + t + '>', badge: 'HTML', badgeType: 'html' }; });
					return buildMergedHintResult(cPrefix, cFrom, cursor, closeItems, null, cm, options, false);
				}

				var tagStartMatch = lineBefore.match(/<([a-zA-Z][a-zA-Z0-9-]*)$|<$/);
				if (tagStartMatch) {
					var tPrefix = tagStartMatch[1] || '';
					var tFrom = Pos(cursor.line, cursor.ch - tPrefix.length);
					var tagItems = HTML_TAGS.map(function (t) { return { text: t, badge: 'HTML', badgeType: 'html' }; });
					return buildMergedHintResult(tPrefix, tFrom, cursor, tagItems, nativeHtml, cm, options, false);
				}

				var attrValMatch = lineBefore.match(/\b([a-zA-Z-]+)\s*=\s*["']([^"']*)$/);
				if (attrValMatch) {
					var attrName = attrValMatch[1].toLowerCase();
					var valSoFar = attrValMatch[2] || '';
					var wordTail = valSoFar.match(/([a-zA-Z0-9_#-]*)$/);
					var avPrefix = wordTail ? wordTail[1] : '';
					var avFrom = Pos(cursor.line, cursor.ch - avPrefix.length);
					var avList = (HTML_ATTR_VALUES[attrName] || []).slice();
					var customFormId = String($('#wcipc_checkout_form_id').val() || '').trim().replace(/^#+/, '').replace(/[^A-Za-z0-9_-]/g, '');
					if (customFormId) {
						if (attrName === 'id' && avList.indexOf(customFormId) === -1) {
							avList.unshift(customFormId);
						} else if (attrName === 'href' && avList.indexOf('#' + customFormId) === -1) {
							avList.unshift('#' + customFormId);
						}
					}
					var avItems = avList.map(function (v) {
						return { text: v, badge: attrName === 'class' ? 'WC' : 'VAL', badgeType: attrName === 'class' ? 'wc' : 'val' };
					});
					return buildMergedHintResult(avPrefix, avFrom, cursor, avItems, nativeHtml, cm, options, true);
				}

				var attrMatch = lineBefore.match(/\s([a-zA-Z0-9:-]*)$/);
				var aPrefix = attrMatch ? attrMatch[1] : '';
				var aFrom = Pos(cursor.line, cursor.ch - aPrefix.length);
				var attrItems = HTML_ATTRS.map(function (a) {
					return {
						text: a + '=""',
						displayText: a,
						badge: 'ATTR',
						badgeType: 'attr',
						hint: function (editor, data, completion) {
							editor.replaceRange(completion.text, completion.from || data.from, completion.to || data.to, 'complete');
							var curPos = editor.getCursor();
							editor.setCursor({ line: curPos.line, ch: Math.max(0, curPos.ch - 1) });
						}
					};
				});
				return buildMergedHintResult(aPrefix, aFrom, cursor, attrItems, nativeHtml, cm, options, false);
			}

			var wordMatch = lineBefore.match(/([a-zA-Z][a-zA-Z0-9-]*)$/);
			var barePrefix = wordMatch ? wordMatch[1] : '';
			var bFrom = Pos(cursor.line, cursor.ch - barePrefix.length);
			var snipItems = HTML_SNIPPETS.map(function (s) {
				return { text: s.text, displayText: s.label, badge: s.badge || 'HTML', badgeType: String(s.badge || 'html').toLowerCase() };
			});
			return buildMergedHintResult(barePrefix, bFrom, cursor, snipItems, null, cm, options, true);
		}

		function shouldAutoTriggerHint(cm, ch) {
			var cursor = cm.getCursor();
			var lineBefore = (cm.getLine(cursor.line) || '').slice(0, cursor.ch);
			var ctx = detectCodeContext(cm, cursor);

			if (ch === '<' || (ch === '/' && /<\/$/.test(lineBefore))) {
				return true;
			}
			if (ctx === 'css') {
				if (ch === '.' || ch === '#' || ch === '@' || ch === ':') return true;
				if (ch === ' ' && /:\s$/.test(lineBefore)) return true;
				return /[a-zA-Z-]{1,}$/.test(lineBefore);
			}
			if (ctx === 'javascript') {
				if (ch === '.') return true;
				if (/\.[a-zA-Z_$]*$/.test(lineBefore)) return true;
				return /[a-zA-Z_$][\w$]+$/.test(lineBefore);
			}
			// HTML context
			var htmlBefore = cm.getRange({ line: Math.max(0, cursor.line - 25), ch: 0 }, cursor);
			var lastLt = htmlBefore.lastIndexOf('<');
			var lastGt = htmlBefore.lastIndexOf('>');
			if (lastLt > lastGt && /^<[a-zA-Z!/]/.test(htmlBefore.slice(lastLt))) {
				return /[a-zA-Z0-9_="'\/#-]$/.test(ch);
			}
			return /[a-zA-Z]{2,}$/.test(lineBefore);
		}

		function triggerSmartHint(cm, isManual) {
			if (!cm || cm.getOption('readOnly') || typeof cm.showHint !== 'function') return;
			if (!isManual) {
				var previewRes = smartCodeHint(cm, {});
				if (!previewRes || !previewRes.list || !previewRes.list.length) return;
				var cur = cm.getCursor();
				var curWord = cm.getRange(previewRes.from || cur, previewRes.to || cur);
				if (previewRes.list.length === 1 && previewRes.list[0].text === curWord) {
					return;
				}
			}
			cm.showHint({
				hint: smartCodeHint,
				completeSingle: false,
				alignWithWord: true,
				closeOnUnfocus: true
			});
		}

		function getIdeValue(fieldId) {
			if (csEditors[fieldId]) {
				return String(csEditors[fieldId].getValue() || '');
			}
			var $ta = $('#' + fieldId);
			return $ta.length ? String($ta.val() || '') : '';
		}

		function getIdeLimits(fieldId) {
			var $win = $('.wcipc-ide-window[data-editor-id="' + fieldId + '"]').first();
			var maxBytes = parseInt($win.attr('data-max-bytes'), 10);
			if (!maxBytes || isNaN(maxBytes)) maxBytes = 102400;
			var maxKb = parseInt($win.attr('data-max-kb'), 10);
			if (!maxKb || isNaN(maxKb)) maxKb = Math.round(maxBytes / 1024);
			return { maxBytes: maxBytes, maxKb: maxKb };
		}

		function updateIdeStatusbar(fieldId) {
			var val = getIdeValue(fieldId);
			var lineCount = val === '' ? 1 : val.split('\n').length;
			var bytes = val.length;
			if (typeof Blob !== 'undefined') {
				try { bytes = new Blob([val]).size; } catch (e) {}
			}
			var kb = (bytes / 1024).toFixed(1);
			var limits = getIdeLimits(fieldId);

			$('[data-status-lines="' + fieldId + '"]').text(lineCount + (lineCount === 1 ? ' line' : ' lines'));
			$('[data-status-size="' + fieldId + '"]')
				.text(kb + ' KB / ' + limits.maxKb + ' KB')
				.toggleClass('is-warn', bytes > Math.round(limits.maxBytes * 0.8));

			var $collapseStatus = $('[data-collapse-status="' + fieldId + '"]');
			if ($collapseStatus.length) {
				var hasCode = val.trim() !== '';
				$collapseStatus
					.toggleClass('is-has-code', hasCode)
					.text(hasCode ? ('Code Added · ' + kb + ' KB') : 'Empty');
			}

			if (csEditors[fieldId]) {
				var cur = csEditors[fieldId].getCursor();
				if (cur) {
					$('[data-status-cursor="' + fieldId + '"]').text('Ln ' + (cur.line + 1) + ', Col ' + (cur.ch + 1));
				}
			}

			var $ruleCard = $('.wcipc-ide-window[data-editor-id="' + fieldId + '"]').closest('.wcipc-cs-rule-card');
			if ($ruleCard.length) {
				syncCsRuleSummary($ruleCard);
			}
		}

		var WCIPC_VOID_HTML_TAGS = {
			area: 1, base: 1, br: 1, col: 1, embed: 1, hr: 1, img: 1,
			input: 1, link: 1, meta: 1, param: 1, source: 1, track: 1, wbr: 1
		};

		function getTagFoldKind(tagLower) {
			if (tagLower === 'style') return 'css';
			if (tagLower === 'script') return 'js';
			if (
				tagLower === 'section' ||
				tagLower === 'header' ||
				tagLower === 'footer' ||
				tagLower === 'main' ||
				tagLower === 'article' ||
				tagLower === 'aside' ||
				tagLower === 'nav'
			) {
				return 'section';
			}
			return 'html';
		}

		function findOpeningTagEnd(cm, startLine, openBracketCh) {
			var lineCount = cm.lineCount();
			var maxLine = Math.min(lineCount - 1, startLine + 40);
			var quote = '';
			var lastNonSpace = '';

			for (var l = startLine; l <= maxLine; l++) {
				var text = cm.getLine(l);
				if (typeof text !== 'string') continue;
				var startC = (l === startLine) ? (openBracketCh + 1) : 0;
				for (var c = startC; c < text.length; c++) {
					var ch = text.charAt(c);
					if (quote) {
						if (ch === '\\') {
							c++;
							continue;
						}
						if (ch === quote) {
							quote = '';
							lastNonSpace = ch;
						}
						continue;
					}
					if (ch === '\'' || ch === '"') {
						quote = ch;
						lastNonSpace = ch;
						continue;
					}
					if (ch === '>') {
						return {
							line: l,
							ch: c,
							selfClosing: (lastNonSpace === '/')
						};
					}
					if (/\S/.test(ch)) {
						lastNonSpace = ch;
					}
				}
			}
			return null;
		}

		function findTagFoldRange(cm, lineNo) {
			var lineText = cm.getLine(lineNo);
			if (typeof lineText !== 'string' || !lineText.length) return null;
			var lineCount = cm.lineCount();

			// Multi-line HTML comment <!-- ... -->
			var htmlComMatch = lineText.match(/^(\s*)<!--/);
			if (htmlComMatch) {
				var hcStart = htmlComMatch[1].length + 4;
				for (var hl = lineNo; hl < lineCount; hl++) {
					var hText = cm.getLine(hl);
					var hIdx = hText.indexOf('-->', (hl === lineNo) ? hcStart : 0);
					if (hIdx !== -1) {
						if (hl <= lineNo) return null;
						return {
							from: { line: lineNo, ch: hcStart },
							to: { line: hl, ch: hIdx },
							startLine: lineNo,
							kind: 'comment',
							label: '<!-- -->',
							hiddenLines: hl - lineNo
						};
					}
				}
				return null;
			}

			// Multi-line CSS/JS block comment /* ... */
			var blockComMatch = lineText.match(/^(\s*)\/\*/);
			if (blockComMatch) {
				var bcStart = blockComMatch[1].length + 2;
				for (var bl = lineNo; bl < lineCount; bl++) {
					var bText = cm.getLine(bl);
					var bIdx = bText.indexOf('*/', (bl === lineNo) ? bcStart : 0);
					if (bIdx !== -1) {
						if (bl <= lineNo) return null;
						return {
							from: { line: lineNo, ch: bcStart },
							to: { line: bl, ch: bIdx },
							startLine: lineNo,
							kind: 'comment',
							label: '/* */',
							hiddenLines: bl - lineNo
						};
					}
				}
				return null;
			}

			// Opening HTML/XML tag <tagName...>
			var tagMatch = lineText.match(/^(\s*)<([A-Za-z][A-Za-z0-9:-]*)(?=[\s\/>]|$)/);
			if (!tagMatch) return null;

			var indentLen = tagMatch[1].length;
			var tagName = tagMatch[2];
			var tagLower = tagName.toLowerCase();

			var modeName = '';
			try {
				var modeObj = cm.getModeAt({ line: lineNo, ch: indentLen + 1 });
				modeName = modeObj && modeObj.name ? String(modeObj.name) : '';
			} catch (e) {}

			if ((modeName === 'javascript' || modeName === 'css') && tagLower !== 'script' && tagLower !== 'style') {
				return null;
			}
			if (WCIPC_VOID_HTML_TAGS[tagLower]) {
				return null;
			}

			var openEnd = findOpeningTagEnd(cm, lineNo, indentLen);
			if (!openEnd || openEnd.selfClosing) {
				return null;
			}

			var fromCh = (openEnd.line === lineNo) ? (openEnd.ch + 1) : (indentLen + 1 + tagName.length);

			// Raw text HTML containers (<style> and <script>) do not nest and match their closing tag strictly
			if (tagLower === 'style' || tagLower === 'script') {
				var rawCloseRe = new RegExp('<' + '/' + tagLower + '\\s*>', 'i');
				for (var rl = openEnd.line; rl < lineCount; rl++) {
					var rLine = cm.getLine(rl);
					var rStart = (rl === openEnd.line) ? (openEnd.ch + 1) : 0;
					var rSlice = rStart ? rLine.slice(rStart) : rLine;
					var rm = rawCloseRe.exec(rSlice);
					if (rm) {
						if (rl <= lineNo) return null;
						return {
							from: { line: lineNo, ch: fromCh },
							to: { line: rl, ch: rStart + rm.index },
							startLine: lineNo,
							kind: getTagFoldKind(tagLower),
							label: '<' + tagLower + '>',
							hiddenLines: rl - lineNo
						};
					}
				}
				return null;
			}

			// Nested HTML tags: track depth while skipping HTML comments, <style>, and <script> contents
			var depth = 1;
			var inHtmlComment = false;
			var inStyle = false;
			var inScript = false;
			var openTagRe = /^([A-Za-z][A-Za-z0-9:-]*)(?=[\s\/>]|$)/;
			var closeTagRe = /^\/([A-Za-z][A-Za-z0-9:-]*)\s*>/;

			for (var l = openEnd.line; l < lineCount; l++) {
				var text = cm.getLine(l);
				var pos = (l === openEnd.line) ? (openEnd.ch + 1) : 0;
				var len = text.length;

				while (pos < len) {
					if (inHtmlComment) {
						var comEnd = text.indexOf('-->', pos);
						if (comEnd === -1) { pos = len; break; }
						inHtmlComment = false;
						pos = comEnd + 3;
						continue;
					}
					if (inStyle) {
						var stMatch = /<\/style\s*>/i.exec(text.slice(pos));
						if (!stMatch) { pos = len; break; }
						inStyle = false;
						pos = pos + stMatch.index + stMatch[0].length;
						continue;
					}
					if (inScript) {
						var scMatch = /<\/script\s*>/i.exec(text.slice(pos));
						if (!scMatch) { pos = len; break; }
						inScript = false;
						pos = pos + scMatch.index + scMatch[0].length;
						continue;
					}

					var lt = text.indexOf('<', pos);
					if (lt === -1) break;

					if (text.substr(lt, 4) === '<!--') {
						inHtmlComment = true;
						pos = lt + 4;
						continue;
					}

					var rest = text.slice(lt + 1);
					var cmClose = closeTagRe.exec(rest);
					if (cmClose) {
						if (cmClose[1].toLowerCase() === tagLower) {
							depth--;
							if (depth === 0) {
								if (l <= lineNo) return null;
								return {
									from: { line: lineNo, ch: fromCh },
									to: { line: l, ch: lt },
									startLine: lineNo,
									kind: getTagFoldKind(tagLower),
									label: '<' + tagLower + '>',
									hiddenLines: l - lineNo
								};
							}
						}
						pos = lt + 1 + cmClose[0].length;
						continue;
					}

					var cmOpen = openTagRe.exec(rest);
					if (cmOpen) {
						var innerTag = cmOpen[1].toLowerCase();
						var innerEnd = findOpeningTagEnd(cm, l, lt);
						if (innerEnd) {
							if (!innerEnd.selfClosing) {
								if (innerTag === 'style') {
									inStyle = true;
								} else if (innerTag === 'script') {
									inScript = true;
								} else if (innerTag === tagLower && !WCIPC_VOID_HTML_TAGS[innerTag]) {
									depth++;
								}
							}
							if (innerEnd.line > l) {
								l = innerEnd.line;
								text = cm.getLine(l);
								len = text.length;
							}
							pos = innerEnd.ch + 1;
							continue;
						}
					}

					pos = lt + 1;
				}
			}
			return null;
		}

		function findBraceFoldRange(cm, lineNo) {
			var lineText = cm.getLine(lineNo);
			if (typeof lineText !== 'string' || lineText.indexOf('{') === -1) return null;

			var stack = [];
			var quote = '';
			var inComment = false;

			for (var c = 0; c < lineText.length; c++) {
				var ch = lineText.charAt(c);
				var next = lineText.charAt(c + 1);
				if (inComment) {
					if (ch === '*' && next === '/') {
						inComment = false;
						c++;
					}
					continue;
				}
				if (quote) {
					if (ch === '\\') { c++; continue; }
					if (ch === quote) quote = '';
					continue;
				}
				if (ch === '/' && next === '*') {
					inComment = true;
					c++;
					continue;
				}
				if (ch === '/' && next === '/') {
					break;
				}
				if (ch === '\'' || ch === '"' || ch === '`') {
					quote = ch;
					continue;
				}
				if (ch === '{') {
					stack.push(c);
				} else if (ch === '}' && stack.length) {
					stack.pop();
				}
			}

			if (!stack.length) return null;
			var openCh = stack[0];

			var modeName = '';
			try {
				var mObj = cm.getModeAt({ line: lineNo, ch: openCh + 1 });
				modeName = mObj && mObj.name ? String(mObj.name) : '';
			} catch (e) {}
			if (modeName !== 'css' && modeName !== 'javascript') {
				return null;
			}

			var depth = stack.length;
			var lineCount = cm.lineCount();
			if (quote !== '`') quote = '';

			for (var l = lineNo + 1; l < lineCount; l++) {
				var text = cm.getLine(l);
				if (typeof text !== 'string') continue;
				for (var j = 0; j < text.length; j++) {
					var cur = text.charAt(j);
					var nxt = text.charAt(j + 1);
					if (inComment) {
						if (cur === '*' && nxt === '/') {
							inComment = false;
							j++;
						}
						continue;
					}
					if (quote) {
						if (cur === '\\') { j++; continue; }
						if (cur === quote) quote = '';
						continue;
					}
					if (cur === '/' && nxt === '*') {
						inComment = true;
						j++;
						continue;
					}
					if (cur === '/' && nxt === '/') {
						break;
					}
					if (cur === '\'' || cur === '"' || cur === '`') {
						quote = cur;
						continue;
					}
					if (cur === '{') {
						depth++;
					} else if (cur === '}') {
						depth--;
						if (depth === 0) {
							return {
								from: { line: lineNo, ch: openCh + 1 },
								to: { line: l, ch: j },
								startLine: lineNo,
								kind: 'brace',
								label: '{ }',
								hiddenLines: l - lineNo
							};
						}
					}
				}
				if (quote !== '`') quote = '';
			}
			return null;
		}

		function smartFoldRange(cm, lineNo) {
			return findTagFoldRange(cm, lineNo) || findBraceFoldRange(cm, lineNo);
		}

		function findFoldMarksOnLine(cm, lineNo) {
			var marks = getAllFoldMarks(cm);
			var out = [];
			for (var i = 0; i < marks.length; i++) {
				var m = marks[i];
				var pos = m.find();
				if (pos && pos.from && pos.from.line === lineNo) {
					out.push(m);
				}
			}
			return out;
		}

		function getAllFoldMarks(cm) {
			var marks = cm.getAllMarks();
			var out = [];
			for (var i = 0; i < marks.length; i++) {
				if (marks[i] && marks[i].__wcipcFold) {
					out.push(marks[i]);
				}
			}
			return out;
		}

		function syncFoldButtonState(cm) {
			var fid = cm && cm._wcipcFieldId ? String(cm._wcipcFieldId) : '';
			if (!fid) return;
			var hasFolded = getAllFoldMarks(cm).length > 0;
			var $btn = $('.wcipc-cs-fold-all-btn[data-target="' + fid + '"]');
			if ($btn.length) {
				$btn.toggleClass('is-active', hasFolded);
				$btn.find('span').text(hasFolded ? 'Unfold' : 'Fold');
			}
		}

		function syncMinimapViewport(cm) {
			if (!cm || !cm._wcipcFieldId) return;
			var $minimap = $('.wcipc-ide-minimap[data-minimap-for="' + cm._wcipcFieldId + '"]');
			if (!$minimap.length || !$minimap.is(':visible')) return;
			var vpEl = $minimap.get(0).querySelector('.wcipc-ide-minimap-viewport');
			var metrics = cm._wcipcMinimapMetrics;
			var info = cm.getScrollInfo();
			if (!vpEl || !metrics || !info) return;

			var scrollH = Math.max(1, info.height);
			var clientH = Math.max(1, info.clientHeight);
			var scrollTop = Math.max(0, info.top);

			if (scrollH <= clientH + 2) {
				vpEl.style.top = '0px';
				vpEl.style.height = Math.min(metrics.canvasH, Math.max(26, Math.round(metrics.renderedH))) + 'px';
				return;
			}

			var trackH = Math.max(1, metrics.renderedH);
			var vpH = Math.max(20, Math.round((clientH / scrollH) * trackH));
			var maxTop = Math.max(0, trackH - vpH);
			var vpTop = Math.min(maxTop, Math.max(0, Math.round((scrollTop / scrollH) * trackH)));
			vpEl.style.top = vpTop + 'px';
			vpEl.style.height = vpH + 'px';
		}

		function refreshIdeMinimap(cm) {
			if (!cm || !cm._wcipcFieldId) return;
			var fid = String(cm._wcipcFieldId);
			var $minimap = $('.wcipc-ide-minimap[data-minimap-for="' + fid + '"]');
			if (!$minimap.length || !$minimap.is(':visible')) return;

			var minimapEl = $minimap.get(0);
			var canvas = minimapEl.querySelector('.wcipc-ide-minimap-canvas');
			if (!canvas) return;

			var w = minimapEl.clientWidth || 80;
			var h = minimapEl.clientHeight || 300;
			if (w < 10 || h < 10) return;

			var dpr = Math.min(window.devicePixelRatio || 1, 2);
			var targetW = Math.round(w * dpr);
			var targetH = Math.round(h * dpr);
			if (canvas.width !== targetW || canvas.height !== targetH) {
				canvas.width = targetW;
				canvas.height = targetH;
			}
			canvas.style.width = '';
			canvas.style.height = '';

			var ctx = canvas.getContext('2d');
			if (!ctx) return;
			ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
			ctx.clearRect(0, 0, w, h);

			var isLight = $minimap.closest('.wcipc-ide-window').hasClass('is-light-theme');
			var palette = isLight ? {
				foldSection: '#ea580c',
				foldCss: '#0284c7',
				foldJs: '#7c3aed',
				foldHtml: '#0d9488',
				foldBrace: '#4f46e5',
				foldComment: '#64748b',
				comment: 'rgba(100, 116, 139, 0.35)',
				css: 'rgba(2, 132, 199, 0.54)',
				js: 'rgba(124, 58, 237, 0.54)',
				section: 'rgba(234, 88, 12, 0.72)',
				tag: 'rgba(225, 29, 72, 0.56)',
				text: 'rgba(51, 65, 85, 0.38)'
			} : {
				foldSection: '#fb923c',
				foldCss: '#38bdf8',
				foldJs: '#c084fc',
				foldHtml: '#2dd4bf',
				foldBrace: '#818cf8',
				foldComment: '#94a3b8',
				comment: 'rgba(148, 163, 184, 0.34)',
				css: 'rgba(56, 189, 248, 0.54)',
				js: 'rgba(192, 132, 252, 0.54)',
				section: 'rgba(251, 146, 60, 0.72)',
				tag: 'rgba(248, 113, 113, 0.62)',
				text: 'rgba(226, 232, 240, 0.38)'
			};

			// Build map of collapsed lines so minimap accurately mirrors scrollable content
			var hiddenLineMap = {};
			var foldStartKind = {};
			var foldMarks = getAllFoldMarks(cm);
			for (var m = 0; m < foldMarks.length; m++) {
				var fPos = foldMarks[m].find();
				if (fPos && fPos.from && fPos.to && fPos.to.line > fPos.from.line) {
					foldStartKind[fPos.from.line] = foldMarks[m].__wcipcFoldKind || 'html';
					for (var hl = fPos.from.line + 1; hl <= fPos.to.line; hl++) {
						hiddenLineMap[hl] = true;
					}
				}
			}

			var rootMode = '';
			try {
				var rm = cm.getMode();
				rootMode = rm && rm.name ? String(rm.name) : '';
			} catch (e) {}

			var lineCount = cm.lineCount();
			var visibleEntries = [];
			var inStyle = (rootMode === 'css');
			var inScript = (rootMode === 'javascript');
			var inHtmlComment = false;
			var inBlockComment = false;

			for (var l = 0; l < lineCount; l++) {
				var lineStr = cm.getLine(l) || '';
				var trimmed = lineStr.replace(/^\s+/, '');
				var lineCtx = 'html';

				if (inHtmlComment || /^<!--/.test(trimmed)) {
					lineCtx = 'comment';
					if (trimmed.indexOf('-->') === -1) inHtmlComment = true;
					else inHtmlComment = false;
				} else if (inBlockComment || /^\/\*/.test(trimmed)) {
					lineCtx = 'comment';
					if (trimmed.indexOf('*/') === -1) inBlockComment = true;
					else inBlockComment = false;
				} else if (/^\/\//.test(trimmed)) {
					lineCtx = 'comment';
				} else if (/^<style\b/i.test(trimmed)) {
					lineCtx = 'css';
					if (!/<\/style\s*>/i.test(trimmed)) inStyle = true;
				} else if (/^<\/style\s*>/i.test(trimmed)) {
					lineCtx = 'css';
					inStyle = false;
				} else if (/^<script\b/i.test(trimmed)) {
					lineCtx = 'js';
					if (!/<\/script\s*>/i.test(trimmed)) inScript = true;
				} else if (/^<\/script\s*>/i.test(trimmed)) {
					lineCtx = 'js';
					inScript = false;
				} else if (inStyle) {
					lineCtx = 'css';
				} else if (inScript) {
					lineCtx = 'js';
				} else if (/^<(?:section|header|footer|main|article|aside|nav)\b/i.test(trimmed)) {
					lineCtx = 'section';
				} else if (/^<\/?[A-Za-z]/.test(trimmed)) {
					lineCtx = 'tag';
				} else {
					lineCtx = 'text';
				}

				if (!hiddenLineMap[l]) {
					visibleEntries.push({
						text: lineStr,
						trimmed: trimmed,
						ctx: lineCtx,
						foldKind: foldStartKind[l] || ''
					});
				}
			}

			var total = Math.max(1, visibleEntries.length);
			var padTop = 6;
			var padBottom = 6;
			var usableH = Math.max(20, h - padTop - padBottom);
			var maxUnscaledStep = 4;
			var fitsAll = (total * maxUnscaledStep) <= usableH;
			var rowStep = fitsAll ? maxUnscaledStep : (usableH / total);
			var barH = fitsAll ? 2 : Math.max(1.2, Math.min(2.4, rowStep * 0.65));
			var renderedH = fitsAll ? Math.min(h, padTop + (total * maxUnscaledStep) + padBottom) : h;

			cm._wcipcMinimapMetrics = {
				total: total,
				padTop: padTop,
				renderedH: renderedH,
				canvasH: h
			};

			var sampleStep = (total > usableH * 1.5) ? (total / (usableH * 1.5)) : 1;
			for (var idx = 0; idx < total; idx += sampleStep) {
				var i = Math.floor(idx);
				var item = visibleEntries[i];
				if (!item) continue;

				var y = padTop + (i * rowStep);
				if (y > h - padBottom) break;

				if (item.foldKind) {
					var foldColor = palette.foldHtml;
					if (item.foldKind === 'section') foldColor = palette.foldSection;
					else if (item.foldKind === 'css') foldColor = palette.foldCss;
					else if (item.foldKind === 'js') foldColor = palette.foldJs;
					else if (item.foldKind === 'brace') foldColor = palette.foldBrace;
					else if (item.foldKind === 'comment') foldColor = palette.foldComment;

					ctx.fillStyle = foldColor;
					ctx.globalAlpha = 0.22;
					ctx.fillRect(3, y - 0.5, Math.max(12, w - 6), Math.max(3, barH + 1));
					ctx.globalAlpha = 0.95;
					ctx.fillRect(4, y, 4, Math.max(2, barH));
					var badgeW = Math.min(w - 14, Math.max(18, Math.round(item.trimmed.length * 0.95)));
					ctx.fillRect(10, y, badgeW, Math.max(2, barH));
					ctx.globalAlpha = 1;
					continue;
				}

				if (!item.trimmed.length) continue;

				var indentChars = Math.min(18, item.text.length - item.trimmed.length);
				var x = 6 + Math.round(indentChars * 1.4);
				var availW = Math.max(8, w - x - 6);
				var barW = Math.min(availW, Math.max(5, Math.round((item.trimmed.length / 72) * availW)));

				var barColor = palette.text;
				if (item.ctx === 'comment') barColor = palette.comment;
				else if (item.ctx === 'css') barColor = palette.css;
				else if (item.ctx === 'js') barColor = palette.js;
				else if (item.ctx === 'section') barColor = palette.section;
				else if (item.ctx === 'tag') barColor = palette.tag;

				ctx.fillStyle = barColor;
				ctx.fillRect(x, y, barW, barH);

				if (item.trimmed.length > 26 && availW > barW + 8) {
					var seg2W = Math.min(availW - barW - 3, Math.round(availW * 0.26));
					if (seg2W >= 3) {
						ctx.fillStyle = palette.text;
						ctx.fillRect(x + barW + 3, y, seg2W, barH);
					}
				}
			}

			syncMinimapViewport(cm);
		}

		function scheduleIdeMinimapRefresh(cm, delay) {
			if (!cm) return;
			if (cm._wcipcMinimapTimer) {
				clearTimeout(cm._wcipcMinimapTimer);
			}
			cm._wcipcMinimapTimer = setTimeout(function () {
				cm._wcipcMinimapTimer = null;
				refreshIdeMinimap(cm);
			}, typeof delay === 'number' ? delay : 80);
		}

		function refreshFoldGutter(cm) {
			if (!cm) return;
			var lineCount = cm.lineCount();
			var nextHandles = [];
			var prevHandles = Array.isArray(cm._wcipcFoldableHandles) ? cm._wcipcFoldableHandles : [];
			cm.operation(function () {
				for (var ph = 0; ph < prevHandles.length; ph++) {
					try { cm.removeLineClass(prevHandles[ph], 'gutter', 'wcipc-foldable-gutter'); } catch (e) {}
				}
				cm.clearGutter('wcipc-foldgutter');
				for (var l = 0; l < lineCount; l++) {
					var isFolded = findFoldMarksOnLine(cm, l).length > 0;
					var hasRange = isFolded || !!smartFoldRange(cm, l);
					if (!hasRange) continue;

					var lh = cm.addLineClass(l, 'gutter', 'wcipc-foldable-gutter');
					if (lh) nextHandles.push(lh);

					var marker = document.createElement('span');
					marker.className = 'wcipc-fold-gutter-btn' + (isFolded ? ' is-folded' : '');
					marker.textContent = isFolded ? '▸' : '▾';
					marker.setAttribute('title', isFolded ? 'Click line number or arrow to expand block' : 'Click line number or arrow to collapse block');
					cm.setGutterMarker(l, 'wcipc-foldgutter', marker);
				}
			});
			cm._wcipcFoldableHandles = nextHandles;
			syncFoldButtonState(cm);
		}

		function scheduleFoldGutterRefresh(cm, delay) {
			if (!cm) return;
			if (cm._wcipcGutterTimer) {
				clearTimeout(cm._wcipcGutterTimer);
			}
			cm._wcipcGutterTimer = setTimeout(function () {
				cm._wcipcGutterTimer = null;
				refreshFoldGutter(cm);
			}, typeof delay === 'number' ? delay : 140);
		}

		function createFoldPill(range) {
			var pill = document.createElement('span');
			pill.className = 'wcipc-fold-pill wcipc-fold-pill--' + range.kind;
			pill.setAttribute('title', 'Click to expand ' + range.label + ' (' + range.hiddenLines + (range.hiddenLines === 1 ? ' line' : ' lines') + ')');

			var dots = document.createElement('span');
			dots.className = 'wcipc-fold-dots';
			dots.textContent = '•••';

			var lbl = document.createElement('span');
			lbl.textContent = range.label;

			var cnt = document.createElement('span');
			cnt.className = 'wcipc-fold-count';
			cnt.textContent = range.hiddenLines + (range.hiddenLines === 1 ? ' line' : ' lines');

			pill.appendChild(dots);
			pill.appendChild(lbl);
			pill.appendChild(cnt);
			return pill;
		}

		function foldEditorRange(cm, range) {
			if (!cm || !range || !range.from || !range.to || range.to.line <= range.from.line) {
				return null;
			}
			var existing = findFoldMarksOnLine(cm, range.startLine);
			if (existing.length) {
				return existing[0];
			}

			var pill = createFoldPill(range);
			var kindClass = 'wcipc-folded-line--' + range.kind;
			var lineHandle = cm.addLineClass(range.startLine, 'wrap', 'wcipc-folded-line');
			cm.addLineClass(lineHandle, 'wrap', kindClass);

			var mark = cm.markText(range.from, range.to, {
				collapsed: true,
				replacedWith: pill,
				clearOnEnter: false,
				handleMouseEvents: false
			});
			mark.__wcipcFold = true;
			mark.__wcipcFoldKind = range.kind;

			pill.addEventListener('mousedown', function (e) {
				e.preventDefault();
				e.stopPropagation();
			});

			pill.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();
				try { mark.clear(); } catch (err) {}
				try {
					cm.focus();
					cm.setCursor({ line: range.startLine, ch: 0 });
				} catch (err2) {}
			});

			mark.on('clear', function () {
				try {
					cm.removeLineClass(lineHandle, 'wrap', 'wcipc-folded-line');
					cm.removeLineClass(lineHandle, 'wrap', kindClass);
				} catch (err) {}
				scheduleFoldGutterRefresh(cm, 25);
				scheduleIdeMinimapRefresh(cm, 25);
				syncFoldButtonState(cm);
			});

			return mark;
		}

		function unfoldAllInEditor(cm) {
			if (!cm) return;
			cm.operation(function () {
				var marks = getAllFoldMarks(cm);
				for (var i = 0; i < marks.length; i++) {
					try { marks[i].clear(); } catch (e) {}
				}
			});
			refreshFoldGutter(cm);
			refreshIdeMinimap(cm);
			syncFoldButtonState(cm);
		}

		function autoCollapseEditor(cm) {
			if (!cm) return 0;
			var count = 0;
			cm.operation(function () {
				var oldMarks = getAllFoldMarks(cm);
				for (var i = 0; i < oldMarks.length; i++) {
					try { oldMarks[i].clear(); } catch (e) {}
				}

				var lineCount = cm.lineCount();
				for (var l = 0; l < lineCount; l++) {
					var range = findTagFoldRange(cm, l);
					if (range && range.to.line > l) {
						foldEditorRange(cm, range);
						count++;
						l = range.to.line;
					}
				}

				var rootMode = '';
				try {
					var rm = cm.getMode();
					rootMode = rm && rm.name ? String(rm.name) : '';
				} catch (e) {}

				if (count === 0 || rootMode === 'css' || rootMode === 'javascript') {
					for (var b = 0; b < lineCount; b++) {
						var bMarks = findFoldMarksOnLine(cm, b);
						if (bMarks.length) {
							var fm = bMarks[0].find();
							if (fm && fm.to) b = fm.to.line;
							continue;
						}
						var bRange = findBraceFoldRange(cm, b);
						if (bRange && bRange.to.line > b) {
							foldEditorRange(cm, bRange);
							count++;
							b = bRange.to.line;
						}
					}
				}
			});
			refreshFoldGutter(cm);
			refreshIdeMinimap(cm);
			syncFoldButtonState(cm);
			return count;
		}

		function toggleFoldAtLine(cm, lineNo) {
			if (!cm) return;
			var existing = findFoldMarksOnLine(cm, lineNo);
			if (existing.length) {
				cm.operation(function () {
					for (var i = 0; i < existing.length; i++) {
						try { existing[i].clear(); } catch (e) {}
					}
				});
				refreshFoldGutter(cm);
				refreshIdeMinimap(cm);
				syncFoldButtonState(cm);
				return;
			}
			var range = smartFoldRange(cm, lineNo);
			if (range) {
				cm.operation(function () {
					foldEditorRange(cm, range);
				});
				refreshFoldGutter(cm);
				refreshIdeMinimap(cm);
				syncFoldButtonState(cm);
			}
		}

		// Search & Replace Engine (handles collapsed <></> blocks + regex + dark/light highlights)
		var ideSearchStates = {};

		function getSearchState(fieldId) {
			if (!ideSearchStates[fieldId]) {
				ideSearchStates[fieldId] = {
					matches: [],
					marks: [],
					activeIndex: -1,
					regex: null
				};
			}
			return ideSearchStates[fieldId];
		}

		function clearIdeSearchMarks(fieldId) {
			var st = getSearchState(fieldId);
			if (st.marks.length) {
				var cm = csEditors[fieldId];
				var clearFn = function () {
					for (var i = 0; i < st.marks.length; i++) {
						try { st.marks[i].clear(); } catch (e) {}
					}
				};
				if (cm) {
					cm.operation(clearFn);
				} else {
					clearFn();
				}
			}
			st.marks = [];
		}

		function compileIdeSearchRegex(query, useCase, useRegex) {
			if (!query) return null;
			var flags = useCase ? 'g' : 'gi';
			if (useRegex) {
				return new RegExp(query, flags);
			}
			var escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
			return new RegExp(escaped, flags);
		}

		function compareCmPos(a, b) {
			if (a.line !== b.line) return a.line - b.line;
			return a.ch - b.ch;
		}

		function unfoldFoldMarksContaining(cm, fromPos, toPos) {
			var marks = getAllFoldMarks(cm);
			var cleared = false;
			cm.operation(function () {
				for (var i = 0; i < marks.length; i++) {
					var pos = marks[i].find();
					if (!pos || !pos.from || !pos.to) continue;
					if (compareCmPos(toPos, pos.from) > 0 && compareCmPos(fromPos, pos.to) < 0) {
						try {
							marks[i].clear();
							cleared = true;
						} catch (e) {}
					}
				}
			});
			if (cleared) {
				refreshFoldGutter(cm);
				refreshIdeMinimap(cm);
				syncFoldButtonState(cm);
			}
		}

		function focusSearchMatch(fieldId, index, moveEditorFocus) {
			var cm = csEditors[fieldId];
			var st = getSearchState(fieldId);
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			if (!cm || !st.matches.length) {
				st.activeIndex = -1;
				return;
			}
			var total = st.matches.length;
			var nextIdx = ((index % total) + total) % total;
			st.activeIndex = nextIdx;

			clearIdeSearchMarks(fieldId);
			var activeMatch = st.matches[nextIdx];
			unfoldFoldMarksContaining(cm, activeMatch.from, activeMatch.to);

			cm.operation(function () {
				for (var i = 0; i < total; i++) {
					var m = st.matches[i];
					var cls = (i === nextIdx) ? 'wcipc-search-match wcipc-search-match-active' : 'wcipc-search-match';
					try {
						var mk = cm.markText(m.from, m.to, { className: cls });
						mk.__wcipcSearch = true;
						st.marks.push(mk);
					} catch (e) {}
				}
			});

			cm.setSelection(activeMatch.from, activeMatch.to);
			cm.scrollIntoView({ from: activeMatch.from, to: activeMatch.to }, 90);
			syncMinimapViewport(cm);
			$bar.find('.wcipc-find-count').removeClass('is-empty').text((nextIdx + 1) + ' of ' + total);
			if (moveEditorFocus) {
				cm.focus();
			}
		}

		function runIdeSearch(fieldId, jumpToNearest) {
			var cm = csEditors[fieldId];
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			if (!cm || !$bar.length) return;

			var query = String($bar.find('.wcipc-find-input').val() || '');
			var useCase = $bar.find('.wcipc-find-opt-case').hasClass('is-active');
			var useRegex = $bar.find('.wcipc-find-opt-regex').hasClass('is-active');
			var $wrap = $bar.find('.wcipc-find-row--search .wcipc-find-input-wrap');
			var $count = $bar.find('.wcipc-find-count');
			var st = getSearchState(fieldId);

			clearIdeSearchMarks(fieldId);
			st.matches = [];
			st.regex = null;
			$wrap.removeClass('is-invalid-regex');

			if (!query) {
				st.activeIndex = -1;
				$count.removeClass('is-empty').text('0 matches');
				return;
			}

			var regex = null;
			try {
				regex = compileIdeSearchRegex(query, useCase, useRegex);
			} catch (err) {
				$wrap.addClass('is-invalid-regex');
				$count.addClass('is-empty').text('Invalid regex');
				return;
			}
			st.regex = regex;

			var lineCount = cm.lineCount();
			for (var l = 0; l < lineCount; l++) {
				var lineText = cm.getLine(l) || '';
				regex.lastIndex = 0;
				var hit;
				while ((hit = regex.exec(lineText)) !== null) {
					if (hit[0].length === 0) {
						if (regex.lastIndex < lineText.length) {
							regex.lastIndex++;
							continue;
						}
						break;
					}
					st.matches.push({
						from: { line: l, ch: hit.index },
						to: { line: l, ch: hit.index + hit[0].length },
						text: hit[0]
					});
					if (!regex.global) break;
				}
			}

			if (!st.matches.length) {
				st.activeIndex = -1;
				$count.addClass('is-empty').text('No matches');
				return;
			}

			if (jumpToNearest) {
				var cursor = cm.getCursor('from');
				var pick = 0;
				for (var j = 0; j < st.matches.length; j++) {
					if (compareCmPos(st.matches[j].from, cursor) >= 0) {
						pick = j;
						break;
					}
				}
				focusSearchMatch(fieldId, pick, false);
			} else {
				var idx = (st.activeIndex >= 0 && st.activeIndex < st.matches.length) ? st.activeIndex : 0;
				focusSearchMatch(fieldId, idx, false);
			}
		}

		function stepIdeSearch(fieldId, delta) {
			var st = getSearchState(fieldId);
			if (!st.matches.length) {
				runIdeSearch(fieldId, true);
				return;
			}
			focusSearchMatch(fieldId, st.activeIndex + delta, false);
		}

		function computeReplaceText(matchedText, replaceRaw, query, useCase, useRegex) {
			if (!useRegex) return replaceRaw;
			try {
				var singleRe = new RegExp(query, useCase ? '' : 'i');
				return matchedText.replace(singleRe, replaceRaw);
			} catch (e) {
				return replaceRaw;
			}
		}

		function replaceCurrentMatch(fieldId) {
			var cm = csEditors[fieldId];
			var el = document.getElementById(fieldId);
			if (!cm || (el && el.readOnly)) return;
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			var st = getSearchState(fieldId);
			if (!st.matches.length || st.activeIndex < 0) {
				runIdeSearch(fieldId, true);
				return;
			}

			var m = st.matches[st.activeIndex];
			var query = String($bar.find('.wcipc-find-input').val() || '');
			var repRaw = String($bar.find('.wcipc-replace-input').val() || '');
			var useCase = $bar.find('.wcipc-find-opt-case').hasClass('is-active');
			var useRegex = $bar.find('.wcipc-find-opt-regex').hasClass('is-active');
			var nextVal = computeReplaceText(m.text, repRaw, query, useCase, useRegex);

			unfoldFoldMarksContaining(cm, m.from, m.to);
			cm.replaceRange(nextVal, m.from, m.to);
			markDirty(resolveTrackedForm(el));
			updateIdeStatusbar(fieldId);
			runIdeSearch(fieldId, true);
		}

		function replaceAllMatches(fieldId) {
			var cm = csEditors[fieldId];
			var el = document.getElementById(fieldId);
			if (!cm || (el && el.readOnly)) return;
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			runIdeSearch(fieldId, false);
			var st = getSearchState(fieldId);
			if (!st.matches.length) {
				showToast('No matching code found to replace.');
				return;
			}

			var query = String($bar.find('.wcipc-find-input').val() || '');
			var repRaw = String($bar.find('.wcipc-replace-input').val() || '');
			var useCase = $bar.find('.wcipc-find-opt-case').hasClass('is-active');
			var useRegex = $bar.find('.wcipc-find-opt-regex').hasClass('is-active');
			var replacedCount = st.matches.length;

			cm.operation(function () {
				for (var i = st.matches.length - 1; i >= 0; i--) {
					var m = st.matches[i];
					unfoldFoldMarksContaining(cm, m.from, m.to);
					var nextVal = computeReplaceText(m.text, repRaw, query, useCase, useRegex);
					cm.replaceRange(nextVal, m.from, m.to);
				}
			});

			markDirty(resolveTrackedForm(el));
			updateIdeStatusbar(fieldId);
			refreshFoldGutter(cm);
			refreshIdeMinimap(cm);
			syncFoldButtonState(cm);
			runIdeSearch(fieldId, false);
			showToast('Replaced ' + replacedCount + (replacedCount === 1 ? ' match.' : ' matches.'));
		}

		function openIdeFindBar(fieldId, showReplace) {
			var cm = csEditors[fieldId];
			if (!cm) {
				showToast('Enable Syntax Highlighting in your WordPress Profile to use Find & Replace.');
				return;
			}
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			var $btn = $('.wcipc-cs-find-btn[data-target="' + fieldId + '"]');
			if (!$bar.length) return;

			$bar.removeAttr('hidden').addClass('is-open');
			$btn.addClass('is-active');

			var $repRow = $bar.find('.wcipc-find-row--replace');
			var $repToggle = $bar.find('.wcipc-find-toggle-replace');
			if ($repRow.length) {
				if (showReplace) {
					$repRow.removeAttr('hidden').addClass('is-open');
					$repToggle.addClass('is-expanded').attr('aria-expanded', 'true');
				} else {
					$repRow.attr('hidden', 'hidden').removeClass('is-open');
					$repToggle.removeClass('is-expanded').attr('aria-expanded', 'false');
				}
			}

			var sel = String(cm.getSelection() || '');
			if (sel && sel.indexOf('\n') === -1 && sel.length <= 140) {
				$bar.find('.wcipc-find-input').val(sel);
			}

			var $input = $bar.find('.wcipc-find-input');
			$input.trigger('focus');
			if ($input.get(0) && typeof $input.get(0).select === 'function') {
				$input.get(0).select();
			}
			runIdeSearch(fieldId, true);
			try { cm.refresh(); } catch (e) {}
			refreshIdeMinimap(cm);
		}

		function closeIdeFindBar(fieldId, returnFocus) {
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
			var $btn = $('.wcipc-cs-find-btn[data-target="' + fieldId + '"]');
			clearIdeSearchMarks(fieldId);
			getSearchState(fieldId).matches = [];
			getSearchState(fieldId).activeIndex = -1;
			$bar.removeClass('is-open').attr('hidden', 'hidden');
			$bar.find('.wcipc-find-count').removeClass('is-empty').text('0 matches');
			$btn.removeClass('is-active');
			if (csEditors[fieldId]) {
				try { csEditors[fieldId].refresh(); } catch (e) {}
				refreshIdeMinimap(csEditors[fieldId]);
				if (returnFocus) {
					try { csEditors[fieldId].focus(); } catch (e2) {}
				}
			}
		}

		var activeIdeSaves = {};

		function triggerIdeSave(fieldId) {
			var el = fieldId ? document.getElementById(fieldId) : null;
			if (el && el.readOnly) return;
			var ownerForm = el ? resolveTrackedForm(el) : null;
			if (!ownerForm) {
				ownerForm = document.querySelector('#wcipc-offer-form, #wcipc-custom-scripts-form, #wcipc-sp-settings-form, #wcipc-catalog-form');
			}
			if (!ownerForm) return;

			var formKey = ownerForm.id || 'wcipc_ide_form';
			if (activeIdeSaves[formKey]) return;

			syncCodeMirrorEditors();

			if (typeof ownerForm.checkValidity === 'function' && !ownerForm.checkValidity()) {
				var $firstInvalid = $(ownerForm).find(':invalid').first();
				var $invalidPanel = $firstInvalid.closest('.wcipc-sub-panel');
				var $fsOpen = $('.wcipc-ide-window.is-fullscreen');
				if ($fsOpen.length) {
					toggleIdeFullscreen($fsOpen, true);
				}
				if ($invalidPanel.length && !$invalidPanel.is(':visible')) {
					activateSubtab(String($invalidPanel.data('subpanel') || ''));
				}
				setTimeout(function () {
					if (typeof ownerForm.reportValidity === 'function') {
						ownerForm.reportValidity();
					}
				}, 60);
				showToast('Please complete the required offer fields before saving.');
				return;
			}

			var offerIdInput = ownerForm.querySelector('input[name="wcipc_offer_id"]');
			if (offerIdInput && (!offerIdInput.value || parseInt(offerIdInput.value, 10) <= 0)) {
				allowUnload = true;
				isFormDirty = false;
				$('.wcipc-dirty-pill').removeClass('is-dirty');
				ownerForm.submit();
				return;
			}

			if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
				allowUnload = true;
				isFormDirty = false;
				ownerForm.submit();
				return;
			}

			activeIdeSaves[formKey] = true;
			var $form = $(ownerForm);
			var $saveBtns = $form.find('.wcipc-cs-save-btn');
			if (!$saveBtns.length && fieldId) {
				$saveBtns = $('.wcipc-cs-save-btn[data-target="' + fieldId + '"]');
			}
			$saveBtns.prop('disabled', true).removeClass('is-saved');
			$saveBtns.find('span').text('Saving...');

			var formData = new FormData(ownerForm);
			fetch(ownerForm.getAttribute('action') || window.location.href, {
				method: 'POST',
				body: formData,
				credentials: 'same-origin'
			}).then(function (res) {
				var finalUrl = res && res.url ? String(res.url) : '';
				var savedOk = !!(res && res.ok && (
					finalUrl.indexOf('offer_saved=') !== -1 ||
					finalUrl.indexOf('scripts_updated=') !== -1 ||
					finalUrl.indexOf('sp_updated=') !== -1 ||
					finalUrl.indexOf('cat_updated=') !== -1 ||
					finalUrl.indexOf('settings-updated=true') !== -1
				));
				if (!savedOk) {
					throw new Error('Save verification failed');
				}

				isFormDirty = false;
				$('.wcipc-dirty-pill').removeClass('is-dirty');

				var collapsedBlocks = 0;
				$form.find('.wcipc-ide-window').each(function () {
					var fid = String($(this).data('editor-id') || '');
					var cm = fid ? csEditors[fid] : null;
					if (cm) {
						if ($(this).is(':visible')) {
							cm._wcipcPendingAutoCollapse = false;
							collapsedBlocks += autoCollapseEditor(cm);
						} else {
							cm._wcipcPendingAutoCollapse = true;
						}
						updateIdeStatusbar(fid);
					}
				});

				$saveBtns.addClass('is-saved');
				$saveBtns.find('span').text('Saved');
				if (collapsedBlocks > 0) {
					showToast('Saved & auto-collapsed ' + collapsedBlocks + (collapsedBlocks === 1 ? ' code block.' : ' code blocks.'));
				} else {
					showToast('Code saved successfully.');
				}
				setTimeout(function () {
					$saveBtns.removeClass('is-saved');
					$saveBtns.find('span').text('Save');
				}, 2000);
			}).catch(function () {
				$saveBtns.removeClass('is-saved');
				$saveBtns.find('span').text('Save');
				showToast('Unable to save via quick save — please use the main Save button.');
			}).then(function () {
				activeIdeSaves[formKey] = false;
				$saveBtns.prop('disabled', false);
			});
		}

		function initIdeWindowEl(winEl) {
			var $ideWin = $(winEl);
			if ($ideWin.data('wcipcIdeInit')) return;
			var fieldId = String($ideWin.data('editor-id') || '');
			if (!fieldId) return;
			var el = document.getElementById(fieldId);
			if (!el) return;
			$ideWin.data('wcipcIdeInit', true);
			var ownerForm = resolveTrackedForm(el);

			if (cmSettings && window.wp && window.wp.codeEditor && typeof window.wp.codeEditor.initialize === 'function') {
				try {
					var hintExtraKeys = {
						'Ctrl-Space': function (cm) { triggerSmartHint(cm, true); },
						'Cmd-Space': function (cm) { triggerSmartHint(cm, true); },
						'Alt-/': function (cm) { triggerSmartHint(cm, true); },
						'Ctrl-F': function () { openIdeFindBar(fieldId, false); },
						'Cmd-F': function () { openIdeFindBar(fieldId, false); },
						'Ctrl-H': function () { openIdeFindBar(fieldId, true); },
						'Cmd-Alt-F': function () { openIdeFindBar(fieldId, true); },
						'Ctrl-S': function () { triggerIdeSave(fieldId); },
						'Cmd-S': function () { triggerIdeSave(fieldId); },
						'Tab': function (cm) {
							if (cm.somethingSelected()) {
								cm.indentSelection('add');
							} else {
								cm.replaceSelection('  ', 'end');
							}
						}
					};
					var mergedOpts = $.extend(true, {}, cmSettings, {
						codemirror: {
							lineNumbers: true,
							lineWrapping: true,
							styleActiveLine: true,
							matchBrackets: true,
							matchTags: { bothTags: true },
							autoCloseBrackets: true,
							autoCloseTags: true,
							autoRefresh: true,
							foldGutter: false,
							gutters: ['CodeMirror-linenumbers', 'wcipc-foldgutter'],
							lint: false,
							readOnly: !!el.readOnly,
							hintOptions: {
								hint: smartCodeHint,
								completeSingle: false,
								alignWithWord: true,
								closeOnUnfocus: true
							},
							extraKeys: hintExtraKeys
						}
					});
					var inst = window.wp.codeEditor.initialize(el, mergedOpts);
					if (inst && inst.codemirror) {
						var cm = inst.codemirror;
						cm._wcipcFieldId = fieldId;
						cm._wcipcAutoCollapse = function () { autoCollapseEditor(cm); };
						cm._wcipcRefreshFoldGutter = function () { refreshFoldGutter(cm); };
						cm._wcipcRefreshMinimap = function () { refreshIdeMinimap(cm); };
						csEditors[fieldId] = cm;

						// Ensure WP's own code-editor.js does not override hintOptions, gutters, or shortcuts
						cm.setOption('foldGutter', false);
						cm.setOption('gutters', ['CodeMirror-linenumbers', 'wcipc-foldgutter']);
						cm.setOption('matchTags', { bothTags: true });
						cm.setOption('hintOptions', {
							hint: smartCodeHint,
							completeSingle: false,
							alignWithWord: true,
							closeOnUnfocus: true
						});
						var existingKeys = cm.getOption('extraKeys');
						if (existingKeys && typeof existingKeys === 'object') {
							cm.setOption('extraKeys', $.extend({}, existingKeys, hintExtraKeys));
						} else {
							cm.setOption('extraKeys', hintExtraKeys);
						}

						var hintDebounce = null;
						cm.on('inputRead', function (instance, change) {
							if (instance.getOption('readOnly') || (instance.state && instance.state.completionActive)) return;
							if (!change || change.origin !== '+input' || !change.text || change.text.length !== 1) return;
							var ch = change.text[0];
							if (!ch || ch === '\n' || ch === ';' || ch === '}' || ch === '{' || ch === ')' || ch === ',') return;
							if (!shouldAutoTriggerHint(instance, ch)) return;
							if (hintDebounce) clearTimeout(hintDebounce);
							hintDebounce = setTimeout(function () {
								if (!instance.state || !instance.state.completionActive) {
									triggerSmartHint(instance, false);
								}
							}, 30);
						});

						cm.on('gutterClick', function (instance, line, gutter, clickEvent) {
							if (gutter === 'wcipc-foldgutter' || gutter === 'CodeMirror-linenumbers') {
								if (findFoldMarksOnLine(instance, line).length || smartFoldRange(instance, line)) {
									if (clickEvent) {
										if (typeof clickEvent.preventDefault === 'function') clickEvent.preventDefault();
										if (typeof clickEvent.stopPropagation === 'function') clickEvent.stopPropagation();
									}
									var now = Date.now();
									if (instance._wcipcLastGutterLine === line && (now - (instance._wcipcLastGutterTs || 0)) < 110) {
										return;
									}
									instance._wcipcLastGutterLine = line;
									instance._wcipcLastGutterTs = now;
									toggleFoldAtLine(instance, line);
								}
							}
						});

						cm.on('change', function () {
							markDirty(ownerForm);
							updateIdeStatusbar(fieldId);
						});
						var searchSyncTimer = null;
						cm.on('changes', function (instance) {
							scheduleFoldGutterRefresh(instance, 160);
							scheduleIdeMinimapRefresh(instance, 80);
							var $fb = $('.wcipc-ide-findbar[data-findbar-for="' + fieldId + '"]');
							if ($fb.hasClass('is-open')) {
								if (searchSyncTimer) clearTimeout(searchSyncTimer);
								searchSyncTimer = setTimeout(function () {
									runIdeSearch(fieldId, false);
								}, 120);
							}
						});
						cm.on('scroll', function (instance) {
							syncMinimapViewport(instance);
						});
						cm.on('cursorActivity', function () {
							updateIdeStatusbar(fieldId);
						});

						if (String(cm.getValue() || '').trim() !== '') {
							if ($ideWin.is(':visible')) {
								setTimeout(function () {
									try {
										cm.refresh();
										autoCollapseEditor(cm);
										refreshIdeMinimap(cm);
									} catch (e) {}
								}, 70);
							} else {
								cm._wcipcPendingAutoCollapse = true;
								refreshFoldGutter(cm);
							}
						} else {
							setTimeout(function () {
								try {
									cm.refresh();
									refreshFoldGutter(cm);
									refreshIdeMinimap(cm);
								} catch (e) {}
							}, 60);
						}
					}
				} catch (e) {}
			} else {
				$ideWin.addClass('is-plain-textarea');
				$(el).on('input keyup click', function () {
					updateIdeStatusbar(fieldId);
				});
			}

			updateIdeStatusbar(fieldId);
		}

		$ideWindows.each(function () {
			initIdeWindowEl(this);
		});

		initDynamicIdeWindow = function (winEl) {
			initIdeWindowEl(winEl);
			applyIdeFontSize(currentIdeFontSize);
			applyIdeTheme(currentIdeTheme);
		};

		// Apply persisted font size and Dark/Light theme once all CodeMirror instances exist
		applyIdeFontSize(currentIdeFontSize);
		applyIdeTheme(currentIdeTheme);

		$(document).on('click', '.wcipc-cs-theme-btn', function () {
			var next = (currentIdeTheme === 'light') ? 'dark' : 'light';
			applyIdeTheme(next);
			showToast('Switched to ' + (next === 'light' ? 'Light' : 'Dark') + ' editor theme.');
		});

		function scrollEditorFromMinimap($minimap, clientY) {
			var fid = String($minimap.attr('data-minimap-for') || '');
			var cm = fid ? csEditors[fid] : null;
			if (!cm) return;
			var metrics = cm._wcipcMinimapMetrics;
			var el = $minimap.get(0);
			var rect = el ? el.getBoundingClientRect() : null;
			if (!rect || rect.height <= 0) return;

			var trackH = (metrics && metrics.renderedH > 0) ? metrics.renderedH : rect.height;
			var relY = Math.max(0, Math.min(trackH, clientY - rect.top));
			var ratio = relY / Math.max(1, trackH);

			var info = cm.getScrollInfo();
			var maxScroll = Math.max(0, info.height - info.clientHeight);
			var targetTop = (ratio * info.height) - (info.clientHeight / 2);
			targetTop = Math.max(0, Math.min(maxScroll, targetTop));
			cm.scrollTo(null, targetTop);
			syncMinimapViewport(cm);
		}

		$(document).on('mousedown', '.wcipc-ide-minimap', function (e) {
			if (e.button !== 0) return;
			e.preventDefault();
			var $minimap = $(this);
			$minimap.addClass('is-dragging');
			scrollEditorFromMinimap($minimap, e.clientY);

			$(document).on('mousemove.wcipcMinimap', function (ev) {
				scrollEditorFromMinimap($minimap, ev.clientY);
			});
			$(document).one('mouseup.wcipcMinimap', function () {
				$(document).off('mousemove.wcipcMinimap');
				$minimap.removeClass('is-dragging');
			});
		});

		var minimapResizeTimer = null;
		$(window).on('resize.wcipcMinimap', function () {
			if (minimapResizeTimer) clearTimeout(minimapResizeTimer);
			minimapResizeTimer = setTimeout(function () {
				Object.keys(csEditors).forEach(function (fid) {
					var ed = csEditors[fid];
					if (!ed) return;
					try { ed.refresh(); } catch (e) {}
					refreshIdeMinimap(ed);
				});
			}, 110);
		});

		$(document).on('click', '.wcipc-cs-font-dec', function () {
			applyIdeFontSize(currentIdeFontSize - 1);
		});
		$(document).on('click', '.wcipc-cs-font-inc', function () {
			applyIdeFontSize(currentIdeFontSize + 1);
		});
		$(document).on('click', '.wcipc-cs-font-reset', function () {
			applyIdeFontSize(IDE_FONT_DEFAULT);
			showToast('Code font size reset to ' + IDE_FONT_DEFAULT + 'px.');
		});

		var csSnippets = {
			style: '<style>\n  /* Custom CSS */\n  \n</style>',
			script: '<script>\n  // Custom JavaScript\n  \n</script>',
			meta: '<meta name="verification-name" content="paste-code-here">',
			section: '<section class="wcipc-lp-section">\n  <div class="wcipc-lp-container">\n    <h2>Section Headline</h2>\n    <p>Describe your offer benefits here.</p>\n  </div>\n</section>',
			noscript: '<noscript>\n  <!-- Fallback Markup -->\n</noscript>'
		};

		$(document).on('click', '.wcipc-cs-insert-btn', function () {
			var targetId = String($(this).data('target') || '');
			var key = String($(this).data('snippet') || '');
			var snippet = csSnippets[key] || '';
			if (!targetId || !snippet) return;
			var ownerForm = resolveTrackedForm(document.getElementById(targetId));

			if (csEditors[targetId]) {
				var cm = csEditors[targetId];
				var cur = cm.getValue();
				cm.setValue(cur ? (cur.replace(/\s+$/, '') + '\n\n' + snippet) : snippet);
				cm.focus();
				cm.setCursor(cm.lastLine(), 0);
				markDirty(ownerForm);
				updateIdeStatusbar(targetId);
				return;
			}

			var $ta = $('#' + targetId);
			if ($ta.length && !$ta.prop('readonly')) {
				var val = String($ta.val() || '');
				$ta.val(val ? (val.replace(/\s+$/, '') + '\n\n' + snippet) : snippet).trigger('focus');
				markDirty(ownerForm);
				updateIdeStatusbar(targetId);
			}
		});

		$(document).on('click', '.wcipc-cs-wrap-btn', function () {
			var $btn = $(this);
			var targetId = String($btn.data('target') || '');
			var nextWrap = !$btn.hasClass('is-active');
			$btn.toggleClass('is-active', nextWrap);

			if (csEditors[targetId]) {
				csEditors[targetId].setOption('lineWrapping', nextWrap);
				csEditors[targetId].refresh();
			} else {
				$('#' + targetId).attr('wrap', nextWrap ? 'soft' : 'off');
			}
		});

		$(document).on('click', '.wcipc-cs-copy-btn', function () {
			var targetId = String($(this).data('target') || '');
			var text = getIdeValue(targetId);
			if (!text) {
				showToast('Editor is empty — nothing to copy.');
				return;
			}
			if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
				navigator.clipboard.writeText(text).then(function () {
					showToast('Code copied to clipboard.');
				}).catch(function () {
					showToast('Unable to copy automatically.');
				});
			} else {
				var tmp = document.createElement('textarea');
				tmp.value = text;
				document.body.appendChild(tmp);
				tmp.select();
				try { document.execCommand('copy'); showToast('Code copied to clipboard.'); } catch (e) {}
				document.body.removeChild(tmp);
			}
		});

		$(document).on('change', '#wcipc_checkout_max_width_preset', function () {
			var val = String($(this).val() || '960');
			var isCustom = (val === 'custom');
			$('#wcipc_checkout_max_width_custom_wrap').toggle(isCustom);
			if (isCustom) {
				$('#wcipc_checkout_max_width_custom').trigger('focus');
			}
			markDirty(resolveTrackedForm(this));
		});

		$(document).on('input', '#wcipc_checkout_form_id', function () {
			var cleaned = String($(this).val() || '').trim().replace(/^#+/, '').replace(/[^A-Za-z0-9_-]/g, '');
			$('#wcipc-form-id-hash-preview').text(cleaned ? ('#' + cleaned) : '');
			$('#wcipc-form-id-preview-wrap').toggle(cleaned !== '');
		});

		$(document).on('click', '.wcipc-cs-find-btn', function () {
			var targetId = String($(this).data('target') || '');
			if (!targetId) return;
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + targetId + '"]');
			if ($bar.hasClass('is-open')) {
				closeIdeFindBar(targetId, true);
			} else {
				openIdeFindBar(targetId, false);
			}
		});

		$(document).on('click', '.wcipc-find-toggle-replace', function () {
			var targetId = String($(this).data('target') || '');
			var $bar = $('.wcipc-ide-findbar[data-findbar-for="' + targetId + '"]');
			var $repRow = $bar.find('.wcipc-find-row--replace');
			if (!$repRow.length) return;
			var willOpen = !$repRow.hasClass('is-open');
			$(this).toggleClass('is-expanded', willOpen).attr('aria-expanded', willOpen ? 'true' : 'false');
			if (willOpen) {
				$repRow.removeAttr('hidden').addClass('is-open');
				$repRow.find('.wcipc-replace-input').trigger('focus');
			} else {
				$repRow.attr('hidden', 'hidden').removeClass('is-open');
			}
			if (csEditors[targetId]) {
				try { csEditors[targetId].refresh(); } catch (e) {}
				refreshIdeMinimap(csEditors[targetId]);
			}
		});

		$(document).on('input', '.wcipc-find-input', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) runIdeSearch(fid, true);
		});

		$(document).on('keydown', '.wcipc-find-input', function (e) {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (!fid) return;
			if (e.key === 'Enter') {
				e.preventDefault();
				stepIdeSearch(fid, e.shiftKey ? -1 : 1);
			} else if (e.key === 'Escape') {
				e.preventDefault();
				e.stopPropagation();
				closeIdeFindBar(fid, true);
			}
		});

		$(document).on('keydown', '.wcipc-replace-input', function (e) {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (!fid) return;
			if (e.key === 'Enter') {
				e.preventDefault();
				replaceCurrentMatch(fid);
			} else if (e.key === 'Escape') {
				e.preventDefault();
				e.stopPropagation();
				closeIdeFindBar(fid, true);
			}
		});

		$(document).on('click', '.wcipc-find-opt-case, .wcipc-find-opt-regex', function () {
			var $opt = $(this);
			$opt.toggleClass('is-active');
			var fid = String($opt.closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) runIdeSearch(fid, true);
		});

		$(document).on('click', '.wcipc-find-prev', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) stepIdeSearch(fid, -1);
		});

		$(document).on('click', '.wcipc-find-next', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) stepIdeSearch(fid, 1);
		});

		$(document).on('click', '.wcipc-replace-one', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) replaceCurrentMatch(fid);
		});

		$(document).on('click', '.wcipc-replace-all', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) replaceAllMatches(fid);
		});

		$(document).on('click', '.wcipc-find-close', function () {
			var fid = String($(this).closest('.wcipc-ide-findbar').data('findbar-for') || '');
			if (fid) closeIdeFindBar(fid, true);
		});

		$(document).on('click', '.wcipc-cs-fold-all-btn', function () {
			var targetId = String($(this).data('target') || '');
			var cm = targetId ? csEditors[targetId] : null;
			if (!cm) return;
			if (getAllFoldMarks(cm).length > 0) {
				unfoldAllInEditor(cm);
			} else {
				var collapsed = autoCollapseEditor(cm);
				if (collapsed === 0) {
					showToast('No multi-line <></> or {} code blocks found to collapse.');
				}
			}
		});

		$(document).on('click', '.wcipc-cs-save-btn', function () {
			var targetId = String($(this).data('target') || '');
			triggerIdeSave(targetId);
		});

		function toggleIdeFullscreen($win, forceOff) {
			var targetId = String($win.data('editor-id') || '');
			var willOpen = forceOff ? false : !$win.hasClass('is-fullscreen');
			if (csEditors[targetId] && csEditors[targetId].state && csEditors[targetId].state.completionActive) {
				try { csEditors[targetId].closeHint(); } catch (e) {}
			}
			$win.toggleClass('is-fullscreen', willOpen);
			$win.find('.wcipc-cs-fullscreen-btn').toggleClass('is-active', willOpen);
			$win.find('.wcipc-cs-fullscreen-btn span').text(willOpen ? 'Exit' : 'Expand');
			$(document.body).toggleClass('wcipc-ide-has-fullscreen', $('.wcipc-ide-window.is-fullscreen').length > 0);
			$win.find('.wcipc-ide-minimap-canvas').css({ width: '', height: '' });
			$win.find('.wcipc-ide-body').css('height', '');

			var syncEditorAndMinimap = function (focusEditor) {
				var ed = csEditors[targetId];
				if (!ed) return;
				try {
					ed.setSize(null, willOpen ? '100%' : 300);
					ed.refresh();
					refreshIdeMinimap(ed);
					if (focusEditor) ed.focus();
				} catch (e) {}
			};

			if (typeof window.requestAnimationFrame === 'function') {
				window.requestAnimationFrame(function () { syncEditorAndMinimap(false); });
			} else {
				syncEditorAndMinimap(false);
			}
			setTimeout(function () { syncEditorAndMinimap(true); }, 90);
		}

		$(document).on('click', '.wcipc-cs-fullscreen-btn', function () {
			var $win = $(this).closest('.wcipc-ide-window');
			if ($win.length) {
				toggleIdeFullscreen($win, false);
			}
		});

		$(document).on('keydown', function (e) {
			if (e.key === 'Escape') {
				if ($('.CodeMirror-hints:visible').length || $('#wcipc-modal-backdrop').hasClass('is-open')) {
					return;
				}
				var $openFind = $(document.activeElement).closest('.wcipc-ide-window').find('.wcipc-ide-findbar.is-open');
				if (!$openFind.length) {
					$openFind = $('.wcipc-ide-window.is-fullscreen .wcipc-ide-findbar.is-open');
				}
				if ($openFind.length) {
					e.preventDefault();
					closeIdeFindBar(String($openFind.data('findbar-for') || ''), true);
					return;
				}
				var $fs = $('.wcipc-ide-window.is-fullscreen');
				if ($fs.length) {
					toggleIdeFullscreen($fs, true);
				}
				return;
			}
			var keyLower = String(e.key || '').toLowerCase();
			if ((e.ctrlKey || e.metaKey) && (keyLower === 's' || keyLower === 'f' || keyLower === 'h')) {
				var $activeWin = $(document.activeElement).closest('.wcipc-ide-window');
				if (!$activeWin.length) {
					$activeWin = $('.wcipc-ide-window.is-fullscreen').first();
				}
				if ($activeWin.length) {
					var activeFid = String($activeWin.data('editor-id') || '');
					e.preventDefault();
					if (keyLower === 's') {
						triggerIdeSave(activeFid);
					} else if (keyLower === 'f') {
						openIdeFindBar(activeFid, false);
					} else if (keyLower === 'h') {
						openIdeFindBar(activeFid, true);
					}
				}
			}
		});

		$(document).on('click', '.wcipc-cs-clear-btn', function () {
			var targetId = String($(this).data('target') || '');
			if (!targetId) return;
			if (!getIdeValue(targetId).trim()) {
				showToast('Editor is already empty.');
				return;
			}
			var ownerForm = resolveTrackedForm(document.getElementById(targetId));
			openModal({
				tone: 'danger',
				title: 'Clear Editor Code?',
				desc: 'This will empty the code inside this box. Your live site will not change until you save your changes.',
				cancelText: i18n.cancel || 'Cancel',
				confirmText: 'Yes, Clear Code',
				confirmClass: 'wcipc-btn--danger',
				onConfirm: function () {
					if (csEditors[targetId]) {
						clearIdeSearchMarks(targetId);
						csEditors[targetId].setValue('');
						refreshFoldGutter(csEditors[targetId]);
						refreshIdeMinimap(csEditors[targetId]);
						syncFoldButtonState(csEditors[targetId]);
						if ($('.wcipc-ide-findbar[data-findbar-for="' + targetId + '"]').hasClass('is-open')) {
							runIdeSearch(targetId, false);
						}
						csEditors[targetId].focus();
					} else {
						$('#' + targetId).val('').trigger('focus');
					}
					markDirty(ownerForm);
					updateIdeStatusbar(targetId);
					showToast('Editor cleared — click Save to apply.');
				}
			});
		});
	}

	// 17B. Conditional Page Path / URL Injection Controls & Multi-Rule Builder
	function appendUrlCondRow($wrap) {
		var tpl = $('#wcipc-url-cond-row-global-tpl').html() || '';
		if (!tpl) return null;
		var rowsName = String($wrap.attr('data-rows-name') || 'wcipc_conditions');
		var $rows = $wrap.find('.wcipc-url-cond-rows').first();
		var idx = parseInt($rows.attr('data-next-idx') || '0', 10);
		if (isNaN(idx)) idx = $rows.children('.wcipc-url-cond-row').length;
		$rows.attr('data-next-idx', idx + 1);
		var html = tpl.replace(/__ROWS_NAME__/g, rowsName).replace(/__COND_IDX__/g, String(idx));
		var $row = $(html);
		$rows.append($row);
		return $row;
	}

	function syncCsRuleSummary($card) {
		if (!$card || !$card.length) return;
		var label = String($card.find('.wcipc-cs-rule-label').first().val() || '').trim();
		var condCount = 0;
		var firstCond = null;
		$card.find('.wcipc-url-cond-row').each(function () {
			var $r = $(this);
			var val = String($r.find('.wcipc-url-cond-value').val() || '').trim();
			if (val !== '') {
				condCount++;
				if (!firstCond) {
					firstCond = {
						target: $r.find('.wcipc-url-cond-target option:selected').text() || 'Page Path',
						operator: ($r.find('.wcipc-url-cond-operator option:selected').text() || 'Contains').toLowerCase(),
						value: val
					};
				}
			}
		});

		var $title = $card.find('.wcipc-cs-rule-display-title').first();
		if (label !== '') {
			$title.text(label).removeClass('is-placeholder');
		} else if (firstCond) {
			var summary = firstCond.target + ' ' + firstCond.operator + ' "' + firstCond.value + '"';
			if (condCount > 1) summary += ' (+' + (condCount - 1) + ')';
			$title.text(summary).removeClass('is-placeholder');
		} else {
			$title.text('New Conditional Rule — Add Page Path / URL Condition').addClass('is-placeholder');
		}

		var parts = [];
		var $editors = $card.find('.wcipc-ide-window');
		$editors.each(function (i) {
			var fid = String($(this).data('editor-id') || '');
			var rawVal = '';
			if (fid && csEditors[fid]) {
				rawVal = String(csEditors[fid].getValue() || '');
			} else {
				var $ta = fid ? $('#' + fid) : $(this).find('textarea.wcipc-code-editor');
				rawVal = $ta.length ? String($ta.val() || '') : '';
			}
			if (rawVal.trim() !== '') {
				parts.push(i === 0 ? 'Header' : 'Footer');
			}
		});

		var condTxt = condCount + (condCount === 1 ? ' condition' : ' conditions');
		var codeTxt = parts.length ? parts.join(' + ') : 'Empty';
		$card.find('.wcipc-cs-rule-status').first()
			.text(condTxt + ' · ' + codeTxt)
			.toggleClass('is-has-code', parts.length > 0);
	}

	$(document).on('change', '#wcipc_cs_scope', function () {
		var val = String($(this).val() || 'sitewide');
		var show = (val === 'url_match' || val === 'url_exclude');
		var $wrap = $(this).closest('.wcipc-settings-card-body, .wcipc-collapsible-body').find('.wcipc-url-cond-wrap').first();
		var $box = $wrap.find('.wcipc-url-cond-box').first();
		if (show) {
			if (!$wrap.find('.wcipc-url-cond-row').length) {
				appendUrlCondRow($wrap);
			}
			$box.stop(true, true).slideDown(150);
		} else {
			$box.stop(true, true).slideUp(130);
		}
	});

	$(document).on('change', '.wcipc-url-cond-mode-select', function () {
		var val = String($(this).val() || 'all');
		var show = (val === 'include' || val === 'exclude');
		var $wrap = $(this).closest('.wcipc-url-cond-wrap');
		var $box = $wrap.find('.wcipc-url-cond-box').first();
		if (show) {
			if (!$wrap.find('.wcipc-url-cond-row').length) {
				appendUrlCondRow($wrap);
			}
			$box.stop(true, true).slideDown(150);
		} else {
			$box.stop(true, true).slideUp(130);
		}
	});

	$(document).on('click', '.wcipc-url-cond-add', function () {
		var $wrap = $(this).closest('.wcipc-url-cond-wrap');
		var $row = appendUrlCondRow($wrap);
		if ($row && $row.length) {
			$row.find('.wcipc-url-cond-value').trigger('focus');
		}
		var $ruleCard = $wrap.closest('.wcipc-cs-rule-card');
		if ($ruleCard.length) syncCsRuleSummary($ruleCard);
		markDirty(resolveTrackedForm(this));
	});

	$(document).on('click', '.wcipc-url-cond-remove', function () {
		var $row = $(this).closest('.wcipc-url-cond-row');
		var $ruleCard = $row.closest('.wcipc-cs-rule-card');
		var ownerForm = resolveTrackedForm(this);
		$row.remove();
		if ($ruleCard.length) syncCsRuleSummary($ruleCard);
		markDirty(ownerForm);
	});

	$(document).on('change', '.wcipc-url-cond-target', function () {
		var target = String($(this).val() || 'path');
		var ph = (target === 'url')
			? 'e.g. https://yoursite.com/promo/?utm_source=fb'
			: 'e.g. /checkout/ or /product/item/';
		$(this).closest('.wcipc-url-cond-row').find('.wcipc-url-cond-value').attr('placeholder', ph);
	});

	$(document).on('input change', '.wcipc-cs-rule-label, .wcipc-url-cond-target, .wcipc-url-cond-operator, .wcipc-url-cond-value', function () {
		var $ruleCard = $(this).closest('.wcipc-cs-rule-card');
		if ($ruleCard.length) {
			syncCsRuleSummary($ruleCard);
		}
	});

	$(document).on('click', '#wcipc-cs-add-rule-btn', function () {
		var $parentCard = $('#wcipc-cs-conditional-rules-card');
		if ($parentCard.hasClass('is-collapsed')) {
			toggleCollapsibleScriptCard($parentCard, true);
		}
		var $container = $('#wcipc-cs-rules-container');
		var tpl = $('#wcipc-cs-rule-template').html() || '';
		if (!$container.length || !tpl) return;

		var ruleIdx = parseInt($container.attr('data-next-rule-idx') || '0', 10);
		if (isNaN(ruleIdx)) ruleIdx = $container.children('.wcipc-cs-rule-card').length;
		$container.attr('data-next-rule-idx', ruleIdx + 1);
		$container.find('.wcipc-cs-rules-empty').remove();

		var uid = ruleIdx + '_' + Date.now();
		var html = tpl.replace(/__RULE_IDX__/g, String(ruleIdx)).replace(/__RULE_UID__/g, uid);
		var $newRule = $(html);
		$container.append($newRule);

		if (typeof initDynamicIdeWindow === 'function') {
			$newRule.find('.wcipc-ide-window').each(function () {
				initDynamicIdeWindow(this);
			});
		}
		syncCsRuleSummary($newRule);
		markDirty(document.getElementById('wcipc-custom-scripts-form'));
		setTimeout(function () {
			var $valInput = $newRule.find('.wcipc-url-cond-value').first();
			if ($valInput.length) $valInput.trigger('focus');
		}, 120);
	});

	$(document).on('click', '.wcipc-cs-remove-rule', function () {
		var $card = $(this).closest('.wcipc-cs-rule-card');
		var $container = $('#wcipc-cs-rules-container');
		$card.find('.wcipc-ide-window').each(function () {
			var fid = String($(this).data('editor-id') || '');
			if (fid && csEditors[fid]) {
				delete csEditors[fid];
			}
		});
		$card.remove();
		if (!$container.find('.wcipc-cs-rule-card').length) {
			$container.html('<div class="wcipc-sp-rules-empty wcipc-cs-rules-empty"><p>No conditional Page Path / URL script rules added yet. Click "+ Add Conditional Script Rule" above to target specific pages or URL patterns.</p></div>');
		}
		markDirty(document.getElementById('wcipc-custom-scripts-form'));
	});

	// 18. SwiftSlide Product Media Slider Settings & Live Preview (Product Direct Checkout & Catalog Customizer)
	(function initGallerySliderCards() {
		var $cards = $('[data-gallery-slider-card="1"]');
		if (!$cards.length) return;

		function buildSampleSlideSvg(bg1, bg2, badgeText, titleText, shapeType) {
			var shapeSvg = '';
			if (shapeType === 'bottle') {
				shapeSvg = '<rect x="165" y="95" width="70" height="28" rx="6" fill="#0f172a" opacity="0.82"/>' +
					'<rect x="138" y="128" width="124" height="176" rx="22" fill="#ffffff" fill-opacity="0.92" stroke="#cbd5e1" stroke-width="3"/>' +
					'<rect x="158" y="164" width="84" height="58" rx="10" fill="#ea580c" fill-opacity="0.16"/>' +
					'<circle cx="200" cy="193" r="14" fill="#ea580c" fill-opacity="0.85"/>';
			} else if (shapeType === 'angle') {
				shapeSvg = '<g transform="rotate(-10 200 200)">' +
					'<rect x="142" y="112" width="116" height="176" rx="20" fill="#ffffff" fill-opacity="0.94" stroke="#cbd5e1" stroke-width="3"/>' +
					'<line x1="162" y1="158" x2="238" y2="158" stroke="#94a3b8" stroke-width="6" stroke-linecap="round"/>' +
					'<line x1="162" y1="182" x2="220" y2="182" stroke="#cbd5e1" stroke-width="5" stroke-linecap="round"/>' +
					'<rect x="162" y="212" width="76" height="44" rx="10" fill="#4f46e5" fill-opacity="0.18"/>' +
					'</g>';
			} else if (shapeType === 'detail') {
				shapeSvg = '<circle cx="200" cy="190" r="88" fill="#ffffff" fill-opacity="0.92" stroke="#cbd5e1" stroke-width="3"/>' +
					'<circle cx="200" cy="190" r="56" fill="#10b981" fill-opacity="0.16" stroke="#10b981" stroke-width="2.5" stroke-dasharray="6 5"/>' +
					'<path d="M182 190 L196 204 L222 174" fill="none" stroke="#059669" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/>';
			} else {
				shapeSvg = '<rect x="120" y="128" width="160" height="132" rx="18" fill="#ffffff" fill-opacity="0.94" stroke="#cbd5e1" stroke-width="3"/>' +
					'<path d="M120 165 L200 202 L280 165" fill="none" stroke="#94a3b8" stroke-width="3"/>' +
					'<rect x="176" y="106" width="48" height="22" rx="6" fill="#f59e0b" fill-opacity="0.88"/>';
			}

			var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400" viewBox="0 0 400 400">' +
				'<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">' +
				'<stop offset="0%" stop-color="' + bg1 + '"/><stop offset="100%" stop-color="' + bg2 + '"/>' +
				'</linearGradient></defs>' +
				'<rect width="400" height="400" fill="url(#g)"/>' +
				shapeSvg +
				'<rect x="24" y="24" width="118" height="28" rx="14" fill="#0f172a" fill-opacity="0.72"/>' +
				'<text x="83" y="42" text-anchor="middle" font-family="system-ui,-apple-system,sans-serif" font-size="12" font-weight="700" fill="#ffffff">' + badgeText + '</text>' +
				'<text x="200" y="352" text-anchor="middle" font-family="system-ui,-apple-system,sans-serif" font-size="15" font-weight="700" fill="#334155">' + titleText + '</text>' +
				'</svg>';
			return 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg);
		}

		var sampleSlides = [
			{ url: buildSampleSlideSvg('#fff7ed', '#fed7aa', 'MAIN IMAGE', 'Product Front View', 'bottle'), alt: 'Product Front View' },
			{ url: buildSampleSlideSvg('#eef2ff', '#c7d2fe', 'GALLERY #1', 'Side Angle View', 'angle'), alt: 'Side Angle View' },
			{ url: buildSampleSlideSvg('#ecfdf5', '#a7f3d0', 'GALLERY #2', 'Close-Up Quality Detail', 'detail'), alt: 'Close-Up Quality Detail' },
			{ url: buildSampleSlideSvg('#fefce8', '#fde68a', 'GALLERY #3', 'Packaging &amp; Box View', 'box'), alt: 'Packaging View' }
		];

		function resolveRatioCss(preset, cw, ch) {
			if (preset === 'custom') {
				var w = Math.max(1, Math.min(100, parseInt(cw, 10) || 1));
				var h = Math.max(1, Math.min(100, parseInt(ch, 10) || 1));
				return w + ' / ' + h;
			}
			var parts = String(preset || '1:1').split(':');
			if (parts.length === 2) {
				return (parseInt(parts[0], 10) || 1) + ' / ' + (parseInt(parts[1], 10) || 1);
			}
			return '1 / 1';
		}

		function resolveRatioLabel(preset, cw, ch) {
			if (preset === 'custom') {
				return (parseInt(cw, 10) || 1) + ':' + (parseInt(ch, 10) || 1);
			}
			return String(preset || '1:1');
		}

		function readCardState($card) {
			var getVal = function (key, fallback) {
				var $checked = $card.find('[data-gs-setting="' + key + '"][type="radio"]:checked');
				if ($checked.length) return $checked.val();
				var $el = $card.find('[data-gs-setting="' + key + '"]');
				if (!$el.length) return fallback;
				if ($el.attr('type') === 'checkbox') return $el.is(':checked');
				return $el.val();
			};

			var slidesToShow = Math.max(1, Math.min(2, parseInt(getVal('slides_to_show', 1), 10) || 1));
			var gapVal = parseInt(getVal('gap', 10), 10);
			if (isNaN(gapVal)) gapVal = 10;
			var ratio = String(getVal('aspect_ratio', '1:1') || '1:1');
			var cw = Math.max(1, Math.min(100, parseInt(getVal('custom_ratio_w', 1), 10) || 1));
			var ch = Math.max(1, Math.min(100, parseInt(getVal('custom_ratio_h', 1), 10) || 1));
			var speed = Math.max(500, Math.min(20000, parseInt(getVal('speed', 3000), 10) || 3000));
			var tSpeed = Math.max(150, Math.min(2000, parseInt(getVal('transition_speed', 450), 10) || 450));
			var radius = parseInt(getVal('border_radius', 12), 10);
			if (isNaN(radius)) radius = 12;
			var maxW = parseInt(getVal('max_width', 0), 10);
			if (isNaN(maxW)) maxW = 0;

			return {
				enabled: $card.find('.wcipc-gs-master-toggle').is(':checked'),
				slidesToShow: slidesToShow,
				gap: Math.max(0, Math.min(32, gapVal)),
				ratio: ratio,
				cw: cw,
				ch: ch,
				ratioCss: resolveRatioCss(ratio, cw, ch),
				ratioLabel: resolveRatioLabel(ratio, cw, ch),
				speed: speed,
				transitionSpeed: tSpeed,
				autoplay: Boolean(getVal('autoplay', true)),
				loop: Boolean(getVal('loop', true)),
				touchDrag: Boolean(getVal('touch_drag', true)),
				mouseDrag: Boolean(getVal('mouse_drag', true)),
				pauseOnHover: Boolean(getVal('pause_on_hover', false)),
				hoverMove: Boolean(getVal('hover_move', false)),
				showDots: Boolean(getVal('show_dots', true)),
				keyboardNav: Boolean(getVal('keyboard_nav', true)),
				zoomEnabled: Boolean(getVal('zoom', true)),
				arrowsMode: String(getVal('arrows_mode', 'hover') || 'hover'),
				imageFit: String(getVal('image_fit', 'cover') || 'cover') === 'contain' ? 'contain' : 'cover',
				borderRadius: Math.max(0, Math.min(48, radius)),
				maxWidth: Math.max(0, Math.min(2400, maxW)),
				accentColor: String(getVal('accent_color', '#ea580c') || '#ea580c')
			};
		}

		function rebuildCardPreview($card) {
			var prevInst = $card.data('ssPreviewInst');
			if (prevInst && typeof prevInst.destroy === 'function') {
				prevInst.destroy();
				$card.data('ssPreviewInst', null);
			}

			var st = readCardState($card);
			var ctx = String($card.attr('data-gs-context') || 'product');

			$card.find('[data-gs-display="slides_to_show"]').text(st.slidesToShow);
			$card.find('[data-gs-display="gap"]').text(st.gap);
			$card.find('[data-gs-display="speed"]').text(st.speed);
			$card.find('[data-gs-display="transition_speed"]').text(st.transitionSpeed);
			$card.find('[data-gs-display="border_radius"]').text(st.borderRadius);
			$card.find('[data-gs-display="max_width"]').text(st.maxWidth);
			$card.find('.wcipc-gs-gap-field').toggle(st.slidesToShow === 2);
			$card.find('.wcipc-gs-custom-ratio-row').toggle(st.ratio === 'custom');

			$card.find('.wcipc-gs-meta-pill').text(
				st.slidesToShow + (st.slidesToShow === 1 ? ' slide' : ' slides') + ' · ' + st.ratioLabel + ' · ' + st.speed + 'ms'
			);

			if (!st.enabled) {
				$card.find('.wcipc-gs-preview-mount').empty();
				return;
			}

			var $mount = $card.find('.wcipc-gs-preview-mount');
			if (!$mount.length) return;

			var jsConfig = {
				desktopSlidesToShow: st.slidesToShow,
				mobileSlidesToShow: st.slidesToShow,
				mobileBreakpoint: 768,
				desktopSpeed: st.speed,
				mobileSpeed: st.speed,
				desktopTransitionSpeed: st.transitionSpeed,
				mobileTransitionSpeed: st.transitionSpeed,
				desktopGap: st.gap,
				mobileGap: st.gap,
				desktopRatio: st.ratioCss,
				mobileRatio: st.ratioCss,
				autoplay: st.autoplay,
				loop: st.loop,
				touchDrag: st.touchDrag,
				mouseDrag: st.mouseDrag,
				pauseOnHover: st.pauseOnHover,
				hoverMove: st.hoverMove,
				arrowsMode: st.arrowsMode,
				showDots: st.showDots,
				keyboardNav: st.keyboardNav,
				zoomEnabled: (ctx === 'product' && st.zoomEnabled)
			};

			var maxWStyle = (ctx === 'product' && st.maxWidth > 0) ? Math.min(st.maxWidth, 340) + 'px' : '100%';
			var inlineStyle = [
				'--ss-desktop-cols:' + st.slidesToShow,
				'--ss-mobile-cols:' + st.slidesToShow,
				'--ss-desktop-ratio:' + st.ratioCss,
				'--ss-mobile-ratio:' + st.ratioCss,
				'--ss-desktop-gap:' + (st.slidesToShow === 1 ? 0 : st.gap) + 'px',
				'--ss-mobile-gap:' + (st.slidesToShow === 1 ? 0 : st.gap) + 'px',
				'--ss-radius:' + st.borderRadius + 'px',
				'--ss-fit:' + st.imageFit,
				'--ss-accent:' + st.accentColor,
				'--ss-max-width:' + maxWStyle
			].join(';');

			var slidesHtml = sampleSlides.map(function (sl, idx) {
				return '<div class="swiftslide-slide" data-slide-index="' + idx + '">' +
					'<div class="swiftslide-media">' +
						'<img class="swiftslide-img" src="' + sl.url + '" alt="' + escapeHtml(sl.alt) + '" draggable="false" />' +
					'</div>' +
				'</div>';
			}).join('');

			var arrowsHtml = st.arrowsMode !== 'none'
				? '<button type="button" class="swiftslide-arrow swiftslide-prev" aria-label="Previous slide">' +
					'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>' +
				  '</button>' +
				  '<button type="button" class="swiftslide-arrow swiftslide-next" aria-label="Next slide">' +
					'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>' +
				  '</button>'
				: '';

			var zoomBtnHtml = (ctx === 'product' && st.zoomEnabled)
				? '<button type="button" class="swiftslide-zoom-btn" aria-label="Zoom in image" title="Zoom In / Out">' +
					'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>' +
				  '</button>'
				: '';

			var dotsHtml = st.showDots ? '<div class="swiftslide-dots" role="tablist"></div>' : '';
			var roleCls = ctx === 'catalog'
				? 'swiftslide-product-media swiftslide-product-card'
				: ('swiftslide-product-media swiftslide-product-gallery' + (st.zoomEnabled ? ' ss-zoom-enabled' : ''));

			$mount.html(
				'<div class="swiftslide-root ss-arrows-' + escapeHtml(st.arrowsMode) + ' ' + roleCls + '" ' +
					'style="' + escapeHtml(inlineStyle) + '" ' +
					'data-manual-init="true" tabindex="0">' +
					'<div class="swiftslide-stage">' +
						'<div class="swiftslide-viewport"><div class="swiftslide-track">' + slidesHtml + '</div></div>' +
						arrowsHtml +
						zoomBtnHtml +
					'</div>' +
					dotsHtml +
				'</div>'
			);

			var rootEl = $mount.find('.swiftslide-root')[0];
			if (rootEl && typeof window.SwiftSlide === 'function') {
				$card.data('ssPreviewInst', new window.SwiftSlide(rootEl, jsConfig));
			}
		}

		function scheduleCardPreview($card) {
			var t = $card.data('ssPreviewTimer');
			if (t) clearTimeout(t);
			$card.data('ssPreviewTimer', setTimeout(function () {
				rebuildCardPreview($card);
			}, 55));
		}

		$cards.each(function () {
			var $card = $(this);
			var $colorInput = $card.find('.wcipc-gs-color-field');
			if ($.fn.wpColorPicker && $colorInput.length) {
				$colorInput.wpColorPicker({
					change: function () {
						markDirty($card.closest('form')[0]);
						setTimeout(function () { scheduleCardPreview($card); }, 40);
					},
					clear: function () {
						markDirty($card.closest('form')[0]);
						setTimeout(function () { scheduleCardPreview($card); }, 40);
					}
				});
			}
			rebuildCardPreview($card);
		});

		$(document).on('change', '.wcipc-gs-master-toggle', function () {
			var $card = $(this).closest('[data-gallery-slider-card="1"]');
			var $body = $card.find('.wcipc-gs-body');
			if ($(this).is(':checked')) {
				$body.slideDown(180, function () {
					rebuildCardPreview($card);
				});
			} else {
				$body.slideUp(160, function () {
					rebuildCardPreview($card);
				});
			}
		});

		$(document).on('input change', '[data-gallery-slider-card="1"] [data-gs-setting]', function () {
			var $el = $(this);
			var $card = $el.closest('[data-gallery-slider-card="1"]');
			if ($el.attr('type') === 'radio' && $el.is(':checked')) {
				$el.closest('.wcipc-gs-count-selector, .wcipc-gs-ratio-grid').find('label').removeClass('is-selected');
				$el.closest('label').addClass('is-selected');
			}
			scheduleCardPreview($card);
		});

		$(document).on('click', '.wcipc-gs-swatch', function () {
			var color = $(this).attr('data-gs-swatch');
			var $card = $(this).closest('[data-gallery-slider-card="1"]');
			var $input = $card.find('.wcipc-gs-color-field');
			if (!color || !$input.length) return;
			if ($input.hasClass('wp-color-picker')) {
				$input.wpColorPicker('color', color);
			} else {
				$input.val(color).trigger('change');
			}
			markDirty($card.closest('form')[0]);
		});

		$(document).on('click', '.wcipc-gs-restart-btn', function () {
			var $card = $(this).closest('[data-gallery-slider-card="1"]');
			rebuildCardPreview($card);
			showToast('Slider preview restarted.');
		});
	})();

	initSortableTables();
	syncDefaultRadios();
	updateButtonPreview();
	updateCodPreview();
});

/* ==========================================================================
   FunnelCrafts — Integrated Sliders Studio Directory & Quick-Copy Helpers
   ========================================================================== */
(function ($) {
	'use strict';

	$(document).on('input', '#fc-sliders-search', function () {
		var q = ($(this).val() || '').toLowerCase().trim();
		var visible = 0;
		$('.fc-slider-card').each(function () {
			var $card = $(this);
			var hay = ($card.attr('data-search') || '').toLowerCase();
			var match = !q || hay.indexOf(q) !== -1;
			$card.toggle(match);
			if (match) visible++;
		});
		$('#fc-sliders-no-match').toggle(visible === 0 && $('.fc-slider-card').length > 0);
	});

	$(document).on('click', '.fc-copy-slider-sc', function (e) {
		e.preventDefault();
		var $btn = $(this);
		var sc = $btn.attr('data-shortcode') || '';
		if (!sc) return;

		function onCopied() {
			var $lbl = $btn.find('.fc-copy-lbl');
			var orig = $lbl.data('orig') || $lbl.text();
			$lbl.data('orig', orig);
			$lbl.text((window.wcipcAdminI18n && window.wcipcAdminI18n.copied) || 'Copied!');
			$btn.addClass('is-copied');
			setTimeout(function () {
				$lbl.text(orig);
				$btn.removeClass('is-copied');
			}, 1500);
			var $toast = $('#wcipc-toast');
			if ($toast.length) {
				$toast.find('.wcipc-toast-msg').text('Copied slider shortcode: ' + sc);
				$toast.addClass('is-visible');
				clearTimeout(window.__fcSliderToastTimer);
				window.__fcSliderToastTimer = setTimeout(function () {
					$toast.removeClass('is-visible');
				}, 2400);
			}
		}

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(sc).then(onCopied).catch(function () {
				var ta = document.createElement('textarea');
				ta.value = sc;
				document.body.appendChild(ta);
				ta.select();
				document.execCommand('copy');
				document.body.removeChild(ta);
				onCopied();
			});
		} else {
			var ta = document.createElement('textarea');
			ta.value = sc;
			document.body.appendChild(ta);
			ta.select();
			document.execCommand('copy');
			document.body.removeChild(ta);
			onCopied();
		}
	});
})(jQuery);

/* ==========================================================================
   FunnelCrafts — Individual Slider JSON Export & Chunked AJAX Import Modal
   ========================================================================== */
(function ($) {
	'use strict';

	function escHtml(str) {
		return String(str || '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function showToast(msg) {
		var $toast = $('#wcipc-toast');
		if (!$toast.length) return;
		$toast.find('.wcipc-toast-msg').text(msg);
		$toast.addClass('is-visible');
		clearTimeout(window.__fcSliderToastTimer);
		window.__fcSliderToastTimer = setTimeout(function () {
			$toast.removeClass('is-visible');
		}, 2600);
	}

	$(document).on('click', '.fc-export-slider-btn', function () {
		var name = $(this).attr('data-slider-name') || 'slider';
		showToast('Preparing JSON export for "' + name + '"…');
	});

	function closeSliderImportModal() {
		$('#fc-slider-import-modal-backdrop').removeClass('is-open').attr('aria-hidden', 'true');
	}

	function resetSliderImportModal() {
		var $form = $('#fc-slider-import-form');
		if ($form.length) $form[0].reset();
		$('#fc-slider-import-dropzone').removeClass('is-ready is-dragover');
		$('#fc-slider-dropzone-text').text('Click to choose or drag & drop slider .json file');
		$('#fc-slider-dropzone-sub').text('Supports FunnelCrafts slider exports (and funnel exports containing sliders) up to 20 MB');
		$('#fc-slider-import-preview').hide().empty();
		$('#fc-slider-import-error-inline').hide().empty();
		$('#fc-slider-import-progress').hide();
		$('#fc-slider-import-cancel, #fc-slider-import-close-x').prop('disabled', false);
		$('#fc-slider-import-submit').prop('disabled', true).find('span').text('Import Slider');
		$('#fc-toggle-slider-import-opts').attr('aria-expanded', 'false');
		$('#fc-slider-import-opts-wrap').hide();
	}

	function setSliderProgress(pct, label) {
		var p = Math.max(0, Math.min(100, Math.round(pct)));
		$('#fc-slider-import-progress').show();
		$('#fc-slider-import-progress-pct').text(p + '%');
		$('#fc-slider-import-progress-fill').css('width', p + '%');
		if (label) {
			$('#fc-slider-import-progress-label').text(label);
		}
	}

	function failSliderImport(msg) {
		$('#fc-slider-import-progress').hide();
		$('#fc-slider-import-error-inline').text(msg || 'Slider import failed. Please try again.').show();
		$('#fc-slider-import-submit').prop('disabled', false).find('span').text('Import Slider');
		$('#fc-slider-import-cancel, #fc-slider-import-close-x').prop('disabled', false);
	}

	function inspectSliderFile(file) {
		var $err = $('#fc-slider-import-error-inline');
		var $prev = $('#fc-slider-import-preview');
		var $submit = $('#fc-slider-import-submit');
		var $zone = $('#fc-slider-import-dropzone');

		$err.hide().empty();
		$prev.hide().empty();
		$submit.prop('disabled', true);
		$zone.removeClass('is-ready');

		if (!file) return;
		if (!/\.json$/i.test(file.name)) {
			$err.text('Please select a valid FunnelCrafts .json slider file.').show();
			return;
		}

		var reader = new FileReader();
		reader.onload = function (ev) {
			try {
				var parsed = JSON.parse(String(ev.target.result || ''));
				var sliders = [];
				if (parsed && (parsed.schema === 'funnelcrafts-slider-v1' || parsed.schema === 'FunnelCrafts-slider-v1') && parsed.slider && typeof parsed.slider === 'object') {
					sliders = [parsed.slider];
				} else if (parsed && Array.isArray(parsed.sliders) && parsed.sliders.length > 0) {
					sliders = parsed.sliders.filter(function (s) { return s && typeof s === 'object'; });
				}

				if (!sliders.length) {
					$err.text('This JSON file does not contain a valid FunnelCrafts slider export.').show();
					return;
				}

				var primary = sliders[0];
				var sTitle = primary.title || 'Imported Slider';
				var totalSlides = 0;
				sliders.forEach(function (sl) {
					if (sl && Array.isArray(sl.slides)) totalSlides += sl.slides.length;
				});

				var st = primary.settings || {};
				var dCols = st.desktop_slides_to_show || 3;
				var dRatio = st.desktop_aspect_ratio === 'custom'
					? ((st.desktop_custom_ratio_w || 16) + ':' + (st.desktop_custom_ratio_h || 9))
					: (st.desktop_aspect_ratio || '16:9');
				var mRatio = st.mobile_aspect_ratio === 'custom'
					? ((st.mobile_custom_ratio_w || 4) + ':' + (st.mobile_custom_ratio_h || 5))
					: (st.mobile_aspect_ratio || '4:5');

				$zone.addClass('is-ready');
				$('#fc-slider-dropzone-text').text(file.name);
				$('#fc-slider-dropzone-sub').text((file.size / 1024).toFixed(1) + ' KB · Valid FunnelCrafts Slider Export');

				var heading = sliders.length > 1
					? (sTitle + ' (+' + (sliders.length - 1) + ' more)')
					: sTitle;

				var pillsHtml =
					(sliders.length > 1 ? '<span class="wcipc-import-preview-pill">Sliders: ' + sliders.length + '</span>' : '') +
					'<span class="wcipc-import-preview-pill">Slides: ' + totalSlides + '</span>' +
					'<span class="wcipc-import-preview-pill">Desktop: ' + escHtml(dCols + ' up · ' + dRatio) + '</span>' +
					'<span class="wcipc-import-preview-pill">Mobile: ' + escHtml('1 up · ' + mRatio) + '</span>';

				$prev
					.html('<div class="wcipc-import-preview-title">' + escHtml(heading) + '</div><div class="wcipc-import-preview-pills">' + pillsHtml + '</div>')
					.show();

				$submit.prop('disabled', false);
			} catch (e) {
				$err.text('Could not parse this JSON file. Please choose a valid FunnelCrafts slider export.').show();
			}
		};
		reader.readAsText(file);
	}

	$(document).on('click', '#fc-open-slider-import-modal, .fc-open-slider-import-trigger', function () {
		resetSliderImportModal();
		$('#fc-slider-import-modal-backdrop').addClass('is-open').attr('aria-hidden', 'false');
	});

	$(document).on('click', '#fc-slider-import-cancel, #fc-slider-import-close-x', closeSliderImportModal);
	$(document).on('click', '#fc-slider-import-modal-backdrop', function (e) {
		if ($(e.target).is('#fc-slider-import-modal-backdrop')) {
			closeSliderImportModal();
		}
	});
	$(document).on('keydown', function (e) {
		if (e.key === 'Escape' && $('#fc-slider-import-modal-backdrop').hasClass('is-open')) {
			closeSliderImportModal();
		}
	});

	$(document).on('click', '#fc-toggle-slider-import-opts', function () {
		var $btn = $(this);
		var expanded = $btn.attr('aria-expanded') === 'true';
		$btn.attr('aria-expanded', expanded ? 'false' : 'true');
		$('#fc-slider-import-opts-wrap').slideToggle(150, function () {
			if (!expanded) {
				$('#fc_slider_import_name').trigger('focus');
			}
		});
	});

	$(document).on('change', '#fc_slider_import_file', function () {
		var files = this.files;
		inspectSliderFile(files && files[0] ? files[0] : null);
	});

	$(document).on('dragover dragenter', '#fc-slider-import-dropzone', function (e) {
		e.preventDefault();
		$(this).addClass('is-dragover');
	});
	$(document).on('dragleave drop', '#fc-slider-import-dropzone', function (e) {
		e.preventDefault();
		$(this).removeClass('is-dragover');
		if (e.type === 'drop' && e.originalEvent && e.originalEvent.dataTransfer && e.originalEvent.dataTransfer.files.length) {
			var fileInput = document.getElementById('fc_slider_import_file');
			if (fileInput) {
				fileInput.files = e.originalEvent.dataTransfer.files;
				inspectSliderFile(fileInput.files[0]);
			}
		}
	});

	$(document).on('submit', '#fc-slider-import-form', function (e) {
		var ajaxUrl = (window.wcipcAdminI18n && window.wcipcAdminI18n.ajaxUrl) || window.ajaxurl || '';
		if (!ajaxUrl || typeof window.FormData === 'undefined') {
			$('#fc-slider-import-submit').prop('disabled', true).find('span').text('Importing Slider…');
			return;
		}

		e.preventDefault();

		var formEl = this;
		var nonce = $(formEl).find('input[name="_wpnonce"]').val() || '';
		var $btn = $('#fc-slider-import-submit');

		$('#fc-slider-import-error-inline').hide().empty();
		$btn.prop('disabled', true).find('span').text('Importing Slider & Images…');
		$('#fc-slider-import-cancel, #fc-slider-import-close-x').prop('disabled', true);
		setSliderProgress(8, 'Step 1/3: Uploading & validating slider JSON…');

		var fd = new FormData(formEl);
		fd.set('action', 'wcipc_import_slider_init');

		function runSliderFinalize(jobId) {
			setSliderProgress(90, 'Step 3/3: Creating slider & applying Desktop/Mobile settings…');
			$.ajax({
				url: ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: { action: 'wcipc_import_slider_finalize', _wpnonce: nonce, job_id: jobId },
				success: function (res) {
					if (!res || !res.success || !res.data) {
						failSliderImport((res && res.data && res.data.message) ? res.data.message : 'Failed to finalize slider import.');
						return;
					}
					setSliderProgress(100, 'Slider imported! Redirecting…');
					window.location.href = res.data.redirect_url;
				},
				error: function (xhr) {
					var errMsg = 'Server error during slider finalization (HTTP ' + (xhr.status || '0') + ').';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errMsg = xhr.responseJSON.data.message;
					}
					failSliderImport(errMsg);
				}
			});
		}

		function runSliderMediaBatch(jobId, totalImages) {
			if (!totalImages || totalImages <= 0) {
				runSliderFinalize(jobId);
				return;
			}
			$.ajax({
				url: ajaxUrl,
				type: 'POST',
				dataType: 'json',
				data: { action: 'wcipc_import_slider_media_batch', _wpnonce: nonce, job_id: jobId },
				success: function (res) {
					if (!res || !res.success || !res.data) {
						failSliderImport((res && res.data && res.data.message) ? res.data.message : 'Slide image sync failed.');
						return;
					}
					var doneCount = res.data.processed || 0;
					var totalCount = res.data.total || totalImages;
					var pct = 15 + Math.round((doneCount / Math.max(1, totalCount)) * 70);
					setSliderProgress(pct, 'Step 2/3: Importing slide images (' + doneCount + '/' + totalCount + ')…');
					if (res.data.done) {
						runSliderFinalize(jobId);
					} else {
						runSliderMediaBatch(jobId, totalCount);
					}
				},
				error: function (xhr) {
					var errMsg = 'Server error while importing slide images (HTTP ' + (xhr.status || '0') + ').';
					if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
						errMsg = xhr.responseJSON.data.message;
					}
					failSliderImport(errMsg);
				}
			});
		}

		$.ajax({
			url: ajaxUrl,
			type: 'POST',
			data: fd,
			processData: false,
			contentType: false,
			dataType: 'json',
			success: function (res) {
				if (!res || !res.success || !res.data || !res.data.job_id) {
					failSliderImport((res && res.data && res.data.message) ? res.data.message : 'Could not initialize slider import.');
					return;
				}
				var jobId = res.data.job_id;
				var totalImages = res.data.total_images || 0;
				setSliderProgress(15, totalImages > 0 ? ('Step 2/3: Importing slide images (0/' + totalImages + ')…') : 'Step 3/3: Creating slider…');
				runSliderMediaBatch(jobId, totalImages);
			},
			error: function (xhr) {
				var errMsg = 'Failed to upload slider JSON (HTTP ' + (xhr.status || '0') + ').';
				if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
					errMsg = xhr.responseJSON.data.message;
				}
				failSliderImport(errMsg);
			}
		});
	});
})(jQuery);
