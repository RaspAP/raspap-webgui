<?php
/**
 * Tests for the hotspot schedule: the validation and saving of the schedule
 * in HotspotSchedule, and the root helper hotspot-schedule.sh that turns the
 * hotspot off and on
 *
 * Usage: php tests/schedule/run_tests.php
 */

define('RASPI_CONFIG', '/etc/raspap');

if (!function_exists('_')) {
    function _($text)
    {
        return $text;
    }
}

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../src/RaspAP/Messages/StatusMessage.php';
require_once __DIR__ . '/../../src/RaspAP/Networking/Hotspot/HotspotSchedule.php';

use RaspAP\Messages\StatusMessage;
use RaspAP\Networking\Hotspot\HotspotSchedule;

$failures = 0;

function check($name, $condition, $detail = '')
{
    global $failures;
    if ($condition) {
        echo "  ok    $name\n";
    } else {
        echo "  FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
        $failures++;
    }
}

// records the helper actions instead of running the helper with sudo
class TestHotspotSchedule extends HotspotSchedule
{
    public $actions = [];
    public $failHelper = false;

    protected function runHelper(string $action): bool
    {
        $this->actions[] = $action;
        return !$this->failHelper;
    }
}

$tmp = sys_get_temp_dir() . '/raspap_schedule_test_' . getmypid();
mkdir("$tmp/bin", 0755, true);

$valid = ['scheduleEnable' => '1', 'scheduleOff' => '02:00', 'scheduleOn' => '08:00', 'scheduleDays' => ['1', '2', '3', '4', '5']];

echo "HotspotSchedule::fromPost()\n";

$schedule = HotspotSchedule::fromPost(['scheduleOff' => '23:30', 'scheduleOn' => '07:00', 'scheduleDays' => ['5', '1', '3', '1']]);
check('valid schedule, days sorted without duplicates',
    $schedule === ['enabled' => true, 'days' => [1, 3, 5], 'off' => '23:30', 'on' => '07:00'], json_encode($schedule));

foreach (['24:00', '2:00', '02:00:00', '02:60', '', "02:00\nOnCalendar=*:*"] as $time) {
    $schedule = HotspotSchedule::fromPost(array_merge($valid, ['scheduleOff' => $time]));
    check('invalid time ' . json_encode($time) . ' is refused', is_string($schedule));
}
check('a time that is not a string is refused',
    is_string(HotspotSchedule::fromPost(array_merge($valid, ['scheduleOn' => ['08:00']]))));
check('the same off and on time is refused',
    is_string(HotspotSchedule::fromPost(array_merge($valid, ['scheduleOn' => '02:00']))));
check('a schedule without days is refused',
    is_string(HotspotSchedule::fromPost(array_merge($valid, ['scheduleDays' => []]))));
foreach (['0', '8', '1,2', ['1']] as $day) {
    $schedule = HotspotSchedule::fromPost(array_merge($valid, ['scheduleDays' => ['1', $day]]));
    check('invalid day ' . json_encode($day) . ' is refused', is_string($schedule));
}

echo "\nHotspotSchedule::fromIni()\n";

$defaults = HotspotSchedule::fromIni([]);
check('no schedule in hostapd.ini gives a schedule that is off',
    $defaults['enabled'] === false && count($defaults['days']) === 7, json_encode($defaults));
check('reads the schedule',
    HotspotSchedule::fromIni(['ScheduleEnable' => '1', 'ScheduleDays' => '6,7', 'ScheduleOff' => '22:00', 'ScheduleOn' => '06:30'])
    === ['enabled' => true, 'days' => [6, 7], 'off' => '22:00', 'on' => '06:30']);
check('a schedule that is turned off keeps its times',
    HotspotSchedule::fromIni(['ScheduleEnable' => '0', 'ScheduleDays' => '6', 'ScheduleOff' => '22:00', 'ScheduleOn' => '06:30'])
    === ['enabled' => false, 'days' => [6], 'off' => '22:00', 'on' => '06:30']);
check('an invalid schedule is off',
    HotspotSchedule::fromIni(['ScheduleEnable' => '1', 'ScheduleDays' => '1,9', 'ScheduleOff' => '22:00', 'ScheduleOn' => '06:30']) === $defaults);

echo "\nHotspotSchedule::save()\n";

$ini = "$tmp/hostapd.ini";
file_put_contents($ini, "WifiInterface = wlan0\nLogEnable = 1\nWifiManaged = wlan0");
$schedule = new TestHotspotSchedule($ini);

$status = new StatusMessage();
$result = $schedule->save($valid, $status);
$saved = parse_ini_file($ini);
check('saving a schedule enables it with the helper', $result && $schedule->actions === ['enable'], json_encode($schedule->actions));
check('the schedule is saved in hostapd.ini',
    $saved['ScheduleEnable'] === '1' && $saved['ScheduleDays'] === '1,2,3,4,5'
    && $saved['ScheduleOff'] === '02:00' && $saved['ScheduleOn'] === '08:00', json_encode($saved));
check('the other values of hostapd.ini stay',
    $saved['WifiInterface'] === 'wlan0' && $saved['LogEnable'] === '1' && $saved['WifiManaged'] === 'wlan0');
check('a success message is added', count($status->messages) === 1 && strpos($status->messages[0], 'alert-success') !== false);

$schedule->actions = [];
$status = new StatusMessage();
check('an unchanged schedule does not run the helper',
    $schedule->save($valid, $status) && $schedule->actions === [] && $status->messages === []);

$result = $schedule->save(array_merge($valid, ['scheduleOn' => '07:30']), new StatusMessage());
check('a changed time enables the schedule again',
    $result && $schedule->actions === ['enable'] && parse_ini_file($ini)['ScheduleOn'] === '07:30');

$schedule->actions = [];
$before = file_get_contents($ini);
$status = new StatusMessage();
$result = $schedule->save(array_merge($valid, ['scheduleOff' => '7:00']), $status);
check('an invalid schedule is not saved',
    !$result && $schedule->actions === [] && file_get_contents($ini) === $before
    && count($status->messages) === 1 && strpos($status->messages[0], 'alert-danger') !== false);

$result = $schedule->save(['scheduleOff' => '02:00', 'scheduleOn' => '07:30'], new StatusMessage());
$saved = parse_ini_file($ini);
check('turning the schedule off disables it with the helper', $result && $schedule->actions === ['disable']);
check('a schedule that is turned off keeps its times and days in hostapd.ini',
    $saved['ScheduleEnable'] === '0' && $saved['ScheduleDays'] === '1,2,3,4,5' && $saved['ScheduleOn'] === '07:30', json_encode($saved));

$schedule->actions = [];
check('a schedule that stays off does not run the helper',
    $schedule->save([], new StatusMessage()) && $schedule->actions === []);

$schedule->failHelper = true;
$before = file_get_contents($ini);
$status = new StatusMessage();
$result = $schedule->save($valid, $status);
check('hostapd.ini is restored when the helper fails',
    !$result && $schedule->actions === ['enable'] && file_get_contents($ini) === $before
    && strpos($status->messages[0], 'alert-danger') !== false);

echo "\nhotspot-schedule.sh\n";

// a copy of the helper that uses the temporary directory, with stubs for
// date (FAKE_DATE: "<day of week 1-7> <HH:MM>") and systemctl
$helper = "$tmp/hotspot-schedule.sh";
file_put_contents($helper, str_replace(
    ['/etc/raspap/hostapd.ini', '/etc/systemd/system/', '/run/raspap'],
    [$ini, "$tmp/systemd/", "$tmp/run"],
    file_get_contents(__DIR__ . '/../../installers/hotspot-schedule.sh')
));
file_put_contents("$tmp/bin/date", "#!/bin/sh\necho \"\$FAKE_DATE\"\n");
file_put_contents("$tmp/bin/systemctl", <<<'SH'
#!/bin/sh
echo "$*" >> "$STUB_DIR/systemctl.log"
case "$*" in
    "is-active --quiet hostapd.service") [ -f "$STUB_DIR/hostapd-active" ] ;;
    "stop hostapd.service") rm -f "$STUB_DIR/hostapd-active" ;;
    "start hostapd.service") [ -z "$FAIL_START" ] && touch "$STUB_DIR/hostapd-active" ;;
esac
SH);
file_put_contents("$tmp/bin/logger", "#!/bin/sh\n");
file_put_contents("$tmp/bin/flock", "#!/bin/sh\n");
foreach (['date', 'systemctl', 'logger', 'flock'] as $stub) {
    chmod("$tmp/bin/$stub", 0755);
}

function writeSchedule($ini, $enable, $days, $off, $on)
{
    file_put_contents($ini, "WifiInterface = wlan0\nScheduleEnable = $enable\nScheduleDays = $days\nScheduleOff = $off\nScheduleOn = $on\n");
}

/**
 * Runs the helper and returns its exit status and the systemctl commands
 */
function runScript($tmp, $action, $date = '3 12:00', $env = '')
{
    @unlink("$tmp/systemctl.log");
    $cmd = 'PATH=' . escapeshellarg("$tmp/bin:" . getenv('PATH')) . ' STUB_DIR=' . escapeshellarg($tmp)
        . ' FAKE_DATE=' . escapeshellarg($date) . " $env bash " . escapeshellarg("$tmp/hotspot-schedule.sh")
        . ' ' . escapeshellarg($action) . ' 2>&1';
    exec($cmd, $output, $status);
    $calls = file_exists("$tmp/systemctl.log") ? file("$tmp/systemctl.log", FILE_IGNORE_NEW_LINES) : [];
    return [$status, $calls];
}

function setHostapd($tmp, $active, $stoppedBySchedule = false)
{
    $active ? touch("$tmp/hostapd-active") : @unlink("$tmp/hostapd-active");
    @mkdir("$tmp/run");
    $stoppedBySchedule ? touch("$tmp/run/hotspot-schedule") : @unlink("$tmp/run/hotspot-schedule");
}

// true if "apply" turns a running hotspot off at the date
function offAt($tmp, $date)
{
    setHostapd($tmp, true);
    runScript($tmp, 'apply', $date);
    return !file_exists("$tmp/hostapd-active");
}

writeSchedule($ini, 1, '1,2,3,4,5', '02:00', '08:00');
setHostapd($tmp, true);
[$status, $calls] = runScript($tmp, 'apply', '3 03:00');
check('apply turns the hotspot off in an off period',
    $status === 0 && in_array('stop hostapd.service', $calls) && file_exists("$tmp/run/hotspot-schedule"), "status $status");

[$status, $calls] = runScript($tmp, 'apply', '3 08:00');
check('apply turns the hotspot on at the end of the off period',
    $status === 0 && in_array('start hostapd.service', $calls) && !file_exists("$tmp/run/hotspot-schedule"));

check('the off time is part of the off period', offAt($tmp, '3 02:00'));
check('the minute before the off time is not', !offAt($tmp, '3 01:59'));
check('the minute before the on time is part of the off period', offAt($tmp, '3 07:59'));
check('the on time is not', !offAt($tmp, '3 08:00'));
check('a day that is not selected has no off period', !offAt($tmp, '6 03:00'));

setHostapd($tmp, false);
[$status, $calls] = runScript($tmp, 'apply', '3 03:00');
check('a hotspot that the user stopped is not noted as stopped by the schedule',
    $status === 0 && !in_array('stop hostapd.service', $calls) && !file_exists("$tmp/run/hotspot-schedule"));
[$status, $calls] = runScript($tmp, 'apply', '3 08:00');
check('and stays off after the off period', $status === 0 && !in_array('start hostapd.service', $calls));

setHostapd($tmp, false, true);
[$status, $calls] = runScript($tmp, 'apply', '3 08:00', 'FAIL_START=1');
check('a failed start is tried again on the next run',
    $status === 1 && file_exists("$tmp/run/hotspot-schedule"));

writeSchedule($ini, 1, '5', '23:00', '07:00');
check('an off period over midnight starts on the selected day', offAt($tmp, '5 23:30'));
check('and ends on the next day', offAt($tmp, '6 06:59') && !offAt($tmp, '6 07:00'));
check('it does not start on the day before', !offAt($tmp, '4 23:30'));
check('it does not start before the off time', !offAt($tmp, '5 22:59'));
check('the morning of the selected day is not part of it', !offAt($tmp, '5 06:00'));

writeSchedule($ini, 1, '7', '22:00', '06:00');
check('an off period from Sunday ends on Monday', offAt($tmp, '1 05:00'));
check('an off period of Saturday is not in the schedule', !offAt($tmp, '7 05:00'));

writeSchedule($ini, 0, '1,2,3,4,5', '02:00', '08:00');
check('a schedule that is turned off does not turn the hotspot off', !offAt($tmp, '3 03:00'));
setHostapd($tmp, false, true);
[$status, $calls] = runScript($tmp, 'apply', '3 03:00');
check('it turns on a hotspot that the schedule stopped',
    $status === 0 && in_array('start hostapd.service', $calls) && !file_exists("$tmp/run/hotspot-schedule"));

foreach ([['1,2,3,4,5', '25:00', '08:00'], ['1,8', '02:00', '08:00'], ['1', '02:00', '02:00'], ['1', '*:*', '08:00']] as [$days, $off, $on]) {
    writeSchedule($ini, 1, $days, $off, $on);
    check("an invalid schedule ($days $off $on) does not turn the hotspot off", !offAt($tmp, '1 03:00'));
}

// a wildcard would make the timer run every minute
writeSchedule($ini, 1, '1,2,3,4,5', '*:*', '08:00');
[$status, $calls] = runScript($tmp, 'enable');
check('enable refuses an invalid schedule', $status === 1 && $calls === [] && !is_dir("$tmp/systemd"));

writeSchedule($ini, 1, '1,2,3,4,5', '02:00', '08:00');
setHostapd($tmp, true);
[$status, $calls] = runScript($tmp, 'enable', '3 03:00');
$dropin = @file_get_contents("$tmp/systemd/raspap-hotspot-schedule.timer.d/schedule.conf");
check('enable adds the off and on times to the timer',
    $dropin === "[Timer]\nOnCalendar=*-*-* 02:00:00\nOnCalendar=*-*-* 08:00:00\n", json_encode($dropin));
check('enable starts the timer',
    $status === 0 && array_slice($calls, 0, 3) === [
        'daemon-reload',
        'enable --quiet raspap-hotspot-schedule.timer',
        'restart raspap-hotspot-schedule.timer'
    ], json_encode($calls));
check('enable applies the schedule at once', !file_exists("$tmp/hostapd-active") && file_exists("$tmp/run/hotspot-schedule"));

[$status, $calls] = runScript($tmp, 'disable', '3 03:00');
check('disable stops the timer and removes the times',
    $status === 0 && $calls[0] === 'disable --now --quiet raspap-hotspot-schedule.timer'
    && in_array('daemon-reload', $calls) && !is_dir("$tmp/systemd/raspap-hotspot-schedule.timer.d"), json_encode($calls));
check('disable turns on a hotspot that the schedule stopped',
    file_exists("$tmp/hostapd-active") && !file_exists("$tmp/run/hotspot-schedule"));

[$status] = runScript($tmp, 'status');
check('other actions are refused', $status === 2);

exec('rm -rf ' . escapeshellarg($tmp));

echo $failures === 0 ? "\nAll tests passed\n" : "\n$failures test(s) failed\n";
exit($failures === 0 ? 0 : 1);
