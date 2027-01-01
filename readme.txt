=== FunnelCrafts ===
Contributors: funnelcrafts
Tags: woocommerce, one page checkout, sales funnel, upsell, slider, carousel, elementor, meta pixel, tiktok pixel, cod protection
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 9.6
Stable tag: 1.5.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one WooCommerce conversion funnel & visual slider studio: one-page instant checkouts, upsells, direct product checkout, incomplete order recovery, fraud shield, Meta & TikTok Pixel/CAPI, Elementor Thank You pages, and Sliders Studio.

== Description ==

**FunnelCrafts** unites high-converting WooCommerce checkout funnels and a frame-accurate responsive JavaScript slider engine into a single cohesive WordPress plugin.

= Conversion Funnel Engine =
* Unlimited saved Offer Funnels with dedicated Elementor landing pages & Thank You pages
* Optional one-click Upsells, custom billing/order fields, custom titles, and CTA styling
* Single Product Direct Checkout and Catalog & Shop customizer
* Incomplete Orders recovery studio with live phone/field capture
* COD Bot & Fraud Shield (rate limiting, phone/IP/cookie fingerprinting, Bangladesh phone validation)
* Meta Pixel + Conversions API (CAPI) & TikTok Pixel + Events API (global and per-funnel)
* Custom Header & Footer Scripts / CSS injector with CodeMirror IDE
* Portable JSON Funnel Export & Import (fully compatible with legacy WocomPilot & FunnelCraft JSON exports)

= Sliders Studio (Integrated Responsive Carousel Engine) =
* Frame-accurate smooth right-to-left transitions with full-quality image rendering
* Independent Desktop (1–6 slides) & Mobile (1 or 2 slides) speed, spacing, and aspect-ratio controls
* Live Interactive Visual Studio preview with instant Desktop/Mobile viewport toggle
* Drag-and-drop slide ordering, caption overlays, click URLs, and touch/mouse/hover interaction
* Works both with WooCommerce funnels and standalone (no WooCommerce required for sliders)

= Shortcodes & Elementor Widgets =
* `[funnelcrafts_checkout id="X"]` (legacy `[custom_product_checkout id="X"]` supported)
* `[funnelcrafts_thankyou]` (legacy `[wcipc_thankyou]` supported)
* `[funnelcrafts_slider id="X"]` (legacy `[swiftslide id="X"]` supported)
* Native Elementor widgets grouped under the **FunnelCrafts** category: *FunnelCrafts Offer Checkout*, *FunnelCrafts Thank You*, and *FunnelCrafts Slider*

== Installation ==

1. Deactivate any standalone copies of WocomPilot or SwiftSlide first (your existing offers, settings, and sliders are automatically preserved).
2. Upload `funnelcrafts.zip` via **Plugins → Add New → Upload Plugin**.
3. Activate **FunnelCrafts** and open **FunnelCrafts** from the WordPress admin sidebar.

== Changelog ==

= 1.5.7 =
* Fixed Conditional Page Path / URL Rules — Checkout Form body visibility and + Add Conditional Script Rule / + Add Condition responsiveness, and compressed the top menubar into 7 inline tabs by grouping Direct Checkout (Product Page Checkout + Catalog Customizer) and Scripts (Checkout Form Rules + Header & Footer Scripts).

= 1.5.6 =
* Streamlined Checkout Scripts panel to keep only Conditional Page Path / URL Rules — Checkout Form, fixed conditional checkout scripts to render on all matched checkout forms (including Single Product Direct Checkout, Catalog Direct Checkout, Offer Funnels, Classic & Block Checkout) with UTF-8/percent-encoded path preservation, and fixed the top navigation bar so all 9 menu items remain visible without clipping.

= 1.5.5 =
* Removed URL conditional rules from Header & Footer Scripts (restored to v1.5.3 behavior) and added Before & After Checkout Form conditional script injection (based on Page Path or Full URL Contains/Equals/Starts With/Ends With/Wildcard rules) across Standard WooCommerce Checkout (/checkout/ via Checkout Scripts), Offer Funnels (Tab 8), Product Page Direct Checkout, and Catalog Customizer.

= 1.5.4 =
* Added conditional scripts injection based on Page Path or Full URL (Contains, Does Not Contain, Equals, Does Not Equal, Starts With, Ends With, Wildcard) with AND/OR condition matching and multi-rule Header & Footer Conditional Script Rules across Header & Footer Scripts, Offer Funnels, Product Page Direct Checkout, and Catalog Customizer.

= 1.5.3 =
* Restored custom script injectors for Product Page Direct Checkout and Catalog & Category Page Customizer, including CodeMirror IDE editors, head/footer/checkout & archive/block/canvas injection, and admin settings persistence.

= 1.5.2 =
* Collapsible Product Field Rules: each product-specific Size/Color rule now collapses by default with the assigned Product Name(s) right in the rule header, plus a guided Step 1 prompt to search/assign target product(s) or IDs first.
* Collapsible Admin Sections Across All Panels: every settings card section across Offer Funnels, Product Checkout, Catalog, Pixel Setup, Header & Footer Scripts, and Protection now collapses by default with instant Expand/Collapse controls and automatic Select2/CodeMirror/Slider Preview refresh.
* Checkout Speed Optimization: eliminated WooCommerce jQuery blockUI fade/freeze overlays, added instant 0ms optimistic totals & card highlight previews on product swaps, upsell checkboxes, and delivery method clicks, added O(1) session cart skip on shipping changes, single-batch product priming, and incremental cart delta updates for upsells.

= 1.5.1 =
* Removed the per-product WooCommerce Edit Product FunnelCrafts Fields tab, panel hooks, and post meta hooks to avoid conflicts with default WooCommerce product editing features.
* Retained full Rule-Based Targeting inside FunnelCrafts -> Product Checkout Card 3 (assign Size, Color & Custom Selections via Product Search, quick Product IDs entry, or Product Categories).

= 1.5.0 =
* Product-Specific Additional Fields (Size, Color & Custom Selections): assign Size/Color rules by searching products, quick-pasting Product IDs, selecting Product Categories, or editing per-product directly under WooCommerce -> Edit Product -> FunnelCrafts Fields (no forced global fields).
* Desktop 1-Column / 2-Column Checkout Form View: choose 1 Column or 2 Columns on desktop in both Offer Funnels and Product/Catalog Direct Checkout; in 2 Columns mode, Upsell products automatically display in the Left Column under Billing Details while mobile always stays 1 column.
* Product Gallery & Slider Zoom In/Out: restored hover zoom + added a floating Zoom trigger button and interactive Zoom In / Zoom Out lightbox viewer (plus/minus buttons, mouse wheel, double-tap, pinch-to-zoom, pan & slide switching) across both SwiftSlide gallery sliders and WooCommerce standard/block/canvas galleries.
* Bug fix: removed duplicate variable product variation event bindings inside frontend.js click and AJAX handlers and ensured product-specific custom field rules never cross-cache across products.

= 1.4.1 =
* Fixed Slide Product Gallery Images settings layout & live preview sizing in Product Page Direct Checkout: constrained CSS Grid track widths with minmax(0, ...), bounded the Product preview stage width, isolated SwiftSlide viewport inline-size containment to prevent horizontal flex-track blowout, and fixed SVG ampersand encoding in sample preview slides.

= 1.4.0 =
* Added Slide Product Gallery Images (SwiftSlide Mobile View) in Product Page Direct Checkout: slides all product gallery images when enabled and the product contains gallery images, with global product media slider settings (1-2 images, gap, aspect ratio, speeds, controls, appearance, live preview, and variable product variation image sync).
* Added Slide Product Gallery Images (SwiftSlide Mobile View) in Catalog & Category Page Customizer: slides product gallery images across Shop, Category, Block, and classic WooCommerce product grids with full global media slider controls and live preview.
* Hardened SwiftSlide frontend arrow/dot click isolation, touch swipe click suppression, AJAX grid re-initialization, and theme CSS compatibility for WooCommerce product cards and single product galleries.

= 1.3.2 =
* Fixed PHP Warning on Frontend: Moved wc_ajax_act and is_wc_ajax initialization before the navigation exclusion check in funnelcrafts.php so undefined variable warnings never occur.
* Verified Plugin Integrity: Audited all core PHP modules and templates for variable initialization, callback bindings, and cross-file symbol safety while preserving all SwiftSlide mobile 1/2 settings, Thank You Blank Canvas mode (ON by default), fast checkout order processing, and updated metadata.

= 1.3.1 =
* Removed Product-Specific Script Injection: Removed all Product Checkout script/content injection controls and handlers, leaving Global Header & Footer Scripts / CSS and Per-Offer Funnel Scripts clean.
* Faster Checkout Order Placing Everywhere: Removed blocking/shutdown Meta CAPI and TikTok Events API waits and simultaneous AddPaymentInfo admin-ajax bursts on Place Order clicks, replaced per-order transient storms and unindexed order table scans with an O(1) rolling protection ledger (wcipc_prot_ledger), simplified Incomplete Orders cleanup to tight single-index queries, and memoized checkout field customization.
* Plugin Author Metadata Update: Corrected plugin author name to Kazi Bellal.

= 1.3.0 =
* Individual Product Content Under Product Checkout: Replaced global Product Checkout header/footer script injection with an Individual Product Before & After Checkout Content editor (post meta storage per product, AJAX switcher & live saver), and removed redundant Catalog header/footer script injection in favor of global Header & Footer Scripts / CSS.
* SwiftSlide Mobile 1 or 2 Images: Unlocked mobile slide count so users can select 1 or 2 images on mobile (with configurable mobile slide spacing when showing 2 images) across Sliders Studio, live preview, frontend JS, CSS SSR fallback, directory cards, and WP table view.
* Thank You Page Blank Canvas Mode (ON by Default): Added Independent Blank Canvas Mode toggle for both Offer Funnel and Product/Catalog Thank You pages (enabled by default) across Classic & Block/FSE themes.
* Faster Order Placing Performance: Eliminated blocking external Meta CAPI / TikTok Events API HTTP waits during ?wc-ajax=checkout (deferred to post-response FPM/LiteSpeed shutdown flush, Thank You page, and WP-Cron fallback), replaced unindexed RIGHT(REPLACE(...)) full-table SQL scans with indexed IN (...) lookups in Protection & Incomplete Orders, skipped duplicate pre-checkout calculate_totals() calls, and added an early-return in country locale customization.
* Plugin Metadata & Maintenance: Updated Plugin URI to https://funnelcrafts.netlify.app/, Author to Kazi Bella, Author URI to WhatsApp support link, and synced uninstall cleanup.

= 1.2.0 =
* Individual Slider Export & Import: Export any specific slider as a portable `funnelcrafts-slider-v1` `.json` file directly from the Sliders Studio Directory card, the Live Visual Slider Editor header, or the WP Table row actions.
* Chunked AJAX Slider Import Modal: Drag-and-drop any slider `.json` export on another FunnelCrafts store with instant pre-import preview (slide count + Desktop/Mobile ratio & column specs), optional custom name override, publish/draft toggle, and timeout-proof batched Media Library image sideloading.

= 1.1.0 =
* Unified Licensing: Sliders Studio (admin dashboard, CPT editor, duplication, shortcodes, and Elementor widget) is now fully governed under the main FunnelCrafts Pro Ed25519 license.
* Automatic Funnel-Bundled Slider Export & Import: Exporting any Offer Funnel now automatically detects every FunnelCrafts/SwiftSlide slider used in its Landing Page, Thank You Page, Elementor widgets, shortcodes, or custom checkout code and exports all slider settings, slide metadata, and full-quality images.
* Zero-Manual-Step Import: Importing a FunnelCrafts JSON automatically sideloads all slider images into the destination Media Library in chunked batches, recreates each slider with exact settings, and remaps every Elementor widget `slider_id` and shortcode `[funnelcrafts_slider]` / `[swiftslide]` ID.

= 1.0.0 =
* Initial unified FunnelCrafts release combining the full WooCommerce Instant Checkout Funnel Engine and the SwiftSlide Responsive Slider Studio.
* Added unified Royal Indigo & Slate admin UI/UX, integrated Sliders Studio Directory with KPI bar and instant search, Quick Sliders copy widget inside the Offer Editor, branded shortcode aliases, and native Elementor FunnelCrafts Slider widget.
* Preserved 100% backward compatibility with all existing offers, sliders, database options, shortcodes, Elementor widgets, and Ed25519 license seals.
