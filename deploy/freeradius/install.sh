#!/usr/bin/env bash
# Install the MACHO bridge into a FreeRADIUS 3.2 configuration directory.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
target="${FREERADIUS_DIR:-/etc/freeradius/3.0}"
listen_ip="${MACHO_RADIUS_LISTEN_IP:-10.200.0.1}"
auth_port="${MACHO_RADIUS_AUTH_PORT:-1812}"
acct_port="${MACHO_RADIUS_ACCT_PORT:-1813}"
tunnel_range="${MACHO_TUNNEL_RANGE:-10.200.0.0/16}"
app_url="${MACHO_APP_URL:-http://127.0.0.1:8000}"
secret="${RADIUS_BRIDGE_SECRET:-}"

fail() { echo "$*" >&2; exit 1; }

[[ -f "$target/radiusd.conf" ]] || fail "No radiusd.conf in $target."
[[ "$secret" =~ ^[A-Za-z0-9_-]{32,128}$ ]] || fail "Set RADIUS_BRIDGE_SECRET to 32-128 letters, digits, '-' or '_'."
[[ "$listen_ip" =~ ^[0-9.]+$ ]] || fail "MACHO_RADIUS_LISTEN_IP must be an IPv4 address."
[[ "$tunnel_range" =~ ^[0-9.]+/[0-9]+$ ]] || fail "MACHO_TUNNEL_RANGE must be an IPv4 CIDR range."
[[ "$auth_port" =~ ^[0-9]+$ && "$acct_port" =~ ^[0-9]+$ ]] || fail "Ports must be numbers."
[[ "$app_url" =~ ^https?://[A-Za-z0-9.:/_-]+$ ]] || fail "MACHO_APP_URL must be an http or https URL."
app_url="${app_url%/}"

group="$(stat -c %G "$target/radiusd.conf")"

install -m 0640 -g "$group" "$here/mods-available/macho_rest" "$target/mods-available/macho_rest"
install -m 0640 -g "$group" "$here/sites-available/macho" "$target/sites-available/macho"

sed -e "s|^\(\s*listen_ip = \).*|\1$listen_ip|" \
    -e "s|^\(\s*auth_port = \).*|\1$auth_port|" \
    -e "s|^\(\s*acct_port = \).*|\1$acct_port|" \
    -e "s|^\(\s*tunnel_range = \).*|\1$tunnel_range|" \
    -e "s|^\(\s*app_url = \).*|\1$app_url|" \
    -e "s|^\(\s*bridge_secret = \).*|\1\"$secret\"|" \
    "$here/macho-settings.conf" > "$target/macho-settings.conf"
chgrp "$group" "$target/macho-settings.conf"
chmod 0640 "$target/macho-settings.conf"

if ! grep -q 'macho-settings.conf' "$target/radiusd.conf"; then
    sed -i 's|^\$INCLUDE proxy.conf$|$INCLUDE macho-settings.conf\n$INCLUDE proxy.conf|' "$target/radiusd.conf"
    grep -q 'macho-settings.conf' "$target/radiusd.conf" || fail "Add '\$INCLUDE macho-settings.conf' near the top of radiusd.conf."
fi

rm -f "$target/sites-enabled/default" "$target/sites-enabled/inner-tunnel" "$target/mods-enabled/eap"
ln -sf ../mods-available/macho_rest "$target/mods-enabled/macho_rest"
ln -sf ../sites-available/macho "$target/sites-enabled/macho"

echo "Installed the MACHO FreeRADIUS bridge in $target."
