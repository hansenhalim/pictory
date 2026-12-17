#!/usr/bin/env bash
#
# Installs the Pictory print agent (agent/ in the pictory repo) on a fresh Debian kiosk:
#
#   curl -fsSL https://pictory.id/agent.sh | sudo bash
#
# Fresh Debian ships wget rather than curl, so as root this works too:
#
#   wget -qO- https://pictory.id/agent.sh | bash
#
# It installs CUPS with Gutenprint, adds the USB DNP DS-RX1 as the CUPS printer "DS-RX1",
# installs the latest agent build from the rolling `agent-latest` GitHub release as a systemd
# service listening on 0.0.0.0:8001, lets that service power off and restart the machine
# through polkit, and pre-grants https://pictory.id Local Network Access in Chrome and Chromium.
#
# It also turns an MT7921AU USB Wi-Fi adapter into a Wi-Fi 6 access point (5 GHz, 80 MHz) that
# shares the kiosk's internet connection, and makes NetworkManager prefer a phone's USB
# tethering over wired Ethernet for internet. The adapter is renamed to wlap0 and the access
# point starts by itself whenever it is plugged in. Settings come from the environment:
#
#   curl -fsSL https://pictory.id/agent.sh | sudo AP_PASSPHRASE=secret123 bash
#
#   AP_PASSPHRASE  8-63 characters; required on the first run, then kept from the last run
#   AP_SSID        network name (default: kept from the last run, else Pictory)
#   AP_COUNTRY     regulatory country code (default: ID)
#   AP_CHANNEL     36 40 44 48 149 153 157 161 (default: 36)
#   AP_ENABLE      set to 0 to skip the access point and tethering setup
#
# It gives the kiosk a fixed address, 10.254.254.1, on a dummy interface (cf0) that comes up at
# every boot. Cloudflare Tunnel routes and SSH targets can point at it, since the address USB
# tethering hands out changes each time the phone is plugged in:
#
#   STABLE_IP      the fixed address (default: 10.254.254.1); set to 0 to skip it
#
# Re-run it at any time to upgrade the agent, to add the printer after plugging it in, or to
# change the access point settings.

set -euo pipefail

RELEASE_URL="https://github.com/hansenhalim/pictory/releases/download/agent-latest"
PRINTER="DS-RX1"
KIOSK_ORIGIN="https://pictory.id"
AGENT_URL="http://127.0.0.1:8001"

AP_ENABLE="${AP_ENABLE:-1}"
AP_SSID="${AP_SSID:-}"
AP_PASSPHRASE="${AP_PASSPHRASE:-}"
AP_COUNTRY="${AP_COUNTRY:-ID}"
AP_CHANNEL="${AP_CHANNEL:-36}"
AP_IFACE="wlap0"
AP_ADDRESS="192.168.50.1/24"
AP_CONF="/etc/hostapd/pictory-ap.conf"
TETHER_DRIVERS="rndis_host cdc_ncm ipheth"
STABLE_IP="${STABLE_IP:-10.254.254.1}"
STABLE_IFACE="cf0"

say() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mwarning:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }

check_system() {
  [ "$(id -u)" -eq 0 ] || die "run as root: curl -fsSL https://pictory.id/agent.sh | sudo bash"
  command -v apt-get >/dev/null || die "this installer supports Debian and its derivatives only"
  command -v systemctl >/dev/null || die "systemd is required"

  case "$(dpkg --print-architecture)" in
    amd64) ARCH=amd64 ;;
    arm64) ARCH=arm64 ;;
    *) die "unsupported architecture $(dpkg --print-architecture); builds exist for amd64 and arm64" ;;
  esac
}

install_packages() {
  say "Installing CUPS, Gutenprint and polkit"
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -qq
  apt-get install -y -qq --no-install-recommends \
    ca-certificates curl cups cups-client printer-driver-gutenprint polkitd >/dev/null
  systemctl enable --now cups >/dev/null
}

# Lets the agent's /poweroff and /reboot run `systemctl poweroff` and `systemctl reboot`, and
# nothing else. polkit matches the user by name, and a DynamicUser's name only resolves with
# libnss-systemd, so this creates a static pictory-agent user, which systemd then runs the
# service as instead of a dynamic one. The -multiple-sessions actions are needed because the
# kiosk's own desktop session is logged in, and -ignore-inhibit because the desktop may hold
# a shutdown inhibitor.
allow_power() {
  say "Letting the agent power off and restart this machine"
  if ! grep -q '^pictory-agent:' /etc/passwd; then
    useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin pictory-agent
  fi

  mkdir -p /etc/polkit-1/rules.d
  cat >/etc/polkit-1/rules.d/50-pictory-agent.rules <<'RULES'
// Installed by https://pictory.id/agent.sh: lets the Pictory print agent power off or restart
// the kiosk from its Settings screen.
polkit.addRule(function (action, subject) {
  if (
    subject.user === "pictory-agent" &&
    /^org\.freedesktop\.login1\.(power-off|reboot)(-multiple-sessions|-ignore-inhibit)?$/.test(action.id)
  ) {
    return polkit.Result.YES;
  }
});
RULES
}

install_agent() {
  say "Downloading pictory-agent ($ARCH)"
  TMP_DIR="$(mktemp -d)"
  trap 'rm -rf "$TMP_DIR"' EXIT
  local tmp="$TMP_DIR"

  local file
  for file in "pictory-agent-linux-$ARCH" pictory-agent.service sha256sums.txt; do
    curl -fsSL --retry 3 -o "$tmp/$file" "$RELEASE_URL/$file" || die "could not download $file from $RELEASE_URL"
  done

  (cd "$tmp" && grep -E " (pictory-agent-linux-$ARCH|pictory-agent\.service)\$" sha256sums.txt | sha256sum -c --quiet -) \
    || die "checksum mismatch in the downloaded agent"

  say "Installing the pictory-agent service"
  install -m 755 "$tmp/pictory-agent-linux-$ARCH" /usr/local/bin/pictory-agent
  install -m 644 "$tmp/pictory-agent.service" /etc/systemd/system/pictory-agent.service
  systemctl daemon-reload
  systemctl enable pictory-agent >/dev/null 2>&1
  systemctl restart pictory-agent
}

# Prefers Gutenprint's own USB backend over CUPS' generic one: it reports the prints left in
# the printer's marker message, which the agent's /health passes on to the kiosk.
setup_printer() {
  if lpstat -p "$PRINTER" >/dev/null 2>&1; then
    say "CUPS printer $PRINTER already exists"
    return
  fi

  say "Looking for a USB $PRINTER"
  local devices uri model
  devices="$(timeout 60 lpinfo -v 2>/dev/null || true)"
  uri="$(awk '{print $2}' <<<"$devices" | grep -iE '^gutenprint[0-9.]*\+usb://dnp-dsrx1' | head -n1 || true)"
  if [ -z "$uri" ]; then
    uri="$(awk '{print $2}' <<<"$devices" | grep -iE '^usb://.*ds-?rx1' | head -n1 || true)"
  fi

  if [ -z "$uri" ]; then
    warn "no $PRINTER found on USB. Plug it in, switch it on, and run this installer again."
    return
  fi

  model="$(lpinfo -m 2>/dev/null | grep -iE '://dnp-dsrx1/expert ' | head -n1 | awk '{print $1}' || true)"
  [ -n "$model" ] || model="$(lpinfo -m 2>/dev/null | grep -iE 'dnp-dsrx1' | head -n1 | awk '{print $1}' || true)"
  [ -n "$model" ] || die "Gutenprint has no DS-RX1 driver; is printer-driver-gutenprint installed?"

  say "Adding $PRINTER at $uri"
  lpadmin -p "$PRINTER" -E -v "$uri" -m "$model" -o printer-error-policy=retry-job
  lpadmin -d "$PRINTER"
  cupsenable "$PRINTER"
  cupsaccept "$PRINTER"
}

# Prints the value of key= in a hostapd-style file, or nothing.
conf_value() {
  [ -r "$2" ] || return 0
  awk -v k="$1" 'index($0, k "=") == 1 { v = substr($0, length(k) + 2) } END { print v }' "$2"
}

# True when an MT7921AU (USB ID 0e8d:7961) is plugged in, even if its firmware is missing.
mt7921_usb_present() {
  local d
  for d in /sys/bus/usb/devices/*; do
    [ -r "$d/idVendor" ] && [ -r "$d/idProduct" ] || continue
    if [ "$(cat "$d/idVendor")" = 0e8d ] && [ "$(cat "$d/idProduct")" = 7961 ]; then
      return 0
    fi
  done
  return 1
}

net_driver() {
  basename "$(readlink -f "/sys/class/net/$1/device/driver" 2>/dev/null)" 2>/dev/null || true
}

install_ap_packages() {
  say "Installing hostapd, the Wi-Fi regulatory database and MT7921 firmware"
  local pkgs=(hostapd iw wireless-regdb)

  # Debian 13 ships systemd-networkd as its own package; Debian 12 has it inside systemd.
  if apt-cache show systemd-networkd >/dev/null 2>&1; then
    pkgs+=(systemd-networkd)
  fi

  if ! compgen -G '/lib/firmware/mediatek/WIFI_RAM_CODE_MT7961_1.bin*' >/dev/null; then
    if apt-cache show firmware-mediatek >/dev/null 2>&1; then
      pkgs+=(firmware-mediatek)
    elif apt-cache show firmware-misc-nonfree >/dev/null 2>&1; then
      pkgs+=(firmware-misc-nonfree)
    else
      warn "MT7921 firmware is missing and APT offers no package for it. Enable the" \
        "non-free-firmware component in /etc/apt/sources.list.d/ and run this installer again."
    fi
  fi

  apt-get install -y -qq --no-install-recommends "${pkgs[@]}" >/dev/null
}

# Earlier hand-made setups used Debian's hostapd.service with /etc/hostapd/hostapd.conf. Its
# name and password are carried over, and its files are removed so they cannot clash.
retire_manual_ap_setup() {
  rm -f /etc/NetworkManager/conf.d/99-ap-unmanaged.conf \
    /etc/systemd/network/10-wifi-ap.network \
    /etc/systemd/system/hostapd.service.d/override.conf
  rmdir /etc/systemd/system/hostapd.service.d 2>/dev/null || true
  systemctl disable --now hostapd.service >/dev/null 2>&1 || true
}

resolve_ap_settings() {
  [ -n "$AP_SSID" ] || AP_SSID="$(conf_value ssid "$AP_CONF")"
  [ -n "$AP_SSID" ] || AP_SSID="$(conf_value ssid /etc/hostapd/hostapd.conf)"
  [ -n "$AP_SSID" ] || AP_SSID="Pictory"

  [ -n "$AP_PASSPHRASE" ] || AP_PASSPHRASE="$(conf_value wpa_passphrase "$AP_CONF")"
  [ -n "$AP_PASSPHRASE" ] || AP_PASSPHRASE="$(conf_value wpa_passphrase /etc/hostapd/hostapd.conf)"
  [ -n "$AP_PASSPHRASE" ] || die "set the Wi-Fi password: curl -fsSL https://pictory.id/agent.sh | sudo AP_PASSPHRASE=<8-63 characters> bash (or AP_ENABLE=0 to skip the access point)"

  [ "${#AP_SSID}" -le 32 ] || die "AP_SSID must be at most 32 characters"
  [ "${#AP_PASSPHRASE}" -ge 8 ] && [ "${#AP_PASSPHRASE}" -le 63 ] || die "AP_PASSPHRASE must be 8-63 characters"
  [[ "$AP_COUNTRY" =~ ^[A-Z]{2}$ ]] || die "AP_COUNTRY must be a two-letter code such as ID"

  # The MT7921 cannot detect radar, so only the non-DFS 5 GHz blocks work; 80 MHz is the widest.
  case "$AP_CHANNEL" in
    36 | 44 | 149 | 157) AP_HT40="HT40+" ;;
    40 | 48 | 153 | 161) AP_HT40="HT40-" ;;
    *) die "AP_CHANNEL must be one of 36 40 44 48 149 153 157 161" ;;
  esac
  case "$AP_CHANNEL" in
    36 | 40 | 44 | 48) AP_CENTER=42 ;;
    *) AP_CENTER=155 ;;
  esac
}

write_ap_config() {
  say "Configuring Wi-Fi access point $AP_SSID on channel $AP_CHANNEL ($AP_COUNTRY)"

  # A stable name for any MT7921AU, so a replacement adapter works without re-running this.
  cat >/etc/systemd/network/10-pictory-ap.link <<EOF
[Match]
Driver=mt7921u

[Link]
Name=$AP_IFACE
EOF

  mkdir -p /etc/NetworkManager/conf.d
  cat >/etc/NetworkManager/conf.d/pictory-ap.conf <<EOF
[keyfile]
unmanaged-devices=interface-name:$AP_IFACE
EOF

  printf 'options cfg80211 ieee80211_regdom=%s\n' "$AP_COUNTRY" >/etc/modprobe.d/pictory-regdom.conf

  install -d -m 755 /etc/hostapd
  install -m 600 /dev/null "$AP_CONF"
  cat >"$AP_CONF" <<EOF
interface=$AP_IFACE
driver=nl80211
ctrl_interface=/run/hostapd

country_code=$AP_COUNTRY
ieee80211d=1
ieee80211h=0

ssid=$AP_SSID
hw_mode=a
channel=$AP_CHANNEL
wmm_enabled=1

ieee80211n=1
ht_capab=[$AP_HT40][SHORT-GI-20][SHORT-GI-40]
ieee80211ac=1
vht_oper_chwidth=1
vht_oper_centr_freq_seg0_idx=$AP_CENTER
vht_capab=[SHORT-GI-80][RXLDPC]
ieee80211ax=1
he_oper_chwidth=1
he_oper_centr_freq_seg0_idx=$AP_CENTER

wpa=2
wpa_key_mgmt=WPA-PSK SAE
rsn_pairwise=CCMP
ieee80211w=1
wpa_passphrase=$AP_PASSPHRASE
EOF

  # Addresses for Wi-Fi clients, DHCP and NAT out of whichever link holds the default route.
  cat >/etc/systemd/network/10-pictory-ap.network <<EOF
[Match]
Name=$AP_IFACE

[Network]
Address=$AP_ADDRESS
DHCPServer=yes
IPMasquerade=ipv4
ConfigureWithoutCarrier=yes

[DHCPServer]
PoolOffset=100
PoolSize=100
EmitDNS=yes
DNS=1.1.1.1 8.8.8.8
EOF

  printf 'net.ipv4.ip_forward=1\n' >/etc/sysctl.d/99-pictory-ap.conf
  sysctl -q --system >/dev/null

  # Runs only while the adapter is plugged in: starts on hotplug, stops on unplug.
  cat >/etc/systemd/system/pictory-ap.service <<EOF
[Unit]
Description=Pictory Wi-Fi access point on $AP_IFACE
BindsTo=sys-subsystem-net-devices-$AP_IFACE.device
After=sys-subsystem-net-devices-$AP_IFACE.device

[Service]
ExecStart=/usr/sbin/hostapd $AP_CONF
Restart=on-failure
RestartSec=5

[Install]
WantedBy=sys-subsystem-net-devices-$AP_IFACE.device
EOF
}

start_ap() {
  udevadm control --reload
  if command -v nmcli >/dev/null; then
    nmcli general reload conf >/dev/null 2>&1 || systemctl reload NetworkManager || true
  fi

  systemctl daemon-reload
  # networkd only touches wlap0 here; NetworkManager keeps everything else.
  systemctl mask systemd-networkd-wait-online.service >/dev/null 2>&1 || true
  systemctl enable systemd-networkd >/dev/null 2>&1
  systemctl restart systemd-networkd
  systemctl enable pictory-ap >/dev/null 2>&1

  if [ -e "/sys/class/net/$AP_IFACE" ]; then
    systemctl restart pictory-ap
  elif mt7921_usb_present; then
    say "Reloading the mt7921u driver so the adapter comes up as $AP_IFACE"
    modprobe -r mt7921u 2>/dev/null || true
    modprobe mt7921u || warn "could not load mt7921u; see: dmesg | grep -i mt7921"
    udevadm settle --timeout=15 || true
    local attempt
    for attempt in $(seq 1 20); do
      [ -e "/sys/class/net/$AP_IFACE" ] && break
      sleep 0.5
    done
    if [ -e "/sys/class/net/$AP_IFACE" ]; then
      systemctl start pictory-ap
    else
      warn "the Wi-Fi adapter did not come up as $AP_IFACE; see: dmesg | grep -i mt7921"
    fi
  else
    warn "no MT7921AU Wi-Fi adapter found. Plug it in and the access point starts by itself."
  fi
}

# Phones tether over RNDIS or NCM (Android) or ipheth (iPhone) and get a new interface name and
# MAC each time, so this profile matches by driver and outranks wired Ethernet for internet.
prefer_usb_tethering() {
  if ! command -v nmcli >/dev/null; then
    warn "NetworkManager is not installed, so phone USB tethering is not set up"
    return
  fi

  say "Preferring phone USB tethering over wired Ethernet for internet"
  local profile=/etc/NetworkManager/system-connections/pictory-usb-tether.nmconnection
  install -m 600 /dev/null "$profile"
  cat >"$profile" <<EOF
[connection]
id=pictory-usb-tether
type=ethernet
autoconnect=true
autoconnect-priority=100

[match]
driver=${TETHER_DRIVERS// /;};

[ethernet]

[ipv4]
method=auto
route-metric=50

[ipv6]
method=auto
route-metric=50
EOF
  nmcli connection reload

  local dev current
  for dev in /sys/class/net/*; do
    dev="$(basename "$dev")"
    case " $TETHER_DRIVERS " in
      *" $(net_driver "$dev") "*) ;;
      *) continue ;;
    esac
    current="$(nmcli -g GENERAL.CONNECTION device show "$dev" 2>/dev/null || true)"
    if [ "$current" != pictory-usb-tether ]; then
      nmcli connection up pictory-usb-tether ifname "$dev" >/dev/null 2>&1 \
        || warn "could not switch $dev to the tethering profile; unplug and replug the phone"
    fi
  done
}

setup_wifi_ap() {
  if [ "$AP_ENABLE" = 0 ]; then
    say "Skipping the Wi-Fi access point (AP_ENABLE=0)"
    return
  fi
  install_ap_packages
  retire_manual_ap_setup
  write_ap_config
  start_ap
  prefer_usb_tethering
}

# cloudflared runs on this machine, so it always reaches an address on a local dummy interface,
# whichever address the phone's tethering hands out. sshd listens on all addresses by default;
# one with a ListenAddress in sshd_config needs this address added to it.
setup_stable_ip() {
  if [ "$STABLE_IP" = 0 ]; then
    say "Skipping the fixed address (STABLE_IP=0)"
    return
  fi

  say "Giving this machine the fixed address $STABLE_IP on $STABLE_IFACE"

  # An earlier hand-made setup used cf-dummy.service for the same interface.
  if [ -e /etc/systemd/system/cf-dummy.service ]; then
    systemctl disable --now cf-dummy.service >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/cf-dummy.service
  fi

  cat >/etc/systemd/system/pictory-stable-ip.service <<EOF
[Unit]
Description=Fixed address $STABLE_IP on $STABLE_IFACE for Cloudflare Tunnel
After=network-pre.target
Before=network.target cloudflared.service

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStartPre=-ip link del $STABLE_IFACE
ExecStart=ip link add $STABLE_IFACE type dummy
ExecStart=ip addr add $STABLE_IP/32 dev $STABLE_IFACE
ExecStart=ip link set $STABLE_IFACE up
ExecStop=ip link del $STABLE_IFACE

[Install]
WantedBy=multi-user.target
EOF

  systemctl daemon-reload
  systemctl enable pictory-stable-ip >/dev/null 2>&1
  systemctl restart pictory-stable-ip \
    || warn "could not set up $STABLE_IP; see: journalctl -u pictory-stable-ip -b"
}

# Lets the kiosk page call the agent on 127.0.0.1 without Chrome's Local Network Access prompt.
grant_local_network_access() {
  say "Granting $KIOSK_ORIGIN local network access in Chrome and Chromium"
  local dir
  for dir in /etc/chromium/policies/managed /etc/opt/chrome/policies/managed; do
    mkdir -p "$dir"
    printf '{ "LocalNetworkAccessAllowedForUrls": ["%s"] }\n' "$KIOSK_ORIGIN" >"$dir/pictory.json"
  done
}

report_wifi_ap() {
  [ "$AP_ENABLE" != 0 ] || return 0
  [ -e "/sys/class/net/$AP_IFACE" ] || return 0

  local info="" attempt
  for attempt in 1 2 3 4 5 6 7 8 9 10; do
    info="$(iw dev "$AP_IFACE" info 2>/dev/null || true)"
    [[ "$info" == *"type AP"* ]] && break
    sleep 1
  done

  if [[ "$info" == *"type AP"* ]]; then
    say "Wi-Fi access point is up on channel $AP_CHANNEL"
    printf '    SSID:     %s\n    password: %s\n' "$AP_SSID" "$AP_PASSPHRASE"
  else
    warn "the Wi-Fi access point did not start; see: journalctl -u pictory-ap -b"
  fi
}

report() {
  local health="" attempt
  for attempt in 1 2 3 4 5 6 7 8 9 10; do
    health="$(curl -fsS "$AGENT_URL/health" 2>/dev/null)" && break
    sleep 1
  done

  [ -n "$health" ] || die "the agent is not answering on $AGENT_URL; see: journalctl -u pictory-agent"

  say "Agent is running on $AGENT_URL"
  printf '    %s\n' "$health"

  if ! lpstat -p "$PRINTER" >/dev/null 2>&1; then
    warn "the agent is up but CUPS has no $PRINTER yet, so prints will fail until it is added"
  fi
}

main() {
  check_system
  # Checked first so a missing AP_PASSPHRASE stops the run before anything is installed.
  [ "$AP_ENABLE" = 0 ] || resolve_ap_settings
  [ "$STABLE_IP" = 0 ] || [[ "$STABLE_IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] \
    || die "STABLE_IP must be an IPv4 address such as 10.254.254.1, or 0 to skip it"
  install_packages
  allow_power
  install_agent
  setup_printer
  setup_wifi_ap
  setup_stable_ip
  grant_local_network_access
  report_wifi_ap
  report
}

# Called last so a download cut off midway runs nothing.
main "$@"
