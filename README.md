# FunnelCrafts

All-in-one WooCommerce conversion funnel & visual slider studio with built-in WordPress Dashboard auto-updates via GitHub Releases.

## Download & Install

1. Download the latest `funnelcrafts.zip` from [Releases](https://github.com/kazisaheb/funnelcrafts/releases/latest/download/funnelcrafts.zip).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload `funnelcrafts.zip`, and click **Activate**.
3. Future updates appear automatically in **WordPress Dashboard → Plugins → Update Now** and **Dashboard → Updates**.

---

## How to Release a New Version (No Coding Needed)

You can publish an update in whichever way feels easiest:

### Option A — 1-Click on Windows
1. Double-click **`Release-FunnelCrafts.bat`** in your local `FunnelCrafts` folder.
2. Pick **Bug Fix**, **New Feature**, or type a version number (like `1.2.1`).
3. Type a short note about what changed and click **Publish Update to GitHub**.

The script automatically updates all version numbers, builds a clean `funnelcrafts.zip`, uploads your code, and publishes the GitHub Release.

### Option B — Right from the GitHub Website
1. Open the **[Actions](../../actions)** tab in this repository.
2. Click **Publish New Version** on the left, then click **Run workflow**.
3. Enter the new version number (e.g., `1.2.1`) and what changed, then click the green **Run workflow** button.

GitHub automatically bumps the version files, builds `funnelcrafts.zip`, and publishes the release so every WordPress site sees the update.
