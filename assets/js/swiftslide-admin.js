/**
 * SwiftSlide Studio — Admin Dashboard Live Preview & Slide Manager Controller
 */
(function ($, window, document) {
	'use strict';

	if (typeof window.SwiftSlideAdminData === 'undefined') {
		return;
	}

	var data = window.SwiftSlideAdminData;
	var i18n = data.i18n || {};

	var state = {
		slides: Array.isArray(data.slides) ? data.slides.slice() : [],
		settings: Object.assign({}, data.settings || {}),
		previewMode: 'desktop',
		editingIndex: -1,
		previewInstance: null,
		mediaFrame: null,
		rebuildTimer: null,
		toastTimer: null
	};

	function escapeHtml(str) {
		return String(str || '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function resolveAspectRatioCss(preset, customW, customH) {
		if (preset === 'custom') {
			var w = Math.max(1, Math.min(100, parseInt(customW, 10) || 16));
			var h = Math.max(1, Math.min(100, parseInt(customH, 10) || 9));
			return w + ' / ' + h;
		}
		var parts = String(preset || '16:9').split(':');
		if (parts.length === 2) {
			return (parseInt(parts[0], 10) || 16) + ' / ' + (parseInt(parts[1], 10) || 9);
		}
		return '16 / 9';
	}

	function resolveRatioLabel(preset, customW, customH) {
		if (preset === 'custom') {
			return (parseInt(customW, 10) || 16) + ':' + (parseInt(customH, 10) || 9);
		}
		return String(preset || '16:9');
	}

	function showToast(message) {
		var $toast = $('#ss-toast');
		if (!$toast.length) {
			return;
		}
		clearTimeout(state.toastTimer);
		$toast.text(message).addClass('is-visible');
		state.toastTimer = setTimeout(function () {
			$toast.removeClass('is-visible');
		}, 2100);
	}

	function syncHiddenInput() {
		var payload = state.slides.map(function (item) {
			return {
				id: parseInt(item.id, 10) || 0,
				url: item.url || '',
				alt: item.alt || '',
				caption: item.caption || '',
				link: item.link || '',
				target: item.target === '_blank' ? '_blank' : '_self'
			};
		});
		$('#swiftslide-slides-json').val(JSON.stringify(payload));
	}

	function updatePreviewMetaPill() {
		var s = state.settings;
		var text = '';
		if (state.previewMode === 'mobile') {
			var mCols = Math.max(1, Math.min(2, parseInt(s.mobile_slides_to_show, 10) || 1));
			var mRatio = resolveRatioLabel(s.mobile_aspect_ratio, s.mobile_custom_ratio_w, s.mobile_custom_ratio_h);
			text = mCols + (mCols === 1 ? ' slide' : ' slides') + ' · ' + mRatio + ' · ' + s.mobile_speed + 'ms';
		} else {
			var dRatio = resolveRatioLabel(s.desktop_aspect_ratio, s.desktop_custom_ratio_w, s.desktop_custom_ratio_h);
			var cols = parseInt(s.desktop_slides_to_show, 10) || 3;
			text = cols + (cols === 1 ? ' slide' : ' slides') + ' · ' + dRatio + ' · ' + s.desktop_speed + 'ms';
		}
		$('#ss-preview-meta-pill').text(text);
	}

	function destroyPreviewInstance() {
		if (state.previewInstance) {
			state.previewInstance.destroy();
			state.previewInstance = null;
		}
	}

	function renderLivePreview() {
		destroyPreviewInstance();
		updatePreviewMetaPill();

		var $mount = $('#ss-live-preview-mount');
		var $empty = $('#ss-preview-empty');

		if (!state.slides.length) {
			$mount.empty().hide();
			$empty.show();
			return;
		}

		$empty.hide();
		$mount.show();

		var s = state.settings;
		var desktopRatioCss = resolveAspectRatioCss(s.desktop_aspect_ratio, s.desktop_custom_ratio_w, s.desktop_custom_ratio_h);
		var mobileRatioCss = resolveAspectRatioCss(s.mobile_aspect_ratio, s.mobile_custom_ratio_w, s.mobile_custom_ratio_h);
		var maxWidthCss = parseInt(s.max_width, 10) > 0 ? parseInt(s.max_width, 10) + 'px' : '100%';

		var mCols = Math.max(1, Math.min(2, parseInt(s.mobile_slides_to_show, 10) || 1));
		var mGap = (s.mobile_gap === undefined || s.mobile_gap === '') ? 10 : (parseInt(s.mobile_gap, 10) || 0);

		var jsConfig = {
			desktopSlidesToShow: parseInt(s.desktop_slides_to_show, 10) || 3,
			mobileSlidesToShow: mCols,
			mobileBreakpoint: parseInt(s.mobile_breakpoint, 10) || 768,
			desktopSpeed: parseInt(s.desktop_speed, 10) || 3500,
			mobileSpeed: parseInt(s.mobile_speed, 10) || 3000,
			desktopTransitionSpeed: parseInt(s.desktop_transition_speed, 10) || 600,
			mobileTransitionSpeed: parseInt(s.mobile_transition_speed, 10) || 450,
			desktopGap: parseInt(s.desktop_gap, 10) || 0,
			mobileGap: mGap,
			desktopRatio: desktopRatioCss,
			mobileRatio: mobileRatioCss,
			autoplay: Boolean(s.autoplay),
			loop: Boolean(s.loop),
			touchDrag: Boolean(s.touch_drag),
			mouseDrag: Boolean(s.mouse_drag),
			pauseOnHover: Boolean(s.pause_on_hover),
			hoverMove: Boolean(s.hover_move),
			arrowsMode: s.arrows_mode || 'hover',
			showDots: Boolean(s.show_dots),
			keyboardNav: Boolean(s.keyboard_nav)
		};

		var inlineStyle = [
			'--ss-desktop-cols:' + jsConfig.desktopSlidesToShow,
			'--ss-mobile-cols:' + jsConfig.mobileSlidesToShow,
			'--ss-desktop-ratio:' + desktopRatioCss,
			'--ss-mobile-ratio:' + mobileRatioCss,
			'--ss-desktop-gap:' + jsConfig.desktopGap + 'px',
			'--ss-mobile-gap:' + (jsConfig.mobileSlidesToShow === 1 ? 0 : jsConfig.mobileGap) + 'px',
			'--ss-radius:' + (parseInt(s.border_radius, 10) || 0) + 'px',
			'--ss-fit:' + (s.image_fit === 'contain' ? 'contain' : 'cover'),
			'--ss-accent:' + (s.accent_color || '#4f46e5'),
			'--ss-max-width:' + maxWidthCss
		].join(';');

		var slidesHtml = state.slides.map(function (slide, idx) {
			var captionHtml = (s.show_captions && slide.caption)
				? '<div class="swiftslide-caption"><span>' + escapeHtml(slide.caption) + '</span></div>'
				: '';

			return (
				'<div class="swiftslide-slide" data-slide-index="' + idx + '">' +
					'<div class="swiftslide-media">' +
						'<img class="swiftslide-img" src="' + escapeHtml(slide.url) + '" alt="' + escapeHtml(slide.alt) + '" draggable="false" />' +
						captionHtml +
					'</div>' +
				'</div>'
			);
		}).join('');

		var arrowsHtml = jsConfig.arrowsMode !== 'none'
			? '<button type="button" class="swiftslide-arrow swiftslide-prev" aria-label="Previous slide">' +
				'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"></polyline></svg>' +
			  '</button>' +
			  '<button type="button" class="swiftslide-arrow swiftslide-next" aria-label="Next slide">' +
				'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>' +
			  '</button>'
			: '';

		var dotsHtml = jsConfig.showDots ? '<div class="swiftslide-dots" role="tablist"></div>' : '';

		var markup =
			'<div class="swiftslide-root ss-arrows-' + escapeHtml(jsConfig.arrowsMode) + '" ' +
				'style="' + escapeHtml(inlineStyle) + '" ' +
				'data-manual-init="true" ' +
				'data-preview-mode="' + escapeHtml(state.previewMode) + '" ' +
				'tabindex="0">' +
				'<div class="swiftslide-stage">' +
					'<div class="swiftslide-viewport">' +
						'<div class="swiftslide-track">' + slidesHtml + '</div>' +
					'</div>' +
					arrowsHtml +
				'</div>' +
				dotsHtml +
			'</div>';

		$mount.html(markup);

		var rootEl = $mount.find('.swiftslide-root')[0];
		if (rootEl && typeof window.SwiftSlide === 'function') {
			state.previewInstance = new window.SwiftSlide(rootEl, jsConfig);
		}
	}

	function schedulePreviewRebuild() {
		clearTimeout(state.rebuildTimer);
		state.rebuildTimer = setTimeout(renderLivePreview, 55);
	}

	function renderSlidesGrid() {
		var $grid = $('#ss-slides-grid');
		var $emptyNote = $('#ss-slides-empty-note');
		var $clearBtn = $('#ss-clear-slides');
		var $countBadge = $('#ss-slides-count-badge');

		$countBadge.text(state.slides.length);

		if (!state.slides.length) {
			$grid.empty();
			$emptyNote.show();
			$clearBtn.hide();
			syncHiddenInput();
			return;
		}

		$emptyNote.hide();
		$clearBtn.show();

		var html = state.slides.map(function (slide, idx) {
			var label = slide.caption || slide.alt || ((i18n.slideLabel || 'Slide') + ' #' + (idx + 1));
			var thumb = slide.thumb_url || slide.url;

			return (
				'<div class="ss-slide-card" data-index="' + idx + '">' +
					'<div class="ss-slide-thumb-box">' +
						'<img src="' + escapeHtml(thumb) + '" alt="' + escapeHtml(slide.alt) + '" />' +
						'<span class="ss-slide-order">#' + (idx + 1) + '</span>' +
						'<span class="ss-slide-grip" title="' + escapeHtml(i18n.dragToReorder || 'Drag to reorder') + '">' +
							'<svg viewBox="0 0 24 24" fill="currentColor"><circle cx="9" cy="6" r="1.5"/><circle cx="15" cy="6" r="1.5"/><circle cx="9" cy="12" r="1.5"/><circle cx="15" cy="12" r="1.5"/><circle cx="9" cy="18" r="1.5"/><circle cx="15" cy="18" r="1.5"/></svg>' +
						'</span>' +
					'</div>' +
					'<div class="ss-slide-card-footer">' +
						'<span class="ss-slide-meta-label" title="' + escapeHtml(label) + '">' + escapeHtml(label) + '</span>' +
						'<div class="ss-slide-card-actions">' +
							'<button type="button" class="ss-mini-btn ss-edit-slide" data-index="' + idx + '" title="' + escapeHtml(i18n.editDetails || 'Edit details') + '">' +
								'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>' +
							'</button>' +
							'<button type="button" class="ss-mini-btn ss-dup-slide" data-index="' + idx + '" title="' + escapeHtml(i18n.duplicateSlide || 'Duplicate') + '">' +
								'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>' +
							'</button>' +
							'<button type="button" class="ss-mini-btn ss-mini-danger ss-remove-slide" data-index="' + idx + '" title="' + escapeHtml(i18n.removeSlide || 'Remove') + '">' +
								'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>' +
							'</button>' +
						'</div>' +
					'</div>' +
				'</div>'
			);
		}).join('');

		$grid.html(html);
		syncHiddenInput();
		initSortable();
	}

	function initSortable() {
		var $grid = $('#ss-slides-grid');
		if ($grid.data('ui-sortable')) {
			$grid.sortable('destroy');
		}
		$grid.sortable({
			items: '.ss-slide-card',
			placeholder: 'ss-slide-placeholder',
			tolerance: 'pointer',
			cursor: 'grabbing',
			cancel: 'button, input, a',
			update: function () {
				var reordered = [];
				$grid.find('.ss-slide-card').each(function () {
					var oldIdx = parseInt($(this).attr('data-index'), 10);
					if (!isNaN(oldIdx) && state.slides[oldIdx]) {
						reordered.push(state.slides[oldIdx]);
					}
				});
				state.slides = reordered;
				renderSlidesGrid();
				renderLivePreview();
				showToast('Slide order updated');
			}
		});
	}

	function openMediaUploader() {
		if (!window.wp || !window.wp.media) {
			return;
		}
		if (state.mediaFrame) {
			state.mediaFrame.open();
			return;
		}

		state.mediaFrame = window.wp.media({
			title: i18n.mediaTitle || 'Select or Upload Slider Images',
			button: { text: i18n.mediaButton || 'Add to FunnelCrafts Slider' },
			library: { type: 'image' },
			multiple: 'add'
		});

		state.mediaFrame.on('select', function () {
			var selection = state.mediaFrame.state().get('selection');
			var added = 0;

			selection.each(function (attachment) {
				var json = attachment.toJSON();
				if (!json || !json.url) {
					return;
				}
				var fullUrl = json.url;
				var thumbUrl = (json.sizes && json.sizes.medium && json.sizes.medium.url)
					? json.sizes.medium.url
					: ((json.sizes && json.sizes.thumbnail && json.sizes.thumbnail.url) ? json.sizes.thumbnail.url : fullUrl);

				state.slides.push({
					id: json.id || 0,
					url: fullUrl,
					thumb_url: thumbUrl,
					alt: json.alt || json.title || '',
					caption: json.caption || '',
					link: '',
					target: '_self'
				});
				added++;
			});

			if (added > 0) {
				renderSlidesGrid();
				renderLivePreview();
				showToast(added + (added === 1 ? ' image added' : ' images added'));
			}
		});

		state.mediaFrame.open();
	}

	function setPreviewViewport(mode) {
		if (mode !== 'desktop' && mode !== 'mobile') {
			return;
		}
		state.previewMode = mode;

		$('.ss-seg-btn').each(function () {
			var active = $(this).attr('data-viewport') === mode;
			$(this).toggleClass('is-active', active).attr('aria-selected', active ? 'true' : 'false');
		});

		$('#ss-preview-canvas')
			.toggleClass('is-mobile-mode', mode === 'mobile')
			.toggleClass('is-desktop-mode', mode === 'desktop');

		// Wait slightly for device frame animation to settle or immediately rebuild + ResizeObserver adjusts smoothly.
		renderLivePreview();
	}

	function openSlideModal(index) {
		var slide = state.slides[index];
		if (!slide) {
			return;
		}
		state.editingIndex = index;
		$('#ss-modal-thumb').attr('src', slide.thumb_url || slide.url);
		$('#ss-modal-alt').val(slide.alt || '');
		$('#ss-modal-caption').val(slide.caption || '');
		$('#ss-modal-link').val(slide.link || '');
		$('#ss-modal-target').prop('checked', slide.target === '_blank');
		$('#ss-slide-modal').addClass('is-open').attr('aria-hidden', 'false');
	}

	function closeSlideModal() {
		state.editingIndex = -1;
		$('#ss-slide-modal').removeClass('is-open').attr('aria-hidden', 'true');
	}

	function copyTextToClipboard(text, $btn) {
		function onSuccess() {
			var $span = $btn.find('span');
			var orig = $span.text();
			$span.text(i18n.copied || 'Copied!');
			showToast('Shortcode copied: ' + text);
			setTimeout(function () {
				$span.text(orig);
			}, 1500);
		}

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(onSuccess).catch(function () {
				fallbackCopy(text);
				onSuccess();
			});
		} else {
			fallbackCopy(text);
			onSuccess();
		}
	}

	function fallbackCopy(text) {
		var ta = document.createElement('textarea');
		ta.value = text;
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild(ta);
		ta.select();
		document.execCommand('copy');
		document.body.removeChild(ta);
	}

	function bindStudioEvents() {
		// Add / Upload images trigger
		$(document).on('click', '.ss-add-images-trigger', function (e) {
			e.preventDefault();
			openMediaUploader();
		});

		// Clear all slides
		$('#ss-clear-slides').on('click', function () {
			if (!state.slides.length) {
				return;
			}
			if (window.confirm(i18n.confirmClear || 'Remove all images from this slider?')) {
				state.slides = [];
				renderSlidesGrid();
				renderLivePreview();
				showToast('All slides cleared');
			}
		});

		// Edit / Duplicate / Remove single slide
		$(document).on('click', '.ss-edit-slide', function (e) {
			e.stopPropagation();
			openSlideModal(parseInt($(this).attr('data-index'), 10));
		});

		$(document).on('click', '.ss-dup-slide', function (e) {
			e.stopPropagation();
			var idx = parseInt($(this).attr('data-index'), 10);
			if (!isNaN(idx) && state.slides[idx]) {
				var copy = Object.assign({}, state.slides[idx]);
				state.slides.splice(idx + 1, 0, copy);
				renderSlidesGrid();
				renderLivePreview();
				showToast('Slide duplicated');
			}
		});

		$(document).on('click', '.ss-remove-slide', function (e) {
			e.stopPropagation();
			var idx = parseInt($(this).attr('data-index'), 10);
			if (!isNaN(idx) && state.slides[idx]) {
				state.slides.splice(idx, 1);
				renderSlidesGrid();
				renderLivePreview();
			}
		});

		// Modal actions
		$(document).on('click', '.ss-modal-close, .ss-modal-backdrop', closeSlideModal);
		$('#ss-modal-save').on('click', function () {
			if (state.editingIndex < 0 || !state.slides[state.editingIndex]) {
				closeSlideModal();
				return;
			}
			var targetSlide = state.slides[state.editingIndex];
			targetSlide.alt = $('#ss-modal-alt').val().trim();
			targetSlide.caption = $('#ss-modal-caption').val().trim();
			targetSlide.link = $('#ss-modal-link').val().trim();
			targetSlide.target = $('#ss-modal-target').is(':checked') ? '_blank' : '_self';

			closeSlideModal();
			renderSlidesGrid();
			renderLivePreview();
			showToast('Slide details updated');
		});

		$(document).on('keydown', function (e) {
			if (e.key === 'Escape' && $('#ss-slide-modal').hasClass('is-open')) {
				closeSlideModal();
			}
		});

		// Preview viewport switcher (Desktop / Mobile)
		$('.ss-seg-btn').on('click', function () {
			setPreviewViewport($(this).attr('data-viewport'));
		});

		$('#ss-preview-refresh').on('click', function () {
			renderLivePreview();
			showToast('Preview restarted');
		});

		// Inspector Tabs
		$('.ss-tab-btn').on('click', function () {
			var tab = $(this).attr('data-tab');
			$('.ss-tab-btn').removeClass('is-active').attr('aria-selected', 'false');
			$(this).addClass('is-active').attr('aria-selected', 'true');

			$('.ss-tab-panel').removeClass('is-active');
			$('.ss-tab-panel[data-tab-panel="' + tab + '"]').addClass('is-active');

			// Auto-sync live preview viewport when editing Desktop vs Mobile tabs
			if (tab === 'mobile' && state.previewMode !== 'mobile') {
				setPreviewViewport('mobile');
			} else if (tab === 'desktop' && state.previewMode !== 'desktop') {
				setPreviewViewport('desktop');
			}
		});

		// Settings change handlers (Live Preview Sync)
		$('#swiftslide-studio').on('input change', '[data-setting]', function () {
			var $el = $(this);
			var key = $el.attr('data-setting');
			var type = $el.attr('type');
			var val;

			if (type === 'checkbox') {
				val = $el.is(':checked');
			} else if (type === 'radio') {
				if (!$el.is(':checked')) {
					return;
				}
				val = $el.val();
				// Highlight active chip/option
				$el.closest('.ss-count-selector, .ss-ratio-grid').find('label').removeClass('is-selected');
				$el.closest('label').addClass('is-selected');
			} else if (type === 'range' || type === 'number') {
				val = parseInt($el.val(), 10) || 0;
			} else {
				val = $el.val();
			}

			state.settings[key] = val;

			// Sync live display pill
			$('[data-display-for="' + key + '"]').text(val);

			// Toggle custom ratio inputs & mobile gap visibility
			if (key === 'desktop_aspect_ratio') {
				$('#ss-desktop-custom-ratio').toggle(val === 'custom');
			}
			if (key === 'mobile_aspect_ratio') {
				$('#ss-mobile-custom-ratio').toggle(val === 'custom');
			}
			if (key === 'mobile_slides_to_show') {
				$('#ss-mobile-gap-field').toggle(parseInt(val, 10) === 2);
			}

			schedulePreviewRebuild();
		});

		// Color swatch shortcuts
		$('.ss-swatch').on('click', function () {
			var color = $(this).attr('data-swatch');
			$('#ss-accent-color').val(color).trigger('input');
		});

		// Copy shortcode button
		$('#ss-copy-shortcode').on('click', function () {
			var text = $(this).attr('data-copy');
			if (text) {
				copyTextToClipboard(text, $(this));
			}
		});

		// Top bar Save / Publish button triggers WordPress's native #publish button
		$('#ss-save-trigger').on('click', function () {
			syncHiddenInput();
			var $title = $('#title');
			if ($title.length && !$title.val().trim()) {
				$title.val('SwiftSlide #' + (data.postId || '1'));
			}
			$(this).find('span').text(i18n.saving || 'Saving…');
			var $wpPublish = $('#publish');
			if ($wpPublish.length) {
				$wpPublish.trigger('click');
			} else {
				$('#post').trigger('submit');
			}
		});

		// Always ensure latest JSON before native WP form submission
		$('#post').on('submit', function () {
			syncHiddenInput();
		});
	}

	$(function () {
		renderSlidesGrid();
		renderLivePreview();
		bindStudioEvents();
	});
})(jQuery, window, document);
