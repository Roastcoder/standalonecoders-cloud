#!/bin/sh
# Nightly automatic package updates, stable releases only.
#   ssh -t root@187.77.187.120 'bash /root/server-auto-updates.sh'
# - Installs Ubuntu's stable updates and security fixes every night at 3:00 AM India time (21:30 UTC).
# - Never installs -proposed, -backports or a development/beta Ubuntu release, and never jumps to a non-LTS release.
# - Docker and other third-party repositories are left alone, so apps are not restarted by an update.
# - No automatic reboot: the panel shows when a reboot is needed. Logs: /var/log/unattended-upgrades/
set -eu

cat > /etc/apt/apt.conf.d/52standalonecoders-auto-updates <<'EOF'
Unattended-Upgrade::Allowed-Origins {
    "${distro_id}:${distro_codename}";
    "${distro_id}:${distro_codename}-security";
    "${distro_id}:${distro_codename}-updates";
    "${distro_id}ESMApps:${distro_codename}-apps-security";
    "${distro_id}ESM:${distro_codename}-infra-security";
};
Unattended-Upgrade::DevRelease "false";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
Unattended-Upgrade::Remove-Unused-Dependencies "true";
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::SyslogEnable "true";
EOF

cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF

# Only ever offer the next LTS release, never an interim or beta one.
sed -i 's/^Prompt=.*/Prompt=lts/' /etc/update-manager/release-upgrades 2>/dev/null || true

for unit in apt-daily:21:00 apt-daily-upgrade:21:30; do
    name=${unit%%:*}; time=${unit#*:}
    mkdir -p /etc/systemd/system/$name.timer.d
    printf '[Timer]\nOnCalendar=\nOnCalendar=*-*-* %s UTC\nRandomizedDelaySec=0\n' "$time" > /etc/systemd/system/$name.timer.d/night.conf
done
systemctl daemon-reload
systemctl restart apt-daily.timer apt-daily-upgrade.timer

echo "Next runs:"
systemctl list-timers apt-daily.timer apt-daily-upgrade.timer --no-pager | head -3
echo
echo "Dry run (what tonight would install):"
unattended-upgrade --dry-run 2>&1 | grep -E "Packages that will be upgraded|No packages found" || true
echo "Done."
