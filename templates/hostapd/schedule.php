<!-- schedule tab -->
<div class="tab-pane fade" id="schedule">
  <h4 class="mt-3"><?php echo _("Schedule"); ?></h4>
  <div class="row">
    <div class="col-md-6 mb-2">
      <div class="form-check form-switch">
        <?php $checked = $schedule['enabled'] ? 'checked="checked"' : '' ?>
        <input class="form-check-input" id="chxscheduleenable" name="scheduleEnable" type="checkbox" value="1" <?php echo $checked ?> aria-describedby="schedule-description" />
        <label class="form-check-label" for="chxscheduleenable"><?php echo _("Turn the hotspot off on a schedule"); ?></label>
      </div>
      <p id="schedule-description" class="mt-1">
        <small class="d-block text-muted"><?php echo htmlspecialchars(sprintf(_("Device time: %s (%s)"), $deviceTime, $deviceTimeZone), ENT_QUOTES); ?></small>
        <small class="d-block text-muted"><?php echo _("The hotspot turns off at the off time on the selected days and turns on again at the on time. If the on time is earlier than the off time, the hotspot turns on the next day. The times are in the time zone of this device."); ?></small>
        <small class="d-block text-muted"><?php echo _("The schedule applies when you save it: if the current time is in an off period, the hotspot turns off at once."); ?></small>
      </p>
    </div>
  </div>
  <div class="row">
    <div class="mb-3 col-md-3">
      <label for="scheduleOff"><?php echo _("Off at"); ?></label>
      <input type="time" class="form-control" id="scheduleOff" name="scheduleOff" value="<?php echo htmlspecialchars($schedule['off'], ENT_QUOTES); ?>" />
    </div>
    <div class="mb-3 col-md-3">
      <label for="scheduleOn"><?php echo _("On at"); ?></label>
      <input type="time" class="form-control" id="scheduleOn" name="scheduleOn" value="<?php echo htmlspecialchars($schedule['on'], ENT_QUOTES); ?>" />
    </div>
  </div>
  <div class="row">
    <div class="mb-3 col-md-6">
      <label class="d-block"><?php echo _("Days"); ?></label>
      <?php foreach ($scheduleDays as $day => $dayName) : ?>
        <div class="form-check form-check-inline">
          <?php $checked = in_array($day, $schedule['days'], true) ? 'checked="checked"' : '' ?>
          <input class="form-check-input" id="chxscheduleday<?php echo $day ?>" name="scheduleDays[]" type="checkbox" value="<?php echo $day ?>" <?php echo $checked ?> />
          <label class="form-check-label" for="chxscheduleday<?php echo $day ?>"><?php echo htmlspecialchars($dayName, ENT_QUOTES); ?></label>
        </div>
      <?php endforeach ?>
    </div>
  </div>
</div><!-- /.tab-pane | schedule tab -->
