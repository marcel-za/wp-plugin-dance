# WP-CLI Plugin Dance (Standalone MU-Plugin)

A standalone, self-hosted adaptation of Automattic's `wp wpcomsh plugin-dance` command. It isolates WordPress fatal errors and two-way plugin conflicts by temporarily toggling active plugins one by one and verifying site health via isolated PHP CLI boot checks (`wp eval`) and/or cache-busted HTTP loopback requests.

---

## 1. Installation

Copy [`plugin-dance.php`](plugin-dance.php) into your site as a Must-Use plugin at:
`wp-content/mu-plugins/plugin-dance.php` *(create the `mu-plugins` directory if it does not exist)*.

---

## 2. Usage Commands

There's no need to pass `--skip-plugins`: the command skips regular plugins in its own process automatically.

* **Standard Isolation (CLI boot + HTTP loopback check; stops on first culprit and leaves it disabled):**
  ```bash
  wp plugin-dance
  ```

* **Pure PHP CLI Boot Check (fastest; bypasses HTTP/CDN/firewall issues):**
  ```bash
  wp plugin-dance --method=cli
  ```

* **Conflict Detection Mode (tests every plugin, lists all matches that resolve the error, and restores original state):**
  ```bash
  wp plugin-dance --find-all
  ```

* **Target a Specific Broken URL:**
  ```bash
  wp plugin-dance --url-to-check="https://example.com"
  ```

* **Skip Essential Plugins or Preview Queue:**
  ```bash
  wp plugin-dance --exclude=woocommerce,elementor
  wp plugin-dance --dry-run
  ```

---

## 3. How It Works & Edge-Case Handling

1. **Parent Process Safety:** Because the command lives in `mu-plugins/`, it loads before regular plugins and stops them loading in the main runner process, so a broken plugin cannot crash it. The child processes used for CLI boot checks still load them.
2. **Limits:** Only regular plugins are skipped. A fatal error in the theme (try `--skip-themes`), another MU-plugin or, on multisite, a network-activated plugin can still crash the command.
