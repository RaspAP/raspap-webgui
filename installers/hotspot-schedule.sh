#!/bin/bash
#
# RaspAP hotspot schedule
#
# Description: Turns the hotspot off and on at the times of the schedule on
# the Hotspot page. The schedule is in hostapd.ini: the hotspot is off from
# ScheduleOff to ScheduleOn (HH:MM) on the days of ScheduleDays (1 = Monday,
# 7 = Sunday). When ScheduleOn is earlier than ScheduleOff, the off period
# ends on the next day. raspap-hotspot-schedule.timer runs "apply" at these
# times and at boot:
# - In an off period, it stops hostapd if hostapd runs, and notes this in
#   /run/raspap.
# - Outside of an off period, it starts hostapd again if the schedule stopped
#   it. A hotspot that the user stopped stays off, and a hotspot that the user
#   starts during an off period stays on until the next off time.
# "enable" adds the times of hostapd.ini to the timer and starts it, "disable"
# stops the timer. Both apply the schedule at once.
# Installed as /usr/local/sbin/raspap-hotspot-schedule.sh.
# License: GNU General Public License v3.0
#
# You are not obligated to bundle the LICENSE file with your RaspAP projects as long
# as you leave these references intact in the header comments of your source files.
#
# Usage: raspap-hotspot-schedule.sh apply|enable|disable

set -o nounset

readonly hostapd_ini="/etc/raspap/hostapd.ini"
readonly timer="raspap-hotspot-schedule.timer"
readonly dropin_dir="/etc/systemd/system/$timer.d"
readonly state_dir="/run/raspap"
# exists while the hotspot is off because of the schedule
readonly state_file="$state_dir/hotspot-schedule"
readonly lock_file="$state_dir/hotspot-schedule.lock"

# the schedule, set by read_schedule
days=""
off=""
on=""

log() {
    logger -t raspap-hotspot-schedule "$*" 2>/dev/null || true
}

usage() {
    echo "Usage: $0 apply|enable|disable" >&2
    exit 2
}

# Prints a value of hostapd.ini
ini_value() {
    sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$hostapd_ini" 2>/dev/null | tail -n 1 | tr -d '[:space:]'
}

# Reads the schedule of hostapd.ini. Fails if the schedule is off or not
# valid. The web interface validates the schedule; this only makes sure that
# the values are safe for the timer and the arithmetic below.
read_schedule() {
    local time='^([01][0-9]|2[0-3]):[0-5][0-9]$'
    [ "$(ini_value ScheduleEnable)" = 1 ] || return 1
    days="$(ini_value ScheduleDays)"
    off="$(ini_value ScheduleOff)"
    on="$(ini_value ScheduleOn)"
    [[ "$days" =~ ^[1-7](,[1-7])*$ && "$off" =~ $time && "$on" =~ $time && "$off" != "$on" ]]
}

# Prints the minutes after midnight of a time HH:MM
minutes() {
    echo $((10#${1%:*} * 60 + 10#${1#*:}))
}

has_day() {
    [[ ",$days," == *",$1,"* ]]
}

# Succeeds when the schedule turns the hotspot off now
in_off_period() {
    local today now yesterday off_min on_min
    read_schedule || return 1
    read -r today now <<< "$(date '+%u %H:%M')"
    now="$(minutes "$now")"
    off_min="$(minutes "$off")"
    on_min="$(minutes "$on")"
    yesterday=$(( (today + 5) % 7 + 1 ))
    if [ "$off_min" -lt "$on_min" ]; then
        has_day "$today" && [ "$now" -ge "$off_min" ] && [ "$now" -lt "$on_min" ]
    else
        # the off period ends on the next day
        { has_day "$today" && [ "$now" -ge "$off_min" ]; } ||
            { has_day "$yesterday" && [ "$now" -lt "$on_min" ]; }
    fi
}

# Starts hostapd again if the schedule stopped it
restore_hotspot() {
    [ -f "$state_file" ] || return 0
    log "turning the hotspot on"
    if ! systemctl start hostapd.service; then
        # the file stays, so that the next run starts hostapd again
        log "unable to start hostapd"
        return 1
    fi
    rm -f "$state_file"
}

apply_schedule() {
    if ! in_off_period; then
        restore_hotspot
    elif systemctl is-active --quiet hostapd.service; then
        log "turning the hotspot off"
        if ! systemctl stop hostapd.service; then
            log "unable to stop hostapd"
            return 1
        fi
        touch "$state_file"
    fi
}

enable_schedule() {
    if ! read_schedule; then
        echo "No valid hotspot schedule in $hostapd_ini" >&2
        return 1
    fi
    install -d -m 755 "$dropin_dir" || return 1
    printf '[Timer]\nOnCalendar=*-*-* %s:00\nOnCalendar=*-*-* %s:00\n' "$off" "$on" > "$dropin_dir/schedule.conf" || return 1
    systemctl daemon-reload || return 1
    systemctl enable --quiet "$timer" || return 1
    # a restart, so that a running timer uses the new times. OnBootSec= has
    # passed, so the timer also runs the service at once; it waits for the
    # lock and then finds nothing to do.
    systemctl restart "$timer" || return 1
    log "enabled: off at $off, on at $on, days $days"
    # a failure of hostapd does not undo the schedule; apply_schedule logs it
    apply_schedule || true
}

disable_schedule() {
    systemctl disable --now --quiet "$timer" || return 1
    rm -rf "$dropin_dir"
    systemctl daemon-reload || return 1
    log "disabled"
    restore_hotspot || true
}

[ "$#" -eq 1 ] || usage

case "$1" in
    apply|enable|disable) ;;
    *) usage ;;
esac

install -d -m 755 "$state_dir" || exit 1
# the timer and the web interface can run this script at the same time
exec 9> "$lock_file" || exit 1
flock 9 || exit 1

case "$1" in
    apply)
        apply_schedule
        ;;
    enable)
        enable_schedule
        ;;
    disable)
        disable_schedule
        ;;
esac
