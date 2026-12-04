<?php

/**
 * Hotspot schedule class
 *
 * @description Turns the hotspot off and on at set times on selected days.
 *              The schedule is kept in hostapd.ini. The root helper
 *              raspap-hotspot-schedule.sh reads it, and a systemd timer runs
 *              the helper at the off and on times and at boot. This class
 *              does all the validation of the schedule.
 * @license     https://github.com/raspap/raspap-webgui/blob/master/LICENSE
 */

declare(strict_types=1);

namespace RaspAP\Networking\Hotspot;

use RaspAP\Messages\StatusMessage;

class HotspotSchedule
{
    public const HELPER = '/usr/local/sbin/raspap-hotspot-schedule.sh';

    private const TIME_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    // a schedule that is off, shown when hostapd.ini has none
    private const DEFAULTS = [
        'enabled' => false,
        'days' => [1, 2, 3, 4, 5, 6, 7],
        'off' => '23:00',
        'on' => '07:00'
    ];

    private string $iniFile;

    public function __construct(string $iniFile = RASPI_CONFIG . '/hostapd.ini')
    {
        $this->iniFile = $iniFile;
    }

    /**
     * Returns translated day names, 1 = Monday to 7 = Sunday
     */
    public static function getDays(): array
    {
        return [
            1 => _('Mon'),
            2 => _('Tue'),
            3 => _('Wed'),
            4 => _('Thu'),
            5 => _('Fri'),
            6 => _('Sat'),
            7 => _('Sun'),
        ];
    }

    /**
     * Validates a schedule as sent by the form of the Hotspot page: the
     * times scheduleOff and scheduleOn (HH:MM) and the days scheduleDays.
     * Returns the enabled schedule with the days sorted and without
     * duplicates, or an error message.
     *
     * @param array $post
     * @return array|string
     */
    public static function fromPost(array $post): array|string
    {
        $off = $post['scheduleOff'] ?? '';
        $on = $post['scheduleOn'] ?? '';
        foreach ([$off, $on] as $time) {
            if (!is_string($time) || !preg_match(self::TIME_PATTERN, $time)) {
                return _('Enter the off and on times of the hotspot schedule as HH:MM');
            }
        }
        if ($off === $on) {
            return _('The off and on times of the hotspot schedule must be different');
        }
        $days = [];
        foreach ((array)($post['scheduleDays'] ?? []) as $day) {
            if (!is_string($day) || !preg_match('/^[1-7]$/', $day)) {
                return _('Invalid day in the hotspot schedule');
            }
            $days[(int)$day] = (int)$day;
        }
        if (count($days) === 0) {
            return _('Select at least one day for the hotspot schedule');
        }
        ksort($days);
        return [
            'enabled' => true,
            'days' => array_values($days),
            'off' => $off,
            'on' => $on
        ];
    }

    /**
     * Returns the schedule of hostapd.ini, or the defaults if hostapd.ini
     * has no valid schedule
     *
     * @param array $ini values of hostapd.ini
     * @return array
     */
    public static function fromIni(array $ini): array
    {
        $schedule = self::fromPost([
            'scheduleOff' => (string)($ini['ScheduleOff'] ?? ''),
            'scheduleOn' => (string)($ini['ScheduleOn'] ?? ''),
            'scheduleDays' => explode(',', (string)($ini['ScheduleDays'] ?? ''))
        ]);
        if (is_string($schedule)) {
            return self::DEFAULTS;
        }
        $schedule['enabled'] = (string)($ini['ScheduleEnable'] ?? '') === '1';
        return $schedule;
    }

    /**
     * Saves the schedule of the Hotspot form in hostapd.ini and applies it
     * with the helper, if it differs from the saved schedule. A schedule
     * that is turned off keeps its times and days.
     *
     * @param array $post
     * @param StatusMessage $status
     * @return bool
     */
    public function save(array $post, StatusMessage $status): bool
    {
        $ini = $this->readIni();
        $current = self::fromIni($ini);
        if (empty($post['scheduleEnable'])) {
            if (!$current['enabled']) {
                return true;
            }
            $schedule = array_merge($current, ['enabled' => false]);
        } else {
            $schedule = self::fromPost($post);
            if (is_string($schedule)) {
                $status->addMessage($schedule, 'danger');
                return false;
            }
            if ($schedule === $current) {
                return true;
            }
        }

        $updated = array_merge($ini, [
            'ScheduleEnable' => $schedule['enabled'] ? 1 : 0,
            'ScheduleDays' => implode(',', $schedule['days']),
            'ScheduleOff' => $schedule['off'],
            'ScheduleOn' => $schedule['on']
        ]);
        // the helper reads the schedule from hostapd.ini
        if (!write_php_ini($updated, $this->iniFile)) {
            $status->addMessage(_('Unable to save the hotspot schedule'), 'danger');
            return false;
        }
        if (!$this->runHelper($schedule['enabled'] ? 'enable' : 'disable')) {
            write_php_ini($ini, $this->iniFile);
            $status->addMessage(_('Unable to apply the hotspot schedule'), 'danger');
            return false;
        }
        if ($schedule['enabled']) {
            $status->addMessage(_('Hotspot schedule saved'), 'success');
        } else {
            $status->addMessage(_('Hotspot schedule turned off'), 'success');
        }
        return true;
    }

    /**
     * Returns the values of hostapd.ini
     *
     * @return array
     */
    protected function readIni(): array
    {
        if (!file_exists($this->iniFile)) {
            return [];
        }
        return parse_ini_file($this->iniFile) ?: [];
    }

    /**
     * Enables or disables the schedule with the root helper
     *
     * @param string $action enable or disable
     * @return bool
     */
    protected function runHelper(string $action): bool
    {
        exec('sudo ' . self::HELPER . ' ' . escapeshellarg($action) . ' 2>&1', $output, $return);
        if ($return !== 0) {
            error_log('Unable to ' . $action . ' the hotspot schedule: ' . implode(' ', $output));
        }
        return $return === 0;
    }
}
