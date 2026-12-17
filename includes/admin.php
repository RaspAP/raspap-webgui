<?php

function DisplayAuthConfig($username)
{
    $status = new \RaspAP\Messages\StatusMessage;
    $auth = new \RaspAP\Auth\HTTPAuth;
    $config = $auth->getAuthConfig();
    $key = 'RASPI_MONITOR_ENABLED';
    $avatar = '';

    $avatarPath = getAvatarPath();
    if ($avatarPath === null) {
        $avatar = '<span class="embed-avatar"><i class="fa fa-user-circle avatar-placeholder"></i></span>';
    } else {
        $avatar = '<span class="embed-avatar" style="background-image: url(\''. htmlspecialchars($avatarPath, ENT_QUOTES) . '\'"></span>';
    }

    // limited privilege (monitor) mode may only log in as admin or log out
    $writeActions = ['authchangepw', 'authsavesettings', 'authlogout', 'resetAvatar'];
    if (RASPI_MONITOR_ENABLED && array_intersect($writeActions, array_keys($_POST))) {
        $status->addMessage(_('Settings cannot be changed in limited privilege user mode'), 'danger');
    } elseif (isset($_POST['authchangepw'])) {
        $password = $config['admin_pass'];
        if (password_verify($_POST['oldpass'], $password)) {
            if ($_POST['newpass'] !== $_POST['newpassagain']) {
                $status->addMessage(_('New passwords do not match'), 'danger');
            } else {
                updateAdminCredentials(null, $_POST['newpass'], null, $config, $status);
            }
        } else {
            $status->addMessage(_('Old password does not match'), 'danger');
        }
    } elseif (isset($_POST['adminlogout'])) {
        $auth->logout();
    } elseif (isset($_POST['authsavesettings'])) {
        $new_username=trim($_POST['username']);
        $nonprivEnabled = ($_POST['nonprivEnabled']);
        if ($new_username == '') {
            $status->addMessage(_('Username must not be empty'), 'danger');
        } else {
            updateAdminCredentials($new_username, null, $nonprivEnabled, $config, $status);
        }
    } elseif (isset($_POST['authlogin'])) {
        $user = trim($_POST['username']);
        $pass = trim($_POST['password']);
        $client = $_SERVER['REMOTE_ADDR'] ?? '';
        $limiter = getLoginLimiter();
        $wait = $limiter->waitTime($client);
        if ($wait > 0) {
            $status->addMessage(loginLockMessage($wait), 'danger');
        } elseif ($auth->login($user, $pass, 'admin')) {
            $limiter->success($client);
            $config = $auth->getAuthConfig();
            updateAdminCredentials(null, null, 0, $config, $status);
            $return = setConfigurationOption($key, 'false');
            $_SESSION['user_id'] = $user;
        } else {
            $limiter->failure($client);
            $status->addMessage(_('Admin login failed. Please try again.'), 'danger');
        }
    } elseif (isset($_POST['authlogout'])) {
        $user = trim($_POST['modal_limited_user']);
        $pass = trim($_POST['modal_limited_pass']);
        updateAdminCredentials($config['admin_user'], null, true, $config, $status);
        updateLimitCredentials($user, $pass, $config, $status);
        if ($auth->isLogged()) {
            $auth->logout();
            $return = setConfigurationOption($key, 'true');
            $_SESSION['user_id'] = $user;
            if ($return === true) {
                $status->addMessage(_('Limited privilege user mode enabled'), 'success');
            } else {
                $status->addMessage(_('Failed to enable limited privilege user mode'), 'danger');
            }
        }
    } elseif (isset($_POST['resetAvatar'])) {
        define("IMAGE_DIR", $_SERVER['DOCUMENT_ROOT'] . '/app/img/avatars/*.*');
        array_map('unlink', glob(IMAGE_DIR));
    }
    $config = $auth->getAuthConfig();
    $username = $config['admin_user'];
    $limited_user = $config['limited_user'] ?? '';
    $nonprivEnabled = $auth->isNonPrivileged();
    $isLoggedIn = $auth->isLogged();
    echo renderTemplate(
        "admin", compact(
            "status",
            "username",
            "limited_user",
            "isLoggedIn",
            "nonprivEnabled",
            "avatar"
        )
    );
}

/**
 * Persists a set of credentials to the filesystem
 *
 * @param string $username optional
 * @param string $password optional
 * @param string $filePath
 * @param string $role
 * @param array $config
 * @param obj $status
 * @param bool|null $nonprivenabled optional
 * @return obj
 */
function updateCredentials($username = null, $password = null, $filePath, $role, $config, $status, $nonprivenabled = null)
{
    // the file contains the password hash, so it is readable by its owner only
    if (!file_exists($filePath)) {
        $umask = umask(0077);
        $tmpauth = fopen($filePath, 'w');
        fclose($tmpauth);
        umask($umask);
    }

    $lines = file($filePath, FILE_IGNORE_NEW_LINES);
    $auth_username = $lines[0] ?? null;
    $auth_password_hash = $lines[1] ?? null;

    if ($username !== null) {
        $auth_username = $username;
        $_SESSION['user_id'] = $username;
    }

    if ($password !== null) {
        $auth_password_hash = password_hash($password, PASSWORD_BCRYPT);
    } elseif ($username !== null && is_null($auth_password_hash)) {
        $auth_password_hash = $config['admin_pass'] ?? null;
    }

    // Fallback to default username if none is set
    if (empty($auth_username)) {
        $auth_username = 'admin';
    }

    // Handle nonprivenabled bit for admin role
    if ($role === 'Admin') {
        $nonprivenabled = $nonprivenabled ?? 0;
    }

    // Write updated credentials
    if ($fhandle = fopen($filePath, 'w')) {
        chmod($filePath, 0600);
        fwrite($fhandle, $auth_username . PHP_EOL);
        fwrite($fhandle, $auth_password_hash . PHP_EOL);
        if ($role === 'Admin') {
            fwrite($fhandle, $nonprivenabled . PHP_EOL);
        }
        fclose($fhandle);
        $status->addMessage("$role credentials updated successfully");
    } else {
        $status->addMessage("Failed to update $role credentials", 'danger');
    }

    return $status;
}

/**
 * Updates admin credentials
 *
 * @param string $username optional
 * @param string $password optional
 * @param boolean $nonprivenabled optional
 * @param array $config
 * @param obj $status
 */
function updateAdminCredentials($username = null, $password = null, $nonprivenabled = null, $config, $status)
{
    if ($password !== null) {
        \RaspAP\Auth\HTTPAuth::clearDefaultLoginCount();
    }
    return updateCredentials($username, $password, RASPI_ADMIN_DETAILS, 'Admin', $config, $status, $nonprivenabled);
}

/**
 * Updates limited user credentials
 *
 * @param string $username optional
 * @param string $password optional
 * @param array $config
 * @param obj $status
 */
function updateLimitCredentials($username = null, $password = null, $config, $status)
{
    return updateCredentials($username, $password, RASPI_CONFIG . '/limited.auth', 'Limited user', $config, $status);
}
