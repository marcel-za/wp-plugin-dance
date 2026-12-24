# WP-CLI Plugin Dance (Standalone MU-Plugin)

A standalone, self-hosted adaptation of Automattic's `wp wpcomsh plugin-dance` command. It isolates WordPress fatal errors and two-way plugin conflicts by temporarily toggling active plugins one by one and verifying site health via isolated PHP CLI boot checks (`wp eval`) and/or cache-busted HTTP loopback requests.

---

## 1. Installation

Copy [`plugin-dance.php`](plugin-dance.php) into your site as a Must-Use plugin at:
`wp-content/mu-plugins/plugin-dance.php` *(create the `mu-plugins` directory if it does not exist)*.

---

## 2. Usage Commands

There's no need to pass `--skip-plugins`: the command skips regular plugins in its own process automatically.

* **Standard isolation (CLI boot + HTTP check; leaves the broken plugins deactivated):**
  ```bash
  wp plugin-dance
  ```

* **CLI boot check only (bypasses HTTP, CDN and firewall issues):**
  ```bash
  wp plugin-dance --method=cli
  ```

* **Conflict diagnosis (lists every plugin whose removal alone fixes the error, then restores the original state):**
  ```bash
  wp plugin-dance --find-all
  ```

* **Check a specific URL for specific content:**
  ```bash
  wp plugin-dance --url-to-check="https://example.com/shop/" --expect="Add to cart"
  ```

* **Keep essential plugins active, or preview the test order:**
  ```bash
  wp plugin-dance --exclude=woocommerce,elementor
  wp plugin-dance --dry-run
  ```

* **Recover after a run that was killed:**
  ```bash
  wp plugin-dance --restore
  ```

---

## 3. How It Works & Edge-Case Handling

1. **Parent process safety:** As an MU-plugin, it loads before regular plugins and stops them loading in its own process, so a broken plugin cannot crash it. The child processes used for CLI boot checks still load them.
2. **Suspect first:** The CLI boot check captures the real PHP error. If it names an active plugin, that plugin is tested first.
3. **Several broken plugins:** Otherwise all plugins are deactivated to confirm that a plugin is at fault, then reactivated one at a time. Any that break the site are left off.
4. **Dependencies:** `Requires Plugins` headers (plus WooCommerce and Elementor compatibility headers) keep add-ons with the plugin they need. Undeclared dependencies cannot be detected.
5. **Interrupts:** The original plugin list is saved first and restored on errors, Ctrl-C, `SIGTERM` and a lost SSH session (signals need the `pcntl` extension). After `kill -9` or a server crash, run `--restore`.
6. **Health checks:** A 5xx, the WordPress critical error screen, an empty page or missing `--expect` text count as broken. A 401 or 403 stops the run before anything changes.

**Limits:** Plugins are toggled on the live site, so use a staging copy where you can. Theme, MU-plugin and network-activated plugin errors are not isolated.
