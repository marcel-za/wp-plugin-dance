# WP-CLI Plugin Dance (Standalone MU-Plugin)

A standalone, self-hosted adaptation of Automattic's `wp wpcomsh plugin-dance` command. It isolates WordPress fatal errors and two-way plugin conflicts by temporarily toggling active plugins one by one and verifying site health via isolated PHP CLI boot checks (`wp eval`) and/or cache-busted HTTP loopback requests.

---

## 1. Installation

Copy [`plugin-dance.php`](plugin-dance.php) into your site as a Must-Use plugin at:
`wp-content/mu-plugins/plugin-dance.php` *(create the `mu-plugins` directory if it does not exist)*.

---

## 2. Usage Commands

Always pass `--skip-plugins` when launching `wp plugin-dance` so the parent WP-CLI process does not crash while loading broken plugins:

* **Standard Isolation (CLI boot + HTTP loopback check; stops on first culprit and leaves it disabled):**
  ```bash
  wp plugin-dance --skip-plugins
  ```

* **Pure PHP CLI Boot Check (fastest; bypasses HTTP/CDN/firewall issues):**
  ```bash
  wp plugin-dance --skip-plugins --method=cli
  ```

* **Conflict Detection Mode (tests every plugin, lists all matches that resolve the error, and restores original state):**
  ```bash
  wp plugin-dance --skip-plugins --find-all
  ```

* **Target a Specific Broken URL:**
  ```bash
  wp plugin-dance --skip-plugins --url-to-check="https://example.com"
  ```

* **Skip Essential Plugins or Preview Queue:**
  ```bash
  wp plugin-dance --skip-plugins --exclude=woocommerce,elementor
  wp plugin-dance --skip-plugins --dry-run
  ```

---

## 3. How It Works & Edge-Case Handling

1. **Parent Process Safety (`--skip-plugins`):** Because the command lives in `mu-plugins/`, WP-CLI registers it even when `--skip-plugins` prevents broken regular plugins from loading in the main runner process.
