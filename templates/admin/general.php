<?php ob_start() ?>
  <input type="button" class="btn btn-outline-primary" id="js-auth-save" value="<?php echo _("Save settings"); ?>" />
  <input type="button" class="btn btn-warning" name="authchangepw" data-bs-toggle="modal" data-bs-target="#auth-change-password" value="<?php echo _("Change password"); ?>" />
  <input type="submit" class="btn btn-warning" name="adminlogout" value="<?php echo _("Logout") ?>" onclick="disableValidation(this.form)"/>
<?php $buttons = ob_get_clean(); ob_end_clean() ?>

<!-- general settings tab -->
<div class="tab-pane fade show active" id="authgeneral">
  <form role="form" action="auth_conf" method="POST" id="auth-basic" class="needs-validation" novalidate>
  <input type="hidden" name="authsavesettings" value="1">
  <?php echo \RaspAP\Tokens\CSRF::hiddenField(); ?>
  <div class="row">
    <div class="mb-3 col-md-6">
    <h4 class="mt-3"><?php echo _("Basic settings"); ?></h4>
      <label for="username"><?php echo _("Username"); ?></label>
      <input type="text" class="form-control" name="username" id="admin_user" value="<?php echo htmlspecialchars($username, ENT_QUOTES); ?>" required />
      <div class="invalid-feedback">
        <?php echo _("Please provide a valid username."); ?>
      </div>
    </div>
  </div>

  <div class="d-flex flex-wrap gap-2">
    <?php echo $buttons ?>
  </div>
  </form>
</div><!-- /.tab-pane | general tab -->

