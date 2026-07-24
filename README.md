# Drupal Migration Cleanup

A WordPress admin tool for safely removing artifacts left behind after a Drupal-to-WordPress migration (via the `fgd2wpp` importer). It audits what's present, then walks through a per-artifact cleanup procedure so a site can be brought to a clean data model before further rebuild work.

- **Version:** 1.2.0
- **Author:** KC Web Programmers

## Features

- **Pre-flight audit** — counts posts per artifact custom post type, child attachments, nav menu items, and hardcoded content links referencing them, with drill-down to specific posts.
- **Per-CPT cleanup** — step-by-step buttons that re-parent attachments, then remove term relationships, postmeta, and posts for each artifact post type, in a dependency-safe order.
- **Cross-cutting meta cleanup** — removes leftover importer post meta keys (e.g. old node/media ID references).
- **Importer options cleanup** — removes leftover `fgd2wp*` rows from `wp_options`.
- **Redirect migration** — migrates legacy redirect sources (FG redirects, Rank Math redirects, TDRD redirects) into the Redirection plugin, with sampling/preview before each migration and safe pruning of zero-hit rows.
- **ACF field group audit** — scans ACF field groups for references to deleted CPT slugs, distinguishing fully vs. partially orphaned groups.
- **Post-cleanup checklist** — a final audit view confirming all automated steps are complete.
- **Per-site CPT exclusions** — a configurable "Keep" list (stored in `wp_options`) so post types that are still actively used on a given site are excluded from every audit, cleanup step, and checklist.
- **Auto-detection** — designed to run across multiple sites migrated from the same Drupal source; it detects which artifacts/tables are actually present rather than assuming a fixed set.

## Requirements

- WordPress, with `manage_options` capability required to access the tool (**Tools → Drupal Cleanup**).
- Assumes a prior migration via the `fgd2wpp` Drupal importer (the importer itself does not need to still be installed).
- Redirect migration steps expect the [Redirection](https://wordpress.org/plugins/redirection/) plugin to be active as the destination for migrated redirects.
- Some steps expect legacy tables/plugins that may or may not be present depending on the site (FG redirects, Rank Math redirects, TDRD) — these are auto-detected and skipped if absent.

## Usage

1. Go to **Tools → Drupal Cleanup**.
2. Configure the **CPT Exclusions** ("Keep") list at the top for anything on this site that should never be touched.
3. Run **Pre-flight** to see what artifacts are present and their volume/risk.
4. Work through the cleanup steps in order (per-CPT cleanup, meta cleanup, options cleanup, redirect migration steps).
5. Run the **ACF Field Group Audit** to catch any field groups still referencing removed post types.
6. Use the **post-cleanup audit** checklist to confirm everything automated is complete before manual follow-up (e.g. resolving orphaned ACF field groups in wp-admin).

## Version History

- **1.2.0** — current version (no prior changelog recorded).
