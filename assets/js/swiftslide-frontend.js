/**
 * SwiftSlide Custom Vanilla JavaScript Slider Engine (v1.2.0)
 * Pure 60/120fps requestAnimationFrame eased animation engine — 100% immune to
 * WordPress theme / Elementor CSS transition overrides and OS reduced-motion resets.
 * Features smooth right-to-left automatic playback, pre-decoded full-quality images,
 * pixel-snapped crisp resting frames, independent Desktop/Mobile aspect ratios & speeds,
 * touch swipe, mouse click-drag, hover navigation & keyboard controls.
 */
(function (window, document) {
	'use strict';

	var DEFAULTS = {
		desktopSlidesToShow: 3,
		mobileSlidesToShow: 1,
		mobileBreakpoint: 768,
		desktopSpeed: 3500,
		mobileSpeed: 3000,
		desktopTransitionSpeed: 600,
		mobileTransitionSpeed: 450,
		desktopGap: 16,
		mobileGap: 10,
		desktopRatio: '16 / 9',
		mobileRatio: '4 / 5',
		autoplay: true,
		loop: true,
		touchDrag: true,
		mouseDrag: true,
		pauseOnHover: false,
		hoverMove: false,
		arrowsMode: 'hover',
		showDots: true,
		keyboardNav: true,
		zoomEnabled: false
	};

	function clamp(num, min, max) {
		return Math.max(min, Math.min(max, num));
	}

	function nowMs() {
		return (window.performance && typeof window.performance.now === 'function')
			? window.performance.now()
			: Date.now();
	}

	function snapToDevicePixel(px) {
		var dpr = window.devicePixelRatio || 1;
		return Math.round(px * dpr) / dpr;
	}

	// Silky smooth ease-in-out cubic for autoplay & button clicks
	function easeInOutCubic(t) {
		return t < 0.5
			? 4 * t * t * t
			: 1 - Math.pow(-2 * t + 2, 3) / 2;
	}

	// Responsive ease-out cubic for touch/mouse drag release momentum
	function easeOutCubic(t) {
		return 1 - Math.pow(1 - t, 3);
	}

	function parseConfig(rootEl, overrideConfig) {
		var parsed = {};
		var raw = rootEl.getAttribute('data-swiftslide-config');
		if (raw) {
			try {
				parsed = JSON.parse(raw);
			} catch (err) {
				parsed = {};
			}
		}
		var merged = Object.assign({}, DEFAULTS, parsed, overrideConfig || {});
		merged.desktopSlidesToShow = clamp(parseInt(merged.desktopSlidesToShow, 10) || 3, 1, 6);
		merged.mobileSlidesToShow = clamp(parseInt(merged.mobileSlidesToShow, 10) || 1, 1, 2);
		merged.mobileBreakpoint = clamp(parseInt(merged.mobileBreakpoint, 10) || 768, 480, 1024);
		merged.desktopSpeed = clamp(parseInt(merged.desktopSpeed, 10) || 3500, 500, 20000);
		merged.mobileSpeed = clamp(parseInt(merged.mobileSpeed, 10) || 3000, 500, 20000);
		merged.desktopTransitionSpeed = clamp(parseInt(merged.desktopTransitionSpeed, 10) || 600, 150, 2000);
		merged.mobileTransitionSpeed = clamp(parseInt(merged.mobileTransitionSpeed, 10) || 450, 150, 2000);
		merged.desktopGap = clamp(parseInt(merged.desktopGap, 10) || 0, 0, 48);
		merged.mobileGap = clamp(merged.mobileGap === undefined ? 10 : (parseInt(merged.mobileGap, 10) || 0), 0, 32);
		return merged;
	}

	function SwiftSlide(rootEl, overrideConfig) {
		if (!rootEl) {
			return;
		}
		if (rootEl._swiftslideInstance) {
			rootEl._swiftslideInstance.destroy();
		}

		this.root = rootEl;
		this.config = parseConfig(rootEl, overrideConfig);
		this.stage = rootEl.querySelector('.swiftslide-stage');
		this.viewport = rootEl.querySelector('.swiftslide-viewport');
		this.track = rootEl.querySelector('.swiftslide-track');
		this.prevBtn = rootEl.querySelector('.swiftslide-prev');
		this.nextBtn = rootEl.querySelector('.swiftslide-next');
		this.dotsWrap = rootEl.querySelector('.swiftslide-dots');
		this.zoomBtn = rootEl.querySelector('.swiftslide-zoom-btn');

		if (!this.viewport || !this.track) {
			return;
		}

		// Capture clean original slide nodes.
		this.originalSlides = Array.prototype.slice.call(
			this.track.querySelectorAll('.swiftslide-slide:not(.is-clone)')
		);

		if (this.originalSlides.length === 0) {
			return;
		}

		// Runtime layout & animation state.
		this.isMobile = null;
		this.visibleCount = 1;
		this.currentGap = 0;
		this.currentSpeed = this.config.desktopSpeed;
		this.currentTransitionSpeed = this.config.desktopTransitionSpeed;
		this.lastViewportWidth = 0;
		this.slideWidth = 0;
		this.stepWidth = 0;
		this.cloneCount = 0;
		this.useLoop = false;
		this.isStatic = false;
		this.realIndex = 0;
		this.currentIndex = 0;
		this.currentX = 0;
		this.isAnimating = false;
		this.animRaf = null;

		// Interaction & timer state.
		this.autoplayTimer = null;
		this.initRaf = null;
		this.hoverDwellTimer = null;
		this.hoverInterval = null;
		this.hoverZone = null;
		this.isHovered = false;
		this.isZooming = false;
		this.zoomMedia = null;
		this.isDestroyed = false;

		// Drag state.
		this.isDragging = false;
		this.dragType = null; // 'mouse' | 'touch'
		this.dragAxis = null; // 'x' | 'y'
		this.dragStartX = 0;
		this.dragStartY = 0;
		this.dragStartTime = 0;
		this.dragBaseOffset = 0;
		this.dragDeltaX = 0;
		this.suppressClick = false;

		this.bound = {};
		this.resizeObserver = null;

		rootEl._swiftslideInstance = this;
		this.init();
	}

	SwiftSlide.prototype.init = function () {
		this.bindEvents();
		this.evaluateMode(true);
		this.root.classList.add('is-initialized');
		this.predecodeImages();

		// Let initial layout settle cleanly before starting smooth right-to-left autoplay.
		var self = this;
		this.initRaf = window.requestAnimationFrame(function () {
			if (self.isDestroyed) {
				return;
			}
			self.updateGeometry(true);
			self.startAutoplay();
		});
	};

	// Pre-decode full-resolution images off the main thread so transitions never drop frames.
	SwiftSlide.prototype.predecodeImages = function () {
		if (!this.track) {
			return;
		}
		var imgs = this.track.querySelectorAll('img');
		for (var i = 0; i < imgs.length; i++) {
			if (typeof imgs[i].decode === 'function') {
				imgs[i].decode().catch(function () {});
			}
		}
	};

	SwiftSlide.prototype.detectMobile = function () {
		var forced = this.root.getAttribute('data-preview-mode');
		if (forced === 'mobile') {
			return true;
		}
		if (forced === 'desktop') {
			return false;
		}
		return window.innerWidth <= this.config.mobileBreakpoint;
	};

	SwiftSlide.prototype.evaluateMode = function (forceRebuild) {
		var mobileNow = this.detectMobile();
		var modeChanged = mobileNow !== this.isMobile;

		if (!modeChanged && !forceRebuild) {
			var currentW = this.viewport ? this.viewport.clientWidth : 0;
			if (currentW > 0 && Math.abs(currentW - this.lastViewportWidth) >= 2) {
				this.updateGeometry(true);
			}
			return;
		}

		this.stopAnimation();

		this.isMobile = mobileNow;
		var desiredVisible = mobileNow ? this.config.mobileSlidesToShow : this.config.desktopSlidesToShow;
		this.visibleCount = Math.max(1, Math.min(desiredVisible, this.originalSlides.length));
		this.currentSpeed = mobileNow ? this.config.mobileSpeed : this.config.desktopSpeed;
		this.currentTransitionSpeed = mobileNow ? this.config.mobileTransitionSpeed : this.config.desktopTransitionSpeed;
		this.currentGap = (this.visibleCount === 1) ? 0 : (mobileNow ? this.config.mobileGap : this.config.desktopGap);

		this.root.classList.toggle('is-mobile', mobileNow);
		this.root.classList.toggle('is-desktop', !mobileNow);
		this.root.style.setProperty(
			'--ss-active-ratio',
			mobileNow ? this.config.mobileRatio : this.config.desktopRatio
		);

		this.setupTrack();
		this.renderDots();
		this.updateGeometry(true);
		this.updateUIState();
		this.predecodeImages();

		if (modeChanged && !forceRebuild) {
			this.restartAutoplay();
		}
	};

	SwiftSlide.prototype.setupTrack = function () {
		var oldClones = this.track.querySelectorAll('.swiftslide-slide.is-clone');
		for (var i = 0; i < oldClones.length; i++) {
			oldClones[i].parentNode.removeChild(oldClones[i]);
		}

		var total = this.originalSlides.length;
		var visible = this.visibleCount;

		this.isStatic = (total <= 1) || (!this.config.loop && total <= visible);
		this.useLoop = Boolean(this.config.loop && total > 1);
		this.cloneCount = this.useLoop ? visible : 0;

		this.root.classList.toggle('is-static', this.isStatic);
		this.root.classList.toggle(
			'is-draggable',
			!this.isStatic && (this.config.mouseDrag || this.config.touchDrag)
		);

		if (this.useLoop) {
			var headFrag = document.createDocumentFragment();
			for (var h = 0; h < visible; h++) {
				var headIdx = ((total - visible + h) % total + total) % total;
				headFrag.appendChild(this.makeClone(this.originalSlides[headIdx]));
			}
			this.track.insertBefore(headFrag, this.track.firstChild);

			var tailFrag = document.createDocumentFragment();
			for (var t = 0; t < visible; t++) {
				var tailIdx = t % total;
				tailFrag.appendChild(this.makeClone(this.originalSlides[tailIdx]));
			}
			this.track.appendChild(tailFrag);
		}

		this.allSlides = Array.prototype.slice.call(this.track.querySelectorAll('.swiftslide-slide'));

		var maxReal = this.useLoop ? total - 1 : Math.max(0, total - visible);
		this.realIndex = clamp(this.realIndex, 0, maxReal);
		this.currentIndex = this.cloneCount + this.realIndex;
	};

	SwiftSlide.prototype.makeClone = function (node) {
		var clone = node.cloneNode(true);
		clone.classList.add('is-clone');
		clone.setAttribute('aria-hidden', 'true');
		var links = clone.querySelectorAll('a, button');
		for (var i = 0; i < links.length; i++) {
			links[i].setAttribute('tabindex', '-1');
		}
		return clone;
	};

	SwiftSlide.prototype.updateGeometry = function (force) {
		if (!this.viewport || this.isDestroyed) {
			return false;
		}
		var viewportWidth = this.viewport.clientWidth;
		if (viewportWidth <= 0) {
			return false;
		}
		if (!force && Math.abs(viewportWidth - this.lastViewportWidth) < 2 && this.stepWidth > 0) {
			return true;
		}

		this.stopAnimation();
		this.lastViewportWidth = viewportWidth;

		var v = this.visibleCount;
		var gap = this.currentGap;
		this.slideWidth = (viewportWidth - gap * (v - 1)) / v;
		this.stepWidth = this.slideWidth + gap;

		this.track.style.gap = gap + 'px';
		for (var i = 0; i < this.allSlides.length; i++) {
			this.allSlides[i].style.width = this.slideWidth + 'px';
			this.allSlides[i].style.flex = '0 0 ' + this.slideWidth + 'px';
		}

		if (this.isStatic) {
			this.setTrackX(0, true);
			return true;
		}

		this.setTrackX(-(this.currentIndex * this.stepWidth), true);
		return true;
	};

	// Directly apply GPU translate3d without relying on CSS transitions.
	SwiftSlide.prototype.setTrackX = function (px, snap) {
		this.currentX = px;
		var out = snap ? snapToDevicePixel(px) : Math.round(px * 1000) / 1000;
		this.track.style.transform = 'translate3d(' + out + 'px, 0px, 0px)';
	};

	SwiftSlide.prototype.stopAnimation = function () {
		if (this.animRaf) {
			window.cancelAnimationFrame(this.animRaf);
			this.animRaf = null;
		}
		this.isAnimating = false;
		this.root.classList.remove('is-animating');
	};

	// Frame-accurate 60/120fps smooth slide transition using requestAnimationFrame.
	SwiftSlide.prototype.animateToX = function (targetX, durationMs, easingFn, onComplete) {
		this.stopAnimation();

		var startX = this.currentX;
		var deltaX = targetX - startX;

		if (Math.abs(deltaX) < 0.25 || durationMs <= 0) {
			this.setTrackX(targetX, true);
			if (typeof onComplete === 'function') {
				onComplete();
			}
			return;
		}

		var self = this;
		var startTime = nowMs();
		var ease = easingFn || easeInOutCubic;

		this.isAnimating = true;
		this.root.classList.add('is-animating');

		function step(frameTime) {
			if (self.isDestroyed) {
				return;
			}
			var tNow = typeof frameTime === 'number' ? frameTime : nowMs();
			var elapsed = tNow - startTime;
			if (elapsed < 0) {
				elapsed = 0;
			}
			var progress = Math.min(1, elapsed / durationMs);
			var eased = ease(progress);

			if (progress < 1) {
				self.setTrackX(startX + deltaX * eased, false);
				self.animRaf = window.requestAnimationFrame(step);
			} else {
				self.animRaf = null;
				self.isAnimating = false;
				self.root.classList.remove('is-animating');
				self.setTrackX(targetX, true);
				if (typeof onComplete === 'function') {
					onComplete();
				}
			}
		}

		this.animRaf = window.requestAnimationFrame(step);
	};

	SwiftSlide.prototype.normalizeLoopPosition = function () {
		if (!this.useLoop || this.stepWidth <= 0) {
			return;
		}
		var total = this.originalSlides.length;
		var minReal = this.cloneCount;
		var maxReal = this.cloneCount + total - 1;

		if (this.currentIndex > maxReal) {
			this.currentIndex -= total;
			this.setTrackX(-(this.currentIndex * this.stepWidth), true);
		} else if (this.currentIndex < minReal) {
			this.currentIndex += total;
			this.setTrackX(-(this.currentIndex * this.stepWidth), true);
		}
	};

	SwiftSlide.prototype.slideTo = function (targetIndex, animate, fromDrag) {
		if (this.isStatic || this.isDestroyed) {
			return;
		}
		if (this.stepWidth <= 0) {
			if (!this.updateGeometry(true)) {
				return;
			}
		}
		if (typeof animate === 'undefined') {
			animate = true;
		}

		var total = this.originalSlides.length;

		if (this.useLoop) {
			var minReal = this.cloneCount;
			var maxReal = this.cloneCount + total - 1;

			// If currently positioned on a clone edge, shift both currentX and indices identically so motion stays 100% seamless.
			if (this.currentIndex > maxReal) {
				var shiftPxBack = total * this.stepWidth;
				this.currentIndex -= total;
				targetIndex -= total;
				this.setTrackX(this.currentX + shiftPxBack, false);
			} else if (this.currentIndex < minReal) {
				var shiftPxFwd = total * this.stepWidth;
				this.currentIndex += total;
				targetIndex += total;
				this.setTrackX(this.currentX - shiftPxFwd, false);
			}

			targetIndex = clamp(targetIndex, 0, this.allSlides.length - this.visibleCount);
			this.currentIndex = targetIndex;
			this.realIndex = (((this.currentIndex - this.cloneCount) % total) + total) % total;
		} else {
			var maxIdx = Math.max(0, total - this.visibleCount);
			this.currentIndex = clamp(targetIndex, 0, maxIdx);
			this.realIndex = this.currentIndex;
		}

		var targetX = -(this.currentIndex * this.stepWidth);
		this.updateUIState();

		if (!animate) {
			this.stopAnimation();
			this.setTrackX(targetX, true);
			this.normalizeLoopPosition();
			return;
		}

		var self = this;
		var easing = fromDrag ? easeOutCubic : easeInOutCubic;
		var duration = fromDrag
			? Math.min(420, Math.max(220, this.currentTransitionSpeed * 0.75))
			: this.currentTransitionSpeed;

		this.animateToX(targetX, duration, easing, function () {
			if (!self.isDestroyed && !self.isDragging) {
				self.normalizeLoopPosition();
			}
		});
	};

	// Advance smoothly from RIGHT to LEFT (track shifts left, next image glides in from right).
	SwiftSlide.prototype.next = function (fromAutoplay, fromDrag) {
		if (this.isStatic) {
			return;
		}
		if (!this.useLoop) {
			var maxIdx = Math.max(0, this.originalSlides.length - this.visibleCount);
			if (this.currentIndex >= maxIdx) {
				if (fromAutoplay) {
					this.slideTo(0, true, false);
				}
				return;
			}
		}
		this.slideTo(this.currentIndex + 1, true, Boolean(fromDrag));
	};

	// Move smoothly from LEFT to RIGHT.
	SwiftSlide.prototype.prev = function (fromDrag) {
		if (this.isStatic) {
			return;
		}
		if (!this.useLoop && this.currentIndex <= 0) {
			return;
		}
		this.slideTo(this.currentIndex - 1, true, Boolean(fromDrag));
	};

	SwiftSlide.prototype.goToReal = function (realIdx) {
		if (this.isStatic) {
			return;
		}
		if (this.useLoop) {
			this.stopAnimation();
			this.normalizeLoopPosition();
			this.slideTo(this.cloneCount + realIdx, true, false);
		} else {
			this.slideTo(realIdx, true, false);
		}
	};

	SwiftSlide.prototype.renderDots = function () {
		if (!this.dotsWrap) {
			return;
		}
		this.dotsWrap.innerHTML = '';
		if (!this.config.showDots || this.isStatic) {
			return;
		}

		var total = this.originalSlides.length;
		var dotCount = this.useLoop ? total : Math.max(1, total - this.visibleCount + 1);
		var frag = document.createDocumentFragment();
		var self = this;

		for (var i = 0; i < dotCount; i++) {
			(function (idx) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'swiftslide-dot';
				btn.setAttribute('role', 'tab');
				btn.setAttribute('aria-label', 'Go to slide ' + (idx + 1));
				btn.addEventListener('click', function (e) {
					e.preventDefault();
					e.stopPropagation();
					self.goToReal(idx);
					self.restartAutoplay();
				});
				frag.appendChild(btn);
			})(i);
		}
		this.dotsWrap.appendChild(frag);
	};

	SwiftSlide.prototype.updateUIState = function () {
		if (this.dotsWrap && this.config.showDots) {
			var dots = this.dotsWrap.querySelectorAll('.swiftslide-dot');
			for (var i = 0; i < dots.length; i++) {
				var active = i === this.realIndex;
				dots[i].classList.toggle('is-active', active);
				dots[i].setAttribute('aria-selected', active ? 'true' : 'false');
			}
		}

		if (!this.useLoop) {
			var maxIdx = Math.max(0, this.originalSlides.length - this.visibleCount);
			if (this.prevBtn) {
				this.prevBtn.disabled = this.currentIndex <= 0;
			}
			if (this.nextBtn) {
				this.nextBtn.disabled = this.currentIndex >= maxIdx;
			}
		} else {
			if (this.prevBtn) {
				this.prevBtn.disabled = false;
			}
			if (this.nextBtn) {
				this.nextBtn.disabled = false;
			}
		}
	};

	SwiftSlide.prototype.scheduleAutoplayTick = function () {
		this.stopAutoplay();
		if (!this.config.autoplay || this.isStatic || this.isDestroyed) {
			return;
		}

		var self = this;
		var delay = Math.max(500, this.currentSpeed);

		this.autoplayTimer = setTimeout(function () {
			if (self.isDestroyed) {
				return;
			}
			var pausedByHover = Boolean(self.config.pauseOnHover && self.isHovered);
			if (!self.isDragging && !self.isZooming && !document.hidden && !pausedByHover) {
				if (self.stepWidth <= 0) {
					self.updateGeometry(true);
				}
				if (self.stepWidth > 0) {
					self.next(true, false);
				}
			}
			self.scheduleAutoplayTick();
		}, delay);
	};

	SwiftSlide.prototype.startAutoplay = function () {
		if (!this.config.autoplay || this.isStatic || this.isDestroyed) {
			this.stopAutoplay();
			return;
		}
		this.scheduleAutoplayTick();
	};

	SwiftSlide.prototype.stopAutoplay = function () {
		if (this.autoplayTimer) {
			clearTimeout(this.autoplayTimer);
			this.autoplayTimer = null;
		}
	};

	SwiftSlide.prototype.restartAutoplay = function () {
		this.stopAutoplay();
		this.startAutoplay();
	};

	SwiftSlide.prototype.stopHoverGlide = function () {
		clearTimeout(this.hoverDwellTimer);
		clearInterval(this.hoverInterval);
		this.hoverDwellTimer = null;
		this.hoverInterval = null;
		this.hoverZone = null;
		this.root.classList.remove('is-hover-left', 'is-hover-right');
	};

	SwiftSlide.prototype.handleHoverMove = function (e) {
		if (!this.config.hoverMove || this.isStatic || this.isDragging || this.isMobile) {
			return;
		}
		var rect = this.stage.getBoundingClientRect();
		if (rect.width <= 0) {
			return;
		}
		var ratio = (e.clientX - rect.left) / rect.width;
		var zone = null;
		if (ratio < 0.22) {
			zone = 'left';
		} else if (ratio > 0.78) {
			zone = 'right';
		}

		if (zone === this.hoverZone) {
			return;
		}

		this.stopHoverGlide();
		if (!zone) {
			return;
		}

		this.hoverZone = zone;
		this.root.classList.toggle('is-hover-left', zone === 'left');
		this.root.classList.toggle('is-hover-right', zone === 'right');

		var self = this;
		var stepFn = zone === 'left' ? function () { self.prev(false); } : function () { self.next(false, false); };
		var intervalMs = Math.max(650, this.currentTransitionSpeed + 260);

		this.hoverDwellTimer = setTimeout(function () {
			if (self.hoverZone !== zone || self.isDestroyed) {
				return;
			}
			stepFn();
			self.hoverInterval = setInterval(function () {
				if (!self.isDragging && !self.isDestroyed) {
					stepFn();
				}
			}, intervalMs);
		}, 180);
	};

	SwiftSlide.prototype.startDrag = function (type, clientX, clientY) {
		if (this.isStatic || this.isDestroyed) {
			return;
		}
		this.stopAutoplay();
		this.stopHoverGlide();
		this.clearSlideHoverZoom();
		this.stopAnimation();
		this.normalizeLoopPosition();

		this.isDragging = true;
		this.dragType = type;
		this.dragAxis = null;
		this.dragStartX = clientX;
		this.dragStartY = clientY;
		this.dragStartTime = Date.now();
		this.dragBaseOffset = this.currentX;
		this.dragDeltaX = 0;
		this.suppressClick = false;

		this.root.classList.add('is-dragging');
	};

	SwiftSlide.prototype.moveDrag = function (clientX, clientY, originalEvent) {
		if (!this.isDragging) {
			return;
		}

		var dx = clientX - this.dragStartX;
		var dy = clientY - this.dragStartY;

		if (this.dragType === 'touch') {
			if (!this.dragAxis) {
				if (Math.abs(dx) < 6 && Math.abs(dy) < 6) {
					return;
				}
				this.dragAxis = Math.abs(dx) >= Math.abs(dy) ? 'x' : 'y';
			}
			if (this.dragAxis === 'y') {
				this.cancelDrag();
				return;
			}
			if (originalEvent && originalEvent.cancelable) {
				originalEvent.preventDefault();
			}
			if (Math.abs(dx) > 6) {
				this.suppressClick = true;
			}
		} else {
			if (Math.abs(dx) > 6) {
				this.suppressClick = true;
			}
		}

		if (!this.useLoop) {
			var maxIdx = Math.max(0, this.originalSlides.length - this.visibleCount);
			if ((this.currentIndex === 0 && dx > 0) || (this.currentIndex === maxIdx && dx < 0)) {
				dx = dx * 0.32;
			}
		}

		this.dragDeltaX = dx;
		this.setTrackX(this.dragBaseOffset + dx, false);
	};

	SwiftSlide.prototype.endDrag = function () {
		if (!this.isDragging) {
			return;
		}
		this.isDragging = false;
		this.dragType = null;
		this.dragAxis = null;
		this.root.classList.remove('is-dragging');

		var dx = this.dragDeltaX;
		var elapsed = Math.max(1, Date.now() - this.dragStartTime);
		var velocity = Math.abs(dx) / elapsed;
		var threshold = Math.min(85, this.slideWidth * 0.2);

		if (Math.abs(dx) > threshold || (Math.abs(dx) > 26 && velocity > 0.32)) {
			if (dx < 0) {
				this.next(false, true);
			} else {
				this.prev(true);
			}
		} else {
			this.slideTo(this.currentIndex, true, true);
		}

		this.dragDeltaX = 0;
		if (this.suppressClick) {
			var selfRef = this;
			setTimeout(function () {
				selfRef.suppressClick = false;
			}, 80);
		}
		this.startAutoplay();
	};

	SwiftSlide.prototype.cancelDrag = function () {
		if (!this.isDragging) {
			return;
		}
		this.isDragging = false;
		this.dragType = null;
		this.dragAxis = null;
		this.dragDeltaX = 0;
		this.root.classList.remove('is-dragging');
		this.slideTo(this.currentIndex, true, true);
		this.startAutoplay();
	};

	SwiftSlide.prototype.bindEvents = function () {
		var self = this;

		// Arrow buttons
		this.bound.onPrev = function (e) {
			if (e) {
				e.preventDefault();
				e.stopPropagation();
			}
			self.prev(false);
			self.restartAutoplay();
		};
		this.bound.onNext = function (e) {
			if (e) {
				e.preventDefault();
				e.stopPropagation();
			}
			self.next(false, false);
			self.restartAutoplay();
		};
		if (this.prevBtn) {
			this.prevBtn.addEventListener('click', this.bound.onPrev);
		}
		if (this.nextBtn) {
			this.nextBtn.addEventListener('click', this.bound.onNext);
		}

		// Hover pause & Hover-edge glide
		this.bound.onMouseEnter = function () {
			self.isHovered = true;
		};
		this.bound.onMouseLeave = function () {
			self.isHovered = false;
			self.stopHoverGlide();
			self.clearSlideHoverZoom();
			if (self.config.pauseOnHover && !self.isDragging) {
				self.restartAutoplay();
			}
		};
		this.bound.onStageMouseMove = function (e) {
			self.handleHoverMove(e);
		};
		this.stage.addEventListener('mouseenter', this.bound.onMouseEnter);
		this.stage.addEventListener('mouseleave', this.bound.onMouseLeave);
		if (this.config.hoverMove) {
			this.stage.addEventListener('mousemove', this.bound.onStageMouseMove);
		}

		// Desktop hover cursor zoom + click-to-zoom lightbox on single product gallery sliders
		if (this.config.zoomEnabled) {
			this.bound.onZoomMouseMove = function (e) {
				if (self.isDragging || self.isMobile || self.isDestroyed) {
					return;
				}
				if (e.target.closest('.swiftslide-arrow, .swiftslide-zoom-btn, .swiftslide-dots')) {
					self.clearSlideHoverZoom();
					return;
				}
				var media = e.target.closest('.swiftslide-media');
				if (!media) {
					self.clearSlideHoverZoom();
					return;
				}
				var rect = media.getBoundingClientRect();
				if (rect.width <= 0 || rect.height <= 0) {
					return;
				}
				var xPct = clamp(((e.clientX - rect.left) / rect.width) * 100, 0, 100);
				var yPct = clamp(((e.clientY - rect.top) / rect.height) * 100, 0, 100);
				if (self.zoomMedia && self.zoomMedia !== media) {
					self.zoomMedia.classList.remove('is-zooming');
				}
				media.style.setProperty('--ss-zoom-x', xPct.toFixed(2) + '%');
				media.style.setProperty('--ss-zoom-y', yPct.toFixed(2) + '%');
				media.classList.add('is-zooming');
				self.zoomMedia = media;
				self.isZooming = true;
			};
			this.bound.onZoomMouseLeave = function () {
				self.clearSlideHoverZoom();
			};
			this.viewport.addEventListener('mousemove', this.bound.onZoomMouseMove);
			this.viewport.addEventListener('mouseleave', this.bound.onZoomMouseLeave);

			if (this.zoomBtn) {
				this.bound.onZoomBtnClick = function (e) {
					e.preventDefault();
					e.stopPropagation();
					self.clearSlideHoverZoom();
					openZoomLightboxFromSlider(self, self.realIndex);
				};
				this.zoomBtn.addEventListener('click', this.bound.onZoomBtnClick);
			}

			this.bound.onZoomSlideClick = function (e) {
				if (self.suppressClick) {
					return;
				}
				if (e.target.closest('.swiftslide-arrow, .swiftslide-dots, .swiftslide-zoom-btn')) {
					return;
				}
				var slideEl = e.target.closest('.swiftslide-slide');
				var clickedIdx = slideEl ? parseInt(slideEl.getAttribute('data-slide-index'), 10) : self.realIndex;
				if (isNaN(clickedIdx)) {
					clickedIdx = self.realIndex;
				}
				e.preventDefault();
				self.clearSlideHoverZoom();
				openZoomLightboxFromSlider(self, clickedIdx);
			};
			this.viewport.addEventListener('click', this.bound.onZoomSlideClick);
		}

		// Mouse Click & Drag
		if (this.config.mouseDrag) {
			this.bound.onMouseDown = function (e) {
				if (e.button !== 0) {
					return;
				}
				if (e.target.closest('.swiftslide-arrow, .swiftslide-dots, .swiftslide-zoom-btn')) {
					return;
				}
				e.preventDefault();
				self.startDrag('mouse', e.clientX, e.clientY);
			};
			this.bound.onDocMouseMove = function (e) {
				if (self.isDragging && self.dragType === 'mouse') {
					self.moveDrag(e.clientX, e.clientY, e);
				}
			};
			this.bound.onDocMouseUp = function () {
				if (self.isDragging && self.dragType === 'mouse') {
					self.endDrag();
				}
			};
			this.viewport.addEventListener('mousedown', this.bound.onMouseDown);
			document.addEventListener('mousemove', this.bound.onDocMouseMove);
			document.addEventListener('mouseup', this.bound.onDocMouseUp);
		}

		// Suppress link click right after dragging
		this.bound.onViewportClick = function (e) {
			if (self.suppressClick) {
				e.preventDefault();
				e.stopPropagation();
				self.suppressClick = false;
			}
		};
		this.viewport.addEventListener('click', this.bound.onViewportClick, true);

		// Touch Swipe
		if (this.config.touchDrag) {
			this.bound.onTouchStart = function (e) {
				if (!e.touches || e.touches.length !== 1) {
					return;
				}
				if (e.target.closest('.swiftslide-arrow, .swiftslide-dots, .swiftslide-zoom-btn')) {
					return;
				}
				self.startDrag('touch', e.touches[0].clientX, e.touches[0].clientY);
			};
			this.bound.onTouchMove = function (e) {
				if (!self.isDragging || self.dragType !== 'touch' || !e.touches || !e.touches.length) {
					return;
				}
				self.moveDrag(e.touches[0].clientX, e.touches[0].clientY, e);
			};
			this.bound.onTouchEnd = function () {
				if (self.isDragging && self.dragType === 'touch') {
					self.endDrag();
				}
			};
			this.bound.onTouchCancel = function () {
				if (self.isDragging && self.dragType === 'touch') {
					self.cancelDrag();
				}
			};
			this.viewport.addEventListener('touchstart', this.bound.onTouchStart, { passive: true });
			this.viewport.addEventListener('touchmove', this.bound.onTouchMove, { passive: false });
			this.viewport.addEventListener('touchend', this.bound.onTouchEnd, { passive: true });
			this.viewport.addEventListener('touchcancel', this.bound.onTouchCancel, { passive: true });
		}

		// Keyboard arrows
		if (this.config.keyboardNav) {
			this.bound.onKeyDown = function (e) {
				if (e.key === 'ArrowRight') {
					e.preventDefault();
					self.next(false, false);
					self.restartAutoplay();
				} else if (e.key === 'ArrowLeft') {
					e.preventDefault();
					self.prev(false);
					self.restartAutoplay();
				}
			};
			this.root.addEventListener('keydown', this.bound.onKeyDown);
		}

		// Resume cleanly when browser tab becomes visible again
		this.bound.onVisibilityChange = function () {
			if (!document.hidden && !self.isDestroyed) {
				self.stopAnimation();
				self.normalizeLoopPosition();
				self.setTrackX(-(self.currentIndex * self.stepWidth), true);
				self.restartAutoplay();
			}
		};
		document.addEventListener('visibilitychange', this.bound.onVisibilityChange);

		// Resize & Viewport Observer (ignores < 2px jitter so smooth animations are never interrupted)
		var resizeDebounce = null;
		this.bound.onResize = function () {
			clearTimeout(resizeDebounce);
			resizeDebounce = setTimeout(function () {
				if (!self.isDestroyed) {
					self.evaluateMode(false);
				}
			}, 90);
		};
		window.addEventListener('resize', this.bound.onResize);

		if (typeof window.ResizeObserver === 'function') {
			this.resizeObserver = new window.ResizeObserver(function () {
				if (self.isDestroyed || self.isDragging) {
					return;
				}
				var w = self.viewport ? self.viewport.clientWidth : 0;
				if (w > 0 && Math.abs(w - self.lastViewportWidth) >= 2) {
					self.evaluateMode(false);
				}
			});
			this.resizeObserver.observe(this.viewport);
		}
	};

	SwiftSlide.prototype.clearSlideHoverZoom = function () {
		this.isZooming = false;
		if (this.zoomMedia) {
			this.zoomMedia.classList.remove('is-zooming');
			this.zoomMedia = null;
		}
	};

	SwiftSlide.prototype.destroy = function () {
		this.isDestroyed = true;
		this.stopAutoplay();
		this.stopAnimation();
		this.stopHoverGlide();
		this.clearSlideHoverZoom();

		if (this.initRaf) {
			window.cancelAnimationFrame(this.initRaf);
			this.initRaf = null;
		}

		if (this.resizeObserver) {
			this.resizeObserver.disconnect();
			this.resizeObserver = null;
		}

		window.removeEventListener('resize', this.bound.onResize);
		if (this.bound.onVisibilityChange) {
			document.removeEventListener('visibilitychange', this.bound.onVisibilityChange);
		}
		if (this.prevBtn && this.bound.onPrev) {
			this.prevBtn.removeEventListener('click', this.bound.onPrev);
		}
		if (this.nextBtn && this.bound.onNext) {
			this.nextBtn.removeEventListener('click', this.bound.onNext);
		}
		if (this.stage) {
			this.stage.removeEventListener('mouseenter', this.bound.onMouseEnter);
			this.stage.removeEventListener('mouseleave', this.bound.onMouseLeave);
			if (this.bound.onStageMouseMove) {
				this.stage.removeEventListener('mousemove', this.bound.onStageMouseMove);
			}
		}
		if (this.zoomBtn && this.bound.onZoomBtnClick) {
			this.zoomBtn.removeEventListener('click', this.bound.onZoomBtnClick);
		}
		if (this.viewport) {
			if (this.bound.onZoomMouseMove) {
				this.viewport.removeEventListener('mousemove', this.bound.onZoomMouseMove);
				this.viewport.removeEventListener('mouseleave', this.bound.onZoomMouseLeave);
			}
			if (this.bound.onZoomSlideClick) {
				this.viewport.removeEventListener('click', this.bound.onZoomSlideClick);
			}
			if (this.bound.onMouseDown) {
				this.viewport.removeEventListener('mousedown', this.bound.onMouseDown);
				document.removeEventListener('mousemove', this.bound.onDocMouseMove);
				document.removeEventListener('mouseup', this.bound.onDocMouseUp);
			}
			if (this.bound.onViewportClick) {
				this.viewport.removeEventListener('click', this.bound.onViewportClick, true);
			}
			if (this.bound.onTouchStart) {
				this.viewport.removeEventListener('touchstart', this.bound.onTouchStart);
				this.viewport.removeEventListener('touchmove', this.bound.onTouchMove);
				this.viewport.removeEventListener('touchend', this.bound.onTouchEnd);
				this.viewport.removeEventListener('touchcancel', this.bound.onTouchCancel);
			}
		}
		if (this.bound.onKeyDown) {
			this.root.removeEventListener('keydown', this.bound.onKeyDown);
		}

		var clones = this.track ? this.track.querySelectorAll('.swiftslide-slide.is-clone') : [];
		for (var i = 0; i < clones.length; i++) {
			clones[i].parentNode.removeChild(clones[i]);
		}

		delete this.root._swiftslideInstance;
	};

	/* ======================================================================
	   Interactive Zoom In / Zoom Out Lightbox + Block Gallery Fallback
	   ====================================================================== */
	var lightboxState = {
		el: null,
		img: null,
		stage: null,
		counter: null,
		scaleBadge: null,
		zoomInBtn: null,
		zoomOutBtn: null,
		prevBtn: null,
		nextBtn: null,
		thumbsWrap: null,
		slides: [],
		index: 0,
		scale: 1,
		tx: 0,
		ty: 0,
		isPanning: false,
		panStartX: 0,
		panStartY: 0,
		panOrigX: 0,
		panOrigY: 0,
		pinchStartDist: 0,
		pinchStartScale: 1,
		swipeStartX: 0,
		swipeStartY: 0,
		lastTapTime: 0,
		sourceSlider: null
	};

	function ensureLightbox() {
		if (lightboxState.el) {
			return lightboxState.el;
		}
		var el = document.createElement('div');
		el.id = 'wcipc-zoom-lightbox';
		el.className = 'wcipc-zoom-lightbox';
		el.setAttribute('role', 'dialog');
		el.setAttribute('aria-modal', 'true');
		el.setAttribute('aria-label', 'Product image zoom viewer');
		el.innerHTML =
			'<div class="wcipc-zoom-lb-bar">' +
				'<span class="wcipc-zoom-lb-counter">1 / 1</span>' +
				'<div class="wcipc-zoom-lb-controls">' +
					'<button type="button" class="wcipc-zoom-lb-btn wcipc-zoom-lb-out" aria-label="Zoom out" title="Zoom Out (-)">' +
						'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="8" y1="11" x2="14" y2="11"/></svg>' +
						'<span class="wcipc-zoom-lb-btn-text">Zoom Out</span>' +
					'</button>' +
					'<span class="wcipc-zoom-lb-scale" title="Click to reset zoom">100%</span>' +
					'<button type="button" class="wcipc-zoom-lb-btn wcipc-zoom-lb-in" aria-label="Zoom in" title="Zoom In (+)">' +
						'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>' +
						'<span class="wcipc-zoom-lb-btn-text">Zoom In</span>' +
					'</button>' +
					'<button type="button" class="wcipc-zoom-lb-btn wcipc-zoom-lb-reset" aria-label="Reset zoom" title="Reset Zoom (0)">Reset</button>' +
					'<button type="button" class="wcipc-zoom-lb-btn wcipc-zoom-lb-close" aria-label="Close zoom viewer" title="Close (Esc)">&times;</button>' +
				'</div>' +
			'</div>' +
			'<div class="wcipc-zoom-lb-stage">' +
				'<button type="button" class="wcipc-zoom-lb-nav wcipc-zoom-lb-prev" aria-label="Previous image"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg></button>' +
				'<img class="wcipc-zoom-lb-img" src="" alt="" draggable="false" />' +
				'<button type="button" class="wcipc-zoom-lb-nav wcipc-zoom-lb-next" aria-label="Next image"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></button>' +
			'</div>' +
			'<div class="wcipc-zoom-lb-thumbs"></div>';

		document.body.appendChild(el);
		lightboxState.el = el;
		lightboxState.img = el.querySelector('.wcipc-zoom-lb-img');
		lightboxState.stage = el.querySelector('.wcipc-zoom-lb-stage');
		lightboxState.counter = el.querySelector('.wcipc-zoom-lb-counter');
		lightboxState.scaleBadge = el.querySelector('.wcipc-zoom-lb-scale');
		lightboxState.zoomInBtn = el.querySelector('.wcipc-zoom-lb-in');
		lightboxState.zoomOutBtn = el.querySelector('.wcipc-zoom-lb-out');
		lightboxState.prevBtn = el.querySelector('.wcipc-zoom-lb-prev');
		lightboxState.nextBtn = el.querySelector('.wcipc-zoom-lb-next');
		lightboxState.thumbsWrap = el.querySelector('.wcipc-zoom-lb-thumbs');

		bindLightboxEvents();
		return el;
	}

	function applyLightboxTransform() {
		var s = lightboxState;
		if (!s.img || !s.stage) {
			return;
		}
		if (s.scale <= 1.01) {
			s.scale = 1;
			s.tx = 0;
			s.ty = 0;
		} else {
			var maxPanX = Math.max(80, ((s.img.clientWidth || 320) * (s.scale - 1)) / 2 + 40);
			var maxPanY = Math.max(80, ((s.img.clientHeight || 320) * (s.scale - 1)) / 2 + 40);
			s.tx = clamp(s.tx, -maxPanX, maxPanX);
			s.ty = clamp(s.ty, -maxPanY, maxPanY);
		}

		s.img.style.transform = 'translate3d(' + s.tx.toFixed(1) + 'px, ' + s.ty.toFixed(1) + 'px, 0) scale(' + s.scale.toFixed(3) + ')';
		s.stage.classList.toggle('is-zoomed', s.scale > 1.01);
		if (s.scaleBadge) {
			s.scaleBadge.textContent = Math.round(s.scale * 100) + '%';
		}
		if (s.zoomOutBtn) {
			s.zoomOutBtn.disabled = s.scale <= 1.01;
		}
		if (s.zoomInBtn) {
			s.zoomInBtn.disabled = s.scale >= 3.99;
		}
	}

	function setLightboxScale(newScale, focalClientX, focalClientY) {
		var s = lightboxState;
		var oldScale = s.scale;
		var clamped = clamp(newScale, 1, 4);
		if (Math.abs(clamped - oldScale) < 0.001) {
			return;
		}
		if (clamped <= 1.01) {
			s.scale = 1;
			s.tx = 0;
			s.ty = 0;
		} else {
			if (typeof focalClientX === 'number' && typeof focalClientY === 'number' && s.stage) {
				var rect = s.stage.getBoundingClientRect();
				var cx = focalClientX - (rect.left + rect.width / 2);
				var cy = focalClientY - (rect.top + rect.height / 2);
				var ratio = clamped / oldScale;
				s.tx = cx - ratio * (cx - s.tx);
				s.ty = cy - ratio * (cy - s.ty);
			}
			s.scale = clamped;
		}
		applyLightboxTransform();
	}

	function renderLightboxSlide(idx) {
		var s = lightboxState;
		if (!s.slides.length) {
			return;
		}
		s.index = ((idx % s.slides.length) + s.slides.length) % s.slides.length;
		var item = s.slides[s.index];
		s.scale = 1;
		s.tx = 0;
		s.ty = 0;
		s.img.src = item.src;
		s.img.alt = item.alt || '';
		s.counter.textContent = (s.index + 1) + ' / ' + s.slides.length;
		var showNav = s.slides.length > 1;
		s.prevBtn.style.display = showNav ? '' : 'none';
		s.nextBtn.style.display = showNav ? '' : 'none';

		if (s.thumbsWrap) {
			var thumbBtns = s.thumbsWrap.querySelectorAll('.wcipc-zoom-lb-thumb');
			for (var i = 0; i < thumbBtns.length; i++) {
				thumbBtns[i].classList.toggle('is-active', i === s.index);
			}
		}
		if (s.sourceSlider && !s.sourceSlider.isDestroyed) {
			s.sourceSlider.goToReal(s.index);
		}
		applyLightboxTransform();
	}

	function closeZoomLightbox() {
		var s = lightboxState;
		if (!s.el || !s.el.classList.contains('is-open')) {
			return;
		}
		s.el.classList.remove('is-open');
		s.isPanning = false;
		s.stage.classList.remove('is-panning');
		document.documentElement.style.overflow = '';
		if (s.sourceSlider && !s.sourceSlider.isDestroyed) {
			s.sourceSlider.startAutoplay();
		}
		s.sourceSlider = null;
	}

	function openZoomLightbox(slides, startIdx, sourceSlider) {
		if (!slides || !slides.length) {
			return;
		}
		ensureLightbox();
		var s = lightboxState;
		s.slides = slides;
		s.sourceSlider = sourceSlider || null;
		if (s.sourceSlider) {
			s.sourceSlider.stopAutoplay();
		}
		s.thumbsWrap.innerHTML = '';
		if (slides.length > 1) {
			var frag = document.createDocumentFragment();
			for (var i = 0; i < slides.length; i++) {
				(function (thumbIdx) {
					var btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'wcipc-zoom-lb-thumb';
					btn.setAttribute('aria-label', 'View image ' + (thumbIdx + 1));
					var tImg = document.createElement('img');
					tImg.src = slides[thumbIdx].thumb || slides[thumbIdx].src;
					tImg.alt = slides[thumbIdx].alt || '';
					btn.appendChild(tImg);
					btn.addEventListener('click', function () {
						renderLightboxSlide(thumbIdx);
					});
					frag.appendChild(btn);
				})(i);
			}
			s.thumbsWrap.appendChild(frag);
		}
		document.documentElement.style.overflow = 'hidden';
		s.el.classList.add('is-open');
		renderLightboxSlide(startIdx || 0);
	}

	function openZoomLightboxFromSlider(slider, startIdx) {
		if (!slider || !slider.originalSlides) {
			return;
		}
		var slides = [];
		for (var i = 0; i < slider.originalSlides.length; i++) {
			var img = slider.originalSlides[i].querySelector('img.swiftslide-img');
			if (img) {
				slides.push({
					src: img.getAttribute('data-zoom-src') || img.getAttribute('src') || img.currentSrc || '',
					thumb: img.getAttribute('src') || img.currentSrc || '',
					alt: img.getAttribute('alt') || ''
				});
			}
		}
		openZoomLightbox(slides, startIdx || 0, slider);
	}

	function bindLightboxEvents() {
		var s = lightboxState;
		s.el.querySelector('.wcipc-zoom-lb-close').addEventListener('click', closeZoomLightbox);
		s.zoomInBtn.addEventListener('click', function () {
			setLightboxScale(s.scale + 0.5);
		});
		s.zoomOutBtn.addEventListener('click', function () {
			setLightboxScale(s.scale - 0.5);
		});
		s.el.querySelector('.wcipc-zoom-lb-reset').addEventListener('click', function () {
			setLightboxScale(1);
		});
		s.scaleBadge.addEventListener('click', function () {
			setLightboxScale(1);
		});
		s.prevBtn.addEventListener('click', function (e) {
			e.stopPropagation();
			renderLightboxSlide(s.index - 1);
		});
		s.nextBtn.addEventListener('click', function (e) {
			e.stopPropagation();
			renderLightboxSlide(s.index + 1);
		});

		s.stage.addEventListener('dblclick', function (e) {
			if (e.target.closest('.wcipc-zoom-lb-nav')) {
				return;
			}
			setLightboxScale(s.scale > 1.05 ? 1 : 2.25, e.clientX, e.clientY);
		});

		s.stage.addEventListener('wheel', function (e) {
			e.preventDefault();
			var delta = e.deltaY < 0 ? 0.35 : -0.35;
			setLightboxScale(s.scale + delta, e.clientX, e.clientY);
		}, { passive: false });

		s.stage.addEventListener('mousedown', function (e) {
			if (e.button !== 0 || e.target.closest('.wcipc-zoom-lb-nav')) {
				return;
			}
			if (e.target === s.stage && s.scale <= 1.01) {
				closeZoomLightbox();
				return;
			}
			if (s.scale > 1.01) {
				e.preventDefault();
				s.isPanning = true;
				s.panStartX = e.clientX;
				s.panStartY = e.clientY;
				s.panOrigX = s.tx;
				s.panOrigY = s.ty;
				s.stage.classList.add('is-panning');
			}
		});

		document.addEventListener('mousemove', function (e) {
			if (!s.isPanning || !s.el.classList.contains('is-open')) {
				return;
			}
			s.tx = s.panOrigX + (e.clientX - s.panStartX);
			s.ty = s.panOrigY + (e.clientY - s.panStartY);
			applyLightboxTransform();
		});

		document.addEventListener('mouseup', function () {
			if (s.isPanning) {
				s.isPanning = false;
				s.stage.classList.remove('is-panning');
			}
		});

		function getTouchDist(t1, t2) {
			var dx = t2.clientX - t1.clientX;
			var dy = t2.clientY - t1.clientY;
			return Math.sqrt(dx * dx + dy * dy);
		}

		s.stage.addEventListener('touchstart', function (e) {
			if (e.target.closest('.wcipc-zoom-lb-nav')) {
				return;
			}
			if (e.touches.length === 2) {
				s.pinchStartDist = getTouchDist(e.touches[0], e.touches[1]);
				s.pinchStartScale = s.scale;
				s.isPanning = false;
			} else if (e.touches.length === 1) {
				var now = Date.now();
				if (now - s.lastTapTime < 280) {
					setLightboxScale(s.scale > 1.05 ? 1 : 2.25, e.touches[0].clientX, e.touches[0].clientY);
					s.lastTapTime = 0;
					return;
				}
				s.lastTapTime = now;
				if (s.scale > 1.01) {
					s.isPanning = true;
					s.panStartX = e.touches[0].clientX;
					s.panStartY = e.touches[0].clientY;
					s.panOrigX = s.tx;
					s.panOrigY = s.ty;
				} else {
					s.swipeStartX = e.touches[0].clientX;
					s.swipeStartY = e.touches[0].clientY;
				}
			}
		}, { passive: true });

		s.stage.addEventListener('touchmove', function (e) {
			if (e.touches.length === 2 && s.pinchStartDist > 0) {
				e.preventDefault();
				var curDist = getTouchDist(e.touches[0], e.touches[1]);
				var midX = (e.touches[0].clientX + e.touches[1].clientX) / 2;
				var midY = (e.touches[0].clientY + e.touches[1].clientY) / 2;
				setLightboxScale(s.pinchStartScale * (curDist / s.pinchStartDist), midX, midY);
			} else if (e.touches.length === 1 && s.isPanning) {
				e.preventDefault();
				s.tx = s.panOrigX + (e.touches[0].clientX - s.panStartX);
				s.ty = s.panOrigY + (e.touches[0].clientY - s.panStartY);
				applyLightboxTransform();
			}
		}, { passive: false });

		s.stage.addEventListener('touchend', function (e) {
			if (e.touches.length < 2) {
				s.pinchStartDist = 0;
			}
			if (e.touches.length === 0) {
				if (s.isPanning) {
					s.isPanning = false;
				} else if (s.scale <= 1.01 && s.slides.length > 1 && e.changedTouches && e.changedTouches.length) {
					var dx = e.changedTouches[0].clientX - s.swipeStartX;
					var dy = e.changedTouches[0].clientY - s.swipeStartY;
					if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy)) {
						renderLightboxSlide(dx < 0 ? s.index + 1 : s.index - 1);
					}
				}
			}
		}, { passive: true });

		document.addEventListener('keydown', function (e) {
			if (!s.el || !s.el.classList.contains('is-open')) {
				return;
			}
			if (e.key === 'Escape') {
				closeZoomLightbox();
			} else if (e.key === '+' || e.key === '=') {
				e.preventDefault();
				setLightboxScale(s.scale + 0.5);
			} else if (e.key === '-' || e.key === '_') {
				e.preventDefault();
				setLightboxScale(s.scale - 0.5);
			} else if (e.key === '0') {
				e.preventDefault();
				setLightboxScale(1);
			} else if (e.key === 'ArrowRight' && s.slides.length > 1) {
				e.preventDefault();
				renderLightboxSlide(s.index + 1);
			} else if (e.key === 'ArrowLeft' && s.slides.length > 1) {
				e.preventDefault();
				renderLightboxSlide(s.index - 1);
			}
		});
	}

	function collectGallerySlides(gallery) {
		var imgs = gallery.querySelectorAll('img:not(.zoomImg)');
		var slides = [];
		for (var j = 0; j < imgs.length; j++) {
			var full = imgs[j].getAttribute('data-large_image') || imgs[j].getAttribute('src') || imgs[j].currentSrc || '';
			if (full) {
				slides.push({
					src: full,
					thumb: imgs[j].getAttribute('src') || full,
					alt: imgs[j].getAttribute('alt') || ''
				});
			}
		}
		return slides;
	}

	function initFallbackProductGalleryZoom() {
		if (!document.body || !document.body.classList.contains('wcipc-sp-zoom-enabled')) {
			return;
		}
		var galleries = document.querySelectorAll('.woocommerce-product-gallery:not(.wcipc-swiftslide-product-gallery), .wp-block-woocommerce-product-gallery:not(.wcipc-swiftslide-product-gallery), .wp-block-woocommerce-product-image-gallery:not(.wcipc-swiftslide-product-gallery)');
		for (var i = 0; i < galleries.length; i++) {
			(function (gallery) {
				if (gallery.getAttribute('data-wcipc-zoom-bound')) {
					return;
				}
				if (gallery.querySelector('.zoomImg') && gallery.querySelector('.woocommerce-product-gallery__trigger') && document.querySelector('.pswp')) {
					return;
				}
				var imgs = gallery.querySelectorAll('img:not(.zoomImg)');
				if (!imgs.length) {
					return;
				}
				var initialSlides = collectGallerySlides(gallery);
				if (!initialSlides.length) {
					return;
				}
				gallery.setAttribute('data-wcipc-zoom-bound', '1');
				imgs.forEach(function (img, idx) {
					var host = img.closest('.woocommerce-product-gallery__image, figure, a') || img.parentElement;
					if (!host) {
						return;
					}
					if (!gallery.querySelector('.zoomImg')) {
						host.classList.add('wcipc-fallback-zoom-host');
						host.addEventListener('mousemove', function (e) {
							if (window.innerWidth <= 768) return;
							var r = host.getBoundingClientRect();
							if (r.width <= 0 || r.height <= 0) return;
							host.style.setProperty('--ss-zoom-x', clamp(((e.clientX - r.left) / r.width) * 100, 0, 100).toFixed(2) + '%');
							host.style.setProperty('--ss-zoom-y', clamp(((e.clientY - r.top) / r.height) * 100, 0, 100).toFixed(2) + '%');
							host.classList.add('is-zooming');
						});
						host.addEventListener('mouseleave', function () {
							host.classList.remove('is-zooming');
						});
					}
					host.addEventListener('click', function (e) {
						if (gallery.querySelector('.woocommerce-product-gallery__trigger') && document.querySelector('.pswp')) {
							return;
						}
						e.preventDefault();
						openZoomLightbox(collectGallerySlides(gallery), idx, null);
					});
				});
				var existingTrig = gallery.querySelector('.woocommerce-product-gallery__trigger');
				if (existingTrig) {
					existingTrig.addEventListener('click', function (e) {
						if (document.querySelector('.pswp')) {
							return;
						}
						e.preventDefault();
						e.stopPropagation();
						openZoomLightbox(collectGallerySlides(gallery), 0, null);
					});
				} else {
					var zBtn = document.createElement('button');
					zBtn.type = 'button';
					zBtn.className = 'wcipc-fallback-zoom-btn';
					zBtn.setAttribute('aria-label', 'Zoom in image');
					zBtn.setAttribute('title', 'Zoom In / Out');
					zBtn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg>';
					zBtn.addEventListener('click', function (e) {
						e.preventDefault();
						e.stopPropagation();
						openZoomLightbox(collectGallerySlides(gallery), 0, null);
					});
					gallery.style.position = gallery.style.position || 'relative';
					gallery.appendChild(zBtn);
				}
			})(galleries[i]);
		}
	}

	SwiftSlide.openZoomLightbox = openZoomLightbox;

	SwiftSlide.initAll = function (context) {
		var scope = context || document;
		var nodes = scope.querySelectorAll('.swiftslide-root:not([data-manual-init="true"])');
		for (var i = 0; i < nodes.length; i++) {
			if (!nodes[i]._swiftslideInstance) {
				new SwiftSlide(nodes[i]);
			}
		}
		if (scope === document) {
			initFallbackProductGalleryZoom();
		}
	};

	window.SwiftSlide = SwiftSlide;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			SwiftSlide.initAll();
		});
	} else {
		SwiftSlide.initAll();
	}

	window.addEventListener('load', function () {
		SwiftSlide.initAll();
		setTimeout(initFallbackProductGalleryZoom, 350);
	});

	if (window.jQuery) {
		window.jQuery(window).on('elementor/frontend/init', function () {
			if (window.elementorFrontend && window.elementorFrontend.hooks) {
				window.elementorFrontend.hooks.addAction('frontend/element_ready/global', function ($scope) {
					SwiftSlide.initAll($scope && $scope[0] ? $scope[0] : document);
				});
			}
		});
		window.jQuery(document.body).on('updated_wc_div wc_fragments_refreshed post-load yith-infs-added-elem jet-filter-content-rendered', function () {
			SwiftSlide.initAll();
		});

		// Sync WooCommerce variable product variation image changes with SwiftSlide Product Gallery Sliders
		var $spGalleryForm = window.jQuery('form.variations_form');
		if ($spGalleryForm.length) {
			$spGalleryForm.on('found_variation', function (event, variation) {
				if (!variation) {
					return;
				}
				var $root = window.jQuery('.wcipc-swiftslide-product-gallery .swiftslide-root').first();
				if (!$root.length || !$root[0]._swiftslideInstance) {
					return;
				}
				var inst = $root[0]._swiftslideInstance;
				var attId = variation.image_id ? String(variation.image_id) : '';
				if (attId) {
					var $matched = $root.find('.swiftslide-slide:not(.is-clone)[data-attachment-id="' + attId + '"]').first();
					if ($matched.length) {
						var idx = parseInt($matched.attr('data-slide-index'), 10);
						if (!isNaN(idx)) {
							inst.goToReal(idx);
							return;
						}
					}
				}
				var varImg = (variation.image && (variation.image.full_src || variation.image.src)) ? (variation.image.full_src || variation.image.src) : '';
				if (varImg) {
					$root.find('.swiftslide-slide[data-slide-index="0"] img.swiftslide-img').each(function () {
						if (!this.getAttribute('data-orig-src')) {
							this.setAttribute('data-orig-src', this.getAttribute('src') || '');
						}
						this.setAttribute('src', varImg);
					});
					inst.goToReal(0);
				}
			});

			$spGalleryForm.on('reset_data', function () {
				var $root = window.jQuery('.wcipc-swiftslide-product-gallery .swiftslide-root').first();
				if (!$root.length) {
					return;
				}
				$root.find('.swiftslide-slide[data-slide-index="0"] img.swiftslide-img[data-orig-src]').each(function () {
					this.setAttribute('src', this.getAttribute('data-orig-src'));
				});
				if ($root[0]._swiftslideInstance) {
					$root[0]._swiftslideInstance.goToReal(0);
				}
			});
		}
	}
})(window, document);
