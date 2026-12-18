#!/usr/bin/env bash
set -euo pipefail
# Exercise the WordPress activation hook with dependencies loaded. Check the
# result in a fresh process so an early exit cannot silently pass setup.
export FIXTURE_PLUGIN="$2"
cli=(php "$RUNNER_TEMP/wp-cli.phar" --path="$1")
"${cli[@]}" eval '
  require_once ABSPATH."wp-admin/includes/plugin.php";
  $result = activate_plugin(getenv("FIXTURE_PLUGIN"));
  if (is_wp_error($result)) WP_CLI::error($result->get_error_message());
'
"${cli[@]}" eval '
  require_once ABSPATH."wp-admin/includes/plugin.php";
  if (!is_plugin_active(getenv("FIXTURE_PLUGIN"))) WP_CLI::error("Inactive fixture plugin: ".getenv("FIXTURE_PLUGIN"));
  echo "Active: ".getenv("FIXTURE_PLUGIN").PHP_EOL;
' | grep -Fx "Active: $2"
