jQuery(function ($) {
	var swapTimer = null;
	var lastKnownShipCost = null;

	// Eliminate jQuery blockUI fadeIn/fadeOut delays inside FunnelCrafts checkout pages.
	if ($.blockUI && $.blockUI.defaults && ($('#custom-direct-checkout-wrapper').length || $('body').hasClass('wcipc-custom-checkout-active'))) {
		$.blockUI.defaults.fadeIn = 0;
		$.blockUI.defaults.fadeOut = 0;
	}

	function parseWooPriceText(str) {
		if (!str) return null;
		var cleaned = String(str).replace(/[^\d.,-]/g, '');
		if (!cleaned) return null;
		// Normalize decimal separator cleanly whether thousand comma + dot decimal or bare digits.
		var lastComma = cleaned.lastIndexOf(',');
		var lastDot = cleaned.lastIndexOf('.');
		if (lastComma > -1 && lastDot > -1) {
			if (lastComma > lastDot) {
				cleaned = cleaned.replace(/\./g, '').replace(',', '.');
			} else {
				cleaned = cleaned.replace(/,/g, '');
			}
		} else if (lastComma > -1) {
			var afterComma = cleaned.slice(lastComma + 1);
			cleaned = (afterComma.length === 2) ? cleaned.replace(',', '.') : cleaned.replace(/,/g, '');
		}
		var val = parseFloat(cleaned);
		return isNaN(val) ? null : val;
	}

	function formatLikeSample($priceEl, numericTotal) {
		if (!$priceEl || !$priceEl.length || isNaN(numericTotal)) return null;
		var origText = $priceEl.text();
		var numMatch = origText.match(/[\d][\d,.\s]*/);
		if (!numMatch) return null;
		var sampleNum = numMatch[0].trim();
		var decimals = 0;
		var decSep = '.';
		var thouSep = '';
		var dotIdx = sampleNum.lastIndexOf('.');
		var comIdx = sampleNum.lastIndexOf(',');
		if (dotIdx > comIdx && (sampleNum.length - dotIdx - 1) <= 2 && dotIdx > -1) {
			decimals = sampleNum.length - dotIdx - 1;
			decSep = '.';
			if (comIdx > -1) thouSep = ',';
		} else if (comIdx > dotIdx && (sampleNum.length - comIdx - 1) <= 2 && comIdx > -1) {
			decimals = sampleNum.length - comIdx - 1;
			decSep = ',';
			if (dotIdx > -1) thouSep = '.';
		} else if (comIdx > -1) {
			thouSep = ',';
		}
		var fixed = Math.max(0, numericTotal).toFixed(decimals);
		var parts = fixed.split('.');
		if (thouSep) {
			parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thouSep);
		}
		var formattedNum = decimals > 0 ? (parts[0] + decSep + parts[1]) : parts[0];
		return origText.replace(sampleNum, formattedNum);
	}

	function getSelectedShippingCost() {
		var $shipChecked = $('ul#shipping_method input.shipping_method[type="radio"]:checked').first();
		if ($shipChecked.length) {
			var $shipAmt = $shipChecked.closest('li').find('.woocommerce-Price-amount').first();
			if ($shipAmt.length) {
				var parsedShip = parseWooPriceText($shipAmt.text());
				if (parsedShip !== null) {
					return parsedShip;
				}
			}
		}
		return 0;
	}

	function applyOptimisticOrderTotals() {
		var $table = $('table.woocommerce-checkout-review-order-table');
		if (!$table.length || $table.find('tr.cart-discount, tr.fee, tr.tax-rate').length) {
			return;
		}

		var shipCost = getSelectedShippingCost();
		var $totalBdi = $table.find('tr.order-total td .woocommerce-Price-amount').first();
		var $bdiInner = $totalBdi.find('bdi').length ? $totalBdi.find('bdi').first() : $totalBdi;
		if (!$bdiInner.length) {
			return;
		}

		var total = null;
		var $mainRadio = $('input[name="direct_checkout_product"]:checked').first();
		if ($mainRadio.length) {
			var mainPrice = parseFloat($mainRadio.closest('.product-option-card').attr('data-price-num'));
			if (!isNaN(mainPrice)) {
				total = mainPrice;
				$('input.wcipc-upsell-checkbox:checked').each(function () {
					var uPrice = parseFloat($(this).closest('.wcipc-upsell-card').attr('data-price-num'));
					if (!isNaN(uPrice)) {
						total += uPrice;
					}
				});
				total += shipCost;
			}
		} else if (lastKnownShipCost !== null) {
			var curTotalNum = parseWooPriceText($bdiInner.clone().find('.woocommerce-Price-currencySymbol').remove().end().text());
			if (curTotalNum !== null) {
				total = Math.max(0, curTotalNum - lastKnownShipCost + shipCost);
			}
		}

		lastKnownShipCost = shipCost;
		if (total === null || isNaN(total)) {
			return;
		}

		var curHtml = $bdiInner.html();
		var symEl = $bdiInner.find('.woocommerce-Price-currencySymbol').first();
		if (symEl.length) {
			var formatted = formatLikeSample($bdiInner.clone().find('.woocommerce-Price-currencySymbol').remove().end(), total);
			if (formatted !== null) {
				var symHtml = symEl[0].outerHTML;
				var symAfter = $.trim($bdiInner.text()).indexOf(symEl.text()) > 0;
				$bdiInner.html(symAfter ? (formatted + symHtml) : (symHtml + formatted));
			}
		} else {
			var plainFormatted = formatLikeSample($bdiInner, total);
			if (plainFormatted !== null && curHtml !== plainFormatted) {
				$bdiInner.text(plainFormatted);
			}
		}
	}

	function syncShippingCardState() {
		$('table.woocommerce-checkout-review-order-table tr.woocommerce-shipping-totals').each(function () {
			var $row = $(this);
			var isFree = $row.find('.wcipc-free-ship-marker').length > 0;
			$row.toggleClass('wcipc-free-shipping-row', isFree);
		});

		$('ul#shipping_method li').each(function () {
			var $li = $(this);
			var $radio = $li.find('input.shipping_method[type="radio"]');
			if ($radio.length) {
				$li.toggleClass('wcipc-ship-selected', $radio.is(':checked'));
			} else if ($li.find('input.shipping_method[type="hidden"]').length) {
				$li.addClass('wcipc-ship-selected');
			}
		});
	}

	// Sync initial shipping cost baseline cleanly on load.
	if ($('ul#shipping_method input.shipping_method[type="radio"]:checked').length) {
		lastKnownShipCost = getSelectedShippingCost();
	}

	// Tap anywhere on a shipping card to select that shipping option instantaneously.
	$(document).on('click', 'ul#shipping_method li', function (e) {
		var $radio = $(this).find('input.shipping_method[type="radio"]');
		if (!$radio.length) {
			return;
		}
		if (!$(e.target).is('input, label')) {
			if (!$radio.is(':checked')) {
				$radio.prop('checked', true).trigger('change');
			}
		}
		syncShippingCardState();
		applyOptimisticOrderTotals();
	});

	$(document).on('change', 'input.shipping_method', function () {
		syncShippingCardState();
		applyOptimisticOrderTotals();
		$('#order_review').addClass('wcipc-is-updating');
	});

	function triggerCartSync(delayMs) {
		$('#order_review').addClass('wcipc-is-updating');
		applyOptimisticOrderTotals();
		if (swapTimer) {
			clearTimeout(swapTimer);
			swapTimer = null;
		}
		var ms = typeof delayMs === 'number' ? delayMs : 12;
		swapTimer = setTimeout(function () {
			swapTimer = null;
			$(document.body).trigger('update_checkout');
		}, ms);
	}

	// Instant main product swap via WooCommerce's native single-request ?wc-ajax=update_order_review.
	$(document).on('change', 'input[name="direct_checkout_product"]', function () {
		var $card = $(this).closest('.product-option-card');
		$card.closest('.product-options-list').find('.product-option-card').removeClass('is-selected');
		$card.addClass('is-selected');
		triggerCartSync(12);
	});

	// Optional Upsell multi-select checkboxes (coalesces quick multi-toggles into one fast request).
	$(document).on('change', 'input.wcipc-upsell-checkbox', function () {
		$(this).closest('.wcipc-upsell-card').toggleClass('is-selected', $(this).is(':checked'));
		triggerCartSync(45);
	});

	// Restore visual state if browser preserved checked upsell boxes on back navigation.
	$('input.wcipc-upsell-checkbox').each(function () {
		$(this).closest('.wcipc-upsell-card').toggleClass('is-selected', $(this).is(':checked'));
	});

	// Sync shipping card highlight and remove subtle loading state after WooCommerce refreshes order review.
	$(document.body).on('updated_checkout checkout_error', function () {
		$('#order_review').removeClass('wcipc-is-updating');
		syncShippingCardState();
		if ($('ul#shipping_method input.shipping_method[type="radio"]:checked').length) {
			lastKnownShipCost = getSelectedShippingCost();
		}
	});

	// Visual highlight toggle for custom Radio with Icons field cards.
	$(document).on('change', '.wcipc-radio-icon-input', function () {
		var $grid = $(this).closest('.wcipc-radio-icon-grid');
		$grid.find('.wcipc-radio-icon-card').removeClass('is-checked');
		$(this).closest('.wcipc-radio-icon-card').addClass('is-checked');
	});


	// Single Product Direct Checkout: Quantity Stepper (- / +) & Variable Product Variation Sync
	if ($('#wcipc_sp_product_id').length) {
		var spQtyTimer = null;

		function pushSpQty(newQty) {
			var qty = parseInt(newQty, 10);
			if (isNaN(qty) || qty < 1) qty = 1;
			if (qty > 99) qty = 99;
			$('#wcipc_sp_qty').val(qty);
			$('.wcipc-sp-qty-display').val(qty);

			$('#order_review').addClass('wcipc-is-updating');
			if (spQtyTimer) clearTimeout(spQtyTimer);
			spQtyTimer = setTimeout(function () {
				$(document.body).trigger('update_checkout');
			}, 120);
		}

		$(document).on('click', '.wcipc-sp-qty-minus', function () {
			var cur = parseInt($('#wcipc_sp_qty').val(), 10) || 1;
			if (cur > 1) pushSpQty(cur - 1);
		});

		$(document).on('click', '.wcipc-sp-qty-plus', function () {
			var cur = parseInt($('#wcipc_sp_qty').val(), 10) || 1;
			if (cur < 99) pushSpQty(cur + 1);
		});

		$(document).on('change', '.wcipc-sp-qty-display', function () {
			pushSpQty($(this).val());
		});

		function collectSpVariationAttrs($varForm) {
			var attrs = {};
			if (!$varForm || !$varForm.length) return '';
			$varForm.find('select[name^="attribute_"], input[type="hidden"][name^="attribute_"]').each(function () {
				var name = $(this).attr('name');
				var val = $(this).val();
				if (name && val) attrs[name] = String(val);
			});
			$varForm.find('input[type="radio"][name^="attribute_"]:checked').each(function () {
				var name = $(this).attr('name');
				var val = $(this).val();
				if (name && val) attrs[name] = String(val);
			});
			return Object.keys(attrs).length ? JSON.stringify(attrs) : '';
		}

		var $initialVarForm = $('form.variations_form').first();
		if ($initialVarForm.length) {
			var initVid = parseInt($initialVarForm.find('input.variation_id').val(), 10);
			if (initVid > 0) {
				$('#wcipc_sp_variation_id').val(initVid);
			}
			$('#wcipc_sp_variation_attrs').val(collectSpVariationAttrs($initialVarForm));
		}

		// Sync WooCommerce's native variable product dropdowns into our direct checkout box
		$('form.variations_form').on('found_variation', function (event, variation) {
			if (!variation || !variation.variation_id) return;
			$('#wcipc_sp_variation_id').val(variation.variation_id);
			$('#wcipc_sp_variation_attrs').val(collectSpVariationAttrs($(this)));
			if (variation.image && variation.image.thumb_src) {
				$('#wcipc-sp-thumb').attr('src', variation.image.thumb_src);
			}
			if (variation.price_html) {
				// Parse variation price HTML in an inert document so inline handlers cannot execute, then strip unsafe tags/attributes.
				var inertDoc = document.implementation.createHTMLDocument('');
				var container = inertDoc.createElement('div');
				container.innerHTML = String(variation.price_html);
				$(container).find('script, iframe, object, embed, style').remove();
				$(container).find('*').each(function () {
					var attrs = this.attributes;
					for (var i = attrs.length - 1; i >= 0; i--) {
						var aName = attrs[i].name.toLowerCase();
						if (aName.indexOf('on') === 0 || (aName === 'href' && /^\s*javascript:/i.test(attrs[i].value))) {
							this.removeAttribute(attrs[i].name);
						}
					}
				});
				$('#wcipc-sp-price').empty().append(document.importNode(container, true).childNodes);
			}
			$('#order_review').addClass('wcipc-is-updating');
			$(document.body).trigger('update_checkout');
		});

		$('form.variations_form').on('reset_data', function () {
			$('#wcipc_sp_variation_attrs').val('');
		});

		// Also mirror WooCommerce's native quantity input if visible
		$(document).on('change', 'form.cart input.qty', function () {
			pushSpQty($(this).val());
		});
	}

	// Single Product Direct Checkout: Force-hide default Add to Cart buttons across all themes, builders & variation scripts
	var shouldHideAtc = $('body').hasClass('wcipc-sp-hide-atc') || $('#custom-direct-checkout-wrapper').attr('data-hide-atc') === '1';
	if (shouldHideAtc) {
		var hideAtcQueued = false;
		var atcObserver = null;
		var atcObserverConfig = {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: ['style', 'class']
		};

		function hideElementForced(el) {
			if (!el || !el.style) return;
			var $el = $(el);
			if ($el.closest('#custom-direct-checkout-wrapper, .related, .upsells, .cross-sells, ul.products, .woocommerce-mini-cart, .widget_shopping_cart').length) {
				return;
			}
			if ($el.find('#custom-direct-checkout-wrapper').length) {
				return;
			}
			if (el.style.getPropertyValue('display') !== 'none' || el.style.getPropertyPriority('display') !== 'important') {
				el.style.setProperty('display', 'none', 'important');
			}
			if (el.style.getPropertyValue('visibility') !== 'hidden' || el.style.getPropertyPriority('visibility') !== 'important') {
				el.style.setProperty('visibility', 'hidden', 'important');
			}
			if (el.style.getPropertyValue('opacity') !== '0' || el.style.getPropertyPriority('opacity') !== 'important') {
				el.style.setProperty('opacity', '0', 'important');
			}
			if (el.getAttribute('aria-hidden') !== 'true') {
				el.setAttribute('aria-hidden', 'true');
			}
		}

		function forceHideDefaultAddToCart() {
			hideAtcQueued = false;
			if (atcObserver) {
				atcObserver.disconnect();
			}
			try {
				var $spWrap = $('#custom-direct-checkout-wrapper[data-sp-checkout="1"]');
				if ($spWrap.length) {
					var $parentCart = $spWrap.closest('form.cart');
					if ($parentCart.length) {
						$spWrap.insertAfter($parentCart);
					}
				}

				var selectors = [
					'form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.single_add_to_cart_button:not(#place_order)',
					'button[name="add-to-cart"]:not(#place_order)',
					'input[name="add-to-cart"]:not(#place_order)',
					'.summary .add_to_cart_button:not(#place_order)',
					'.entry-summary .add_to_cart_button:not(#place_order)',
					'form.variations_form .woocommerce-variation-add-to-cart',
					'form.variations_form .variations_button',
					'form.variations_form .single_variation_wrap button[type="submit"]:not(#place_order)',
					'form.variations_form .single_variation_wrap input[type="submit"]',
					'form.variations_form .quantity',
					'form.cart:not(.variations_form):not(.woocommerce-checkout) .quantity',
					'form.cart:not(.variations_form):not(.woocommerce-checkout) button[type="submit"]:not(#place_order)',
					'form.cart:not(.variations_form):not(.woocommerce-checkout) input[type="submit"]',
					'.elementor-widget-woocommerce-product-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.elementor-widget-woocommerce-product-add-to-cart form.cart .quantity',
					'.elementor-widget-woocommerce-product-add-to-cart form.cart button[type="submit"]:not(#place_order)',
					'.elementor-widget-woocommerce-product-add-to-cart .add_to_cart_button:not(#place_order)',
					'.elementor-jet-single-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.elementor-jet-single-add-to-cart form.cart .quantity',
					'.elementor-jet-single-add-to-cart form.cart button[type="submit"]:not(#place_order)',
					'.wp-block-add-to-cart-form form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.wp-block-add-to-cart-form form.cart .quantity',
					'.wp-block-add-to-cart-form form.cart button[type="submit"]:not(#place_order)',
					'.wp-block-add-to-cart-form .add_to_cart_button:not(#place_order)',
					'.wp-block-woocommerce-add-to-cart-with-options .wc-block-components-product-button',
					'.wp-block-woocommerce-add-to-cart-with-options .wc-block-add-to-cart-with-options__quantity-selector',
					'.wp-block-woocommerce-add-to-cart-with-options .wc-block-add-to-cart-with-options__add-to-cart-button',
					'.wp-block-woocommerce-add-to-cart-with-options form.cart .quantity',
					'.wp-block-woocommerce-add-to-cart-with-options form.cart button[type="submit"]:not(#place_order)',
					'.et_pb_wc_add_to_cart form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.et_pb_wc_add_to_cart form.cart .quantity',
					'.et_pb_wc_add_to_cart form.cart button[type="submit"]:not(#place_order)',
					'.brxe-woocommerce-product-add-to-cart form.cart:not(.variations_form):not(.woocommerce-checkout)',
					'.brxe-woocommerce-product-add-to-cart form.cart .quantity',
					'.brxe-woocommerce-product-add-to-cart form.cart button[type="submit"]:not(#place_order)',
					'form.cart .ct-cart-actions',
					'.ast-sticky-add-to-cart',
					'.astra-sticky-add-to-cart',
					'.wd-sticky-btn',
					'.woodmart-sticky-btn',
					'.wd-sticky-add-to-cart',
					'.ct-floating-bar',
					'.storefront-sticky-add-to-cart',
					'.owp-floating-bar',
					'.sticky-add-to-cart',
					'.kadence-sticky-add-to-cart',
					'.k-sticky-add-to-cart',
					'.flatsome-sticky-add-to-cart',
					'.flatsome-sticky-atc'
				].join(', ');

				$(selectors).each(function () {
					hideElementForced(this);
				});

				// Guarantee Direct Order button & payment wrapper are never left with inline hiding attributes.
				$('#custom-direct-checkout-wrapper, #custom-direct-checkout-wrapper #payment, #custom-direct-checkout-wrapper #payment .form-row.place-order, #custom-direct-checkout-wrapper #place_order').each(function () {
					this.style.removeProperty('display');
					this.style.removeProperty('visibility');
					this.style.removeProperty('opacity');
					this.style.removeProperty('pointer-events');
					this.removeAttribute('aria-hidden');
				});
			} finally {
				if (atcObserver && document.body) {
					atcObserver.observe(document.body, atcObserverConfig);
				}
			}
		}

		if (window.MutationObserver && document.body) {
			atcObserver = new MutationObserver(function (mutations) {
				for (var i = 0; i < mutations.length; i++) {
					var tgt = mutations[i].target;
					if (tgt && $(tgt).closest('#custom-direct-checkout-wrapper').length) {
						continue;
					}
					if (!hideAtcQueued) {
						hideAtcQueued = true;
						(window.requestAnimationFrame || setTimeout)(forceHideDefaultAddToCart, 16);
					}
					break;
				}
			});
		}

		forceHideDefaultAddToCart();
		$(document.body).on('found_variation show_variation hide_variation reset_data wc_variation_form updated_checkout', forceHideDefaultAddToCart);
		$(window).on('load', forceHideDefaultAddToCart);
	}

	// Single Product Blank Canvas Mode: guarantee product media stays visible across all themes without breaking hover zoom
	if ($('body').hasClass('wcipc-sp-canvas-page')) {
		function revealCanvasProductGallery(allowFallbackInit) {
			var $galleries = $('.woocommerce-product-gallery, .wp-block-woocommerce-product-image-gallery, .wp-block-woocommerce-product-gallery');
			$galleries.each(function () {
				var $gal = $(this);
				$gal.css({
					opacity: '1',
					visibility: 'visible'
				});
				$gal.find('.woocommerce-product-gallery__wrapper, .woocommerce-product-gallery__image, img:not(.zoomImg)').each(function () {
					if (this.style && this.style.opacity === '0') {
						this.style.removeProperty('opacity');
					}
					if (this.style && this.style.visibility === 'hidden') {
						this.style.removeProperty('visibility');
					}
				});
				if (
					allowFallbackInit &&
					$gal.hasClass('woocommerce-product-gallery') &&
					!$gal.hasClass('wcipc-swiftslide-product-gallery') &&
					$.fn.wc_product_gallery &&
					!$gal.data('product_gallery') &&
					!$gal.find('.zoomImg').length &&
					window.wc_single_product_params
				) {
					try {
						$gal.wc_product_gallery(window.wc_single_product_params);
					} catch (e) {}
				}
			});
		}

		revealCanvasProductGallery(false);
		$(window).on('load', function () {
			revealCanvasProductGallery(false);
			setTimeout(function () {
				revealCanvasProductGallery(true);
			}, 200);
		});
	}

	// Prevent accidental double-click checkout submissions (re-enables cleanly on error or 15s failsafe).
	var checkoutSubmitting = false;
	var submitResetTimer = null;
	function resetCheckoutSubmitLock() {
		checkoutSubmitting = false;
		if (submitResetTimer) {
			clearTimeout(submitResetTimer);
			submitResetTimer = null;
		}
		$('#place_order').removeClass('wcipc-btn-busy');
	}
	$(document.body).on('checkout_place_order', function () {
		if (checkoutSubmitting) {
			return false;
		}
		checkoutSubmitting = true;
		$('#place_order').addClass('wcipc-btn-busy');
		if (submitResetTimer) clearTimeout(submitResetTimer);
		submitResetTimer = setTimeout(resetCheckoutSubmitLock, 15000);
		return true;
	});
	$(document.body).on('checkout_error updated_checkout', resetCheckoutSubmitLock);

	syncShippingCardState();
});
