# FunnelCrafts Changelog

## 1.5.7
- Fixed Conditional Page Path / URL Rules — Checkout Form body visibility and + Add Conditional Script Rule / + Add Condition responsiveness, and compressed the top menubar into 7 inline tabs by grouping Direct Checkout (Product Page Checkout + Catalog Customizer) and Scripts (Checkout Form Rules + Header & Footer Scripts).

## 1.5.6
- Streamlined Checkout Scripts panel to keep only Conditional Page Path / URL Rules — Checkout Form, fixed conditional checkout scripts to render on all matched checkout forms (including Single Product Direct Checkout, Catalog Direct Checkout, Offer Funnels, Classic & Block Checkout) with UTF-8/percent-encoded path preservation, and fixed the top navigation bar so all 9 menu items remain visible without clipping.

## 1.5.5
- Removed URL conditional rules from Header & Footer Scripts (restored to v1.5.3 behavior) and added Before & After Checkout Form conditional script injection (based on Page Path or Full URL Contains/Equals/Starts With/Ends With/Wildcard rules) across Standard WooCommerce Checkout (/checkout/ via Checkout Scripts), Offer Funnels (Tab 8), Product Page Direct Checkout, and Catalog Customizer.

## 1.5.4
- Added conditional scripts injection based on Page Path or Full URL (Contains, Does Not Contain, Equals, Does Not Equal, Starts With, Ends With, Wildcard) with AND/OR condition matching and multi-rule Header & Footer Conditional Script Rules across Header & Footer Scripts, Offer Funnels, Product Page Direct Checkout, and Catalog Customizer.

## 1.5.3
- Restored custom script injectors for Product Page Direct Checkout and Catalog & Category Page Customizer, including CodeMirror IDE editors, head/footer/checkout & archive/block/canvas injection, and admin settings persistence.

## 1.5.2
- Collapsible Product Field Rules: each product-specific Size/Color rule now collapses by default with the assigned Product Name(s) right in the rule header, plus a guided Step 1 prompt to search/assign target product(s) or IDs first.
- Collapsible Admin Sections Across All Panels: every settings card section across Offer Funnels, Product Checkout, Catalog, Pixel Setup, Header & Footer Scripts, and Protection now collapses by default with instant Expand/Collapse controls and automatic Select2/CodeMirror/Slider Preview refresh.
- Checkout Speed Optimization: eliminated WooCommerce jQuery blockUI fade/freeze overlays, added instant 0ms optimistic totals & card highlight previews on product swaps, upsell checkboxes, and delivery method clicks, added O(1) session cart skip on shipping changes, single-batch product priming, and incremental cart delta updates for upsells.

## 1.5.1
- Removed the per-product WooCommerce Edit Product FunnelCrafts Fields tab, panel hooks, and post meta hooks to avoid conflicts with default WooCommerce product editing features.
- Retained full Rule-Based Targeting inside FunnelCrafts -> Product Checkout Card 3 (assign Size, Color & Custom Selections via Product Search, quick Product IDs entry, or Product Categories).

## 1.5.0
- Product-Specific Additional Fields (Size, Color & Custom Selections): assign Size/Color rules by searching products, quick-pasting Product IDs, selecting Product Categories, or editing per-product directly under WooCommerce -> Edit Product -> FunnelCrafts Fields (no forced global fields).
- Desktop 1-Column / 2-Column Checkout Form View: choose 1 Column or 2 Columns on desktop in both Offer Funnels and Product/Catalog Direct Checkout; in 2 Columns mode, Upsell products automatically display in the Left Column under Billing Details while mobile always stays 1 column.
- Product Gallery & Slider Zoom In/Out: restored hover zoom + added a floating Zoom trigger button and interactive Zoom In / Zoom Out lightbox viewer (plus/minus buttons, mouse wheel, double-tap, pinch-to-zoom, pan & slide switching) across both SwiftSlide gallery sliders and WooCommerce standard/block/canvas galleries.
- Bug fix: removed duplicate variable product variation event bindings inside frontend.js click and AJAX handlers and ensured product-specific custom field rules never cross-cache across products.

## 1.4.1
- Fixed Slide Product Gallery Images settings layout & live preview sizing in Product Page Direct Checkout: constrained CSS Grid track widths with minmax(0, ...), bounded the Product preview stage width, isolated SwiftSlide viewport inline-size containment to prevent horizontal flex-track blowout, and fixed SVG ampersand encoding in sample preview slides.

## 1.4.0
- Added Slide Product Gallery Images (SwiftSlide Mobile View) in Product Page Direct Checkout: slides all product gallery images when enabled and the product contains gallery images, with global product media slider settings (1-2 images, gap, aspect ratio, speeds, controls, appearance, live preview, and variable product variation image sync).
- Added Slide Product Gallery Images (SwiftSlide Mobile View) in Catalog & Category Page Customizer: slides product gallery images across Shop, Category, Block, and classic WooCommerce product grids with full global media slider controls and live preview.
- Hardened SwiftSlide frontend arrow/dot click isolation, touch swipe click suppression, AJAX grid re-initialization, and theme CSS compatibility for WooCommerce product cards and single product galleries.

## 1.3.2
- Fixed PHP Warning on Frontend: Moved wc_ajax_act and is_wc_ajax initialization before the navigation exclusion check in funnelcrafts.php so undefined variable warnings never occur.
- Verified Plugin Integrity: Audited all core PHP modules and templates for variable initialization, callback bindings, and cross-file symbol safety while preserving all SwiftSlide mobile 1/2 settings, Thank You Blank Canvas mode (ON by default), fast checkout order processing, and updated metadata.

## 1.3.1
- Removed Product-Specific Script Injection: Removed all Product Checkout script/content injection controls and handlers, leaving Global Header & Footer Scripts / CSS and Per-Offer Funnel Scripts clean.
- Faster Checkout Order Placing Everywhere: Removed blocking/shutdown Meta CAPI and TikTok Events API waits and simultaneous AddPaymentInfo admin-ajax bursts on Place Order clicks, replaced per-order transient storms and unindexed order table scans with an O(1) rolling protection ledger (wcipc_prot_ledger), simplified Incomplete Orders cleanup to tight single-index queries, and memoized checkout field customization.
- Plugin Author Metadata Update: Corrected plugin author name to Kazi Bellal.

## 1.3.0
- Individual Product Content Under Product Checkout: Replaced global Product Checkout header/footer script injection with an Individual Product Before & After Checkout Content editor (post meta storage per product, AJAX switcher & live saver), and removed redundant Catalog header/footer script injection in favor of global Header & Footer Scripts / CSS.
- SwiftSlide Mobile 1 or 2 Images: Unlocked mobile slide count so users can select 1 or 2 images on mobile (with configurable mobile slide spacing when showing 2 images) across Sliders Studio, live preview, frontend JS, CSS SSR fallback, directory cards, and WP table view.
- Thank You Page Blank Canvas Mode (ON by Default): Added Independent Blank Canvas Mode toggle for both Offer Funnel and Product/Catalog Thank You pages (enabled by default) across Classic & Block/FSE themes.
- Faster Order Placing Performance: Eliminated blocking external Meta CAPI / TikTok Events API HTTP waits during ?wc-ajax=checkout (deferred to post-response FPM/LiteSpeed shutdown flush, Thank You page, and WP-Cron fallback), replaced unindexed RIGHT(REPLACE(...)) full-table SQL scans with indexed IN (...) lookups in Protection & Incomplete Orders, skipped duplicate pre-checkout calculate_totals() calls, and added an early-return in country locale customization.
- Plugin Metadata & Maintenance: Updated Plugin URI to https://funnelcrafts.netlify.app/, Author to Kazi Bella, Author URI to WhatsApp support link, and synced uninstall cleanup.

## 1.2.0
- **Individual Slider JSON Export:** Export any specific slider (including title, Desktop & Mobile settings, slide order, captions, click URLs, and full-quality original image references) from the Sliders Studio Directory card, Live Slider Editor top bar, or WordPress Table row actions.
- **Individual Slider Chunked AJAX Import:** Added a drag-and-drop **Import Slider** modal inside Sliders Studio with live pre-import JSON inspection, optional custom slider title, image sideloading toggle, publish/draft toggle, 3-step live progress bar, and synchronous non-JS fallback.
- **Cross-Store Portability:** Sliders exported from one FunnelCrafts store import cleanly into any other FunnelCrafts store with full local Media Library attachment creation and exact settings preservation.

## 1.1.0
- **Unified Licensing for Sliders Studio:** Sliders Studio (admin directory, visual studio editor, slider saving/duplication, frontend shortcodes, and Elementor widget) is now secured under the main FunnelCrafts Pro Ed25519 license with dedicated cryptographic seals (`wcipc_sld_adm_guard` and `wcipc_sld_guard`).
- **Automatic Funnel-Associated Slider Export:** Exporting any Offer Funnel automatically scans its Landing Page, Thank You Page, Elementor tree, shortcodes, and Before/After custom code to bundle every referenced slider along with its Desktop/Mobile settings and full-quality image files.
- **Automatic Funnel-Associated Slider Import & ID Remapping:** Importing a FunnelCrafts JSON automatically sideloads slider images in chunked AJAX batches, recreates every associated slider post with intact settings and local Media Library attachments, and remaps every `funnelcrafts_slider_widget` `slider_id` and `[funnelcrafts_slider id="X"]` / `[swiftslide id="X"]` shortcode automatically.
- **Import Preview & Banner Enhancements:** Added pre-import slider & slide count preview pills and post-import slider sync confirmation counts.

## 1.0.0
- **Unified Architecture:** Merged the WooCommerce Instant Checkout Funnel Engine and the SwiftSlide Responsive Slider Studio into a single high-performance plugin (`funnelcrafts`).
- **Unified UI/UX:** Upgraded the WordPress admin interface with a cohesive Royal Indigo & Slate design system, glassmorphic sticky navigation bars, custom FunnelCrafts vector brand icons, and harmonized controls across both modules.
- **Integrated Sliders Studio Directory:** Manage all sliders directly inside **FunnelCrafts → Sliders Studio** with live KPIs, search filtering, thumbnail filmstrips, desktop/mobile configuration chips, one-click shortcode copy, and seamless sidebar navigation.
- **Offer Editor Quick Sliders:** Copy any slider shortcode directly from the Offer Funnel Editor sidebar without switching screens.
- **Native Elementor Category & Slider Widget:** Added the **FunnelCrafts** Elementor category and a new **FunnelCrafts Slider** widget alongside **FunnelCrafts Offer Checkout** and **FunnelCrafts Thank You**.
- **100% Zero-Breakage Compatibility:** Preserved all existing database options, `swiftslide_slider` CPT & post meta, WooCommerce HPOS compatibility, Ed25519 cross-module license seals, legacy shortcodes (`[custom_product_checkout]`, `[wcipc_thankyou]`, `[swiftslide]`), and legacy funnel JSON import schemas.
