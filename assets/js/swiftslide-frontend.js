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
		keyboardNav: true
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
			if (!self.isDragging && !document.hidden && !pausedByHover) {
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

		// Mouse Click & Drag
		if (this.config.mouseDrag) {
			this.bound.onMouseDown = function (e) {
				if (e.button !== 0) {
					return;
				}
				if (e.target.closest('.swiftslide-arrow, .swiftslide-dots')) {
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

	SwiftSlide.prototype.destroy = function () {
		this.isDestroyed = true;
		this.stopAutoplay();
		this.stopAnimation();
		this.stopHoverGlide();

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
		if (this.viewport) {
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

	SwiftSlide.initAll = function (context) {
		var scope = context || document;
		var nodes = scope.querySelectorAll('.swiftslide-root:not([data-manual-init="true"])');
		for (var i = 0; i < nodes.length; i++) {
			if (!nodes[i]._swiftslideInstance) {
				new SwiftSlide(nodes[i]);
			}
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
