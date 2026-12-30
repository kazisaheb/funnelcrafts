# FunnelCrafts Changelog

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
