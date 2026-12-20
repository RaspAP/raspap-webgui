<?php

require_once 'includes/config.php';

use RaspAP\Networking\Hotspot\WiFiManager;
use RaspAP\Networking\VpnConflict;

$wifi = new WiFiManager();
$wifi->getWifiInterface();

/**
 * Displays wireguard server & peer configuration
 */
function DisplayWireGuardConfig()
{
    $parseFlag = true;
    $status = new \RaspAP\Messages\StatusMessage;
    if (!RASPI_MONITOR_ENABLED) {
        $optRules     = isset($_POST['wgRules']) ? $_POST['wgRules'] : null;
        $optInterface = isset($_POST['wgInterface']) ? $_POST['wgInterface'] : null;
        $optConf      = isset($_POST['wgCnfOpt']) ? $_POST['wgCnfOpt'] : null;
        $optSrvEnable = isset($_POST['wgSrvEnable']) ? $_POST['wgSrvEnable'] : null;
        $optLogEnable = isset($_POST['wgLogEnable']) ? $_POST['wgLogEnable'] : null;
        $optKSwitch   = isset($_POST['wgKSwitch']) ? $_POST['wgKSwitch'] : null;
        // NTP outside the tunnel is on by default; DNS is off by default
        $optKSwitchNtp = (!isset($_POST['savewgsettings']) || isset($_POST['wgKSwitchNtp'])) ? 1 : null;
        $optKSwitchDns = isset($_POST['wgKSwitchDns']) ? 1 : null;
        $optKSwitchPortal = isset($_POST['wgKSwitchPortal']) ? 1 : null;
        $optKSwitchPortalAuto = ($optKSwitchPortal && isset($_POST['wgKSwitchPortalAuto'])) ? 1 : null;
        if (isset($_POST['savewgsettings']) && $optConf == 'manual' && $optSrvEnable == 1 ) {
            SaveWireGuardConfig($status);
        } elseif (isset($_POST['savewgsettings']) && $optConf == 'upload' && is_uploaded_file($_FILES["wgFile"]["tmp_name"])) {
            SaveWireGuardUpload($status, $_FILES['wgFile'], $optRules, $optKSwitch, $optInterface, $optKSwitchNtp, $optKSwitchDns, $optKSwitchPortal, $optKSwitchPortalAuto);
        } elseif (isset($_POST['savewgsettings']) && isset($_POST['wg_penabled']) ) {
            SaveWireGuardConfig($status);
        } elseif (isset($_POST['startwg'])) {
            $status->addMessage('Attempting to start WireGuard', 'info');
            exec('sudo /bin/systemctl enable wg-quick@wg0', $return);
            exec('sudo /bin/systemctl start wg-quick@wg0', $return);
            foreach ($return as $line) {
                $status->addMessage($line, 'info');
            }
        } elseif (isset($_POST['stopwg'])) {
            $status->addMessage('Attempting to stop WireGuard', 'info');
            exec('sudo /bin/systemctl stop wg-quick@wg0', $return);
            exec('sudo /bin/systemctl disable wg-quick@wg0', $return);
            foreach ($return as $line) {
                $status->addMessage($line, 'info');
            }
        }
        CheckWireGuardLog( $optLogEnable, $status );
    }

    // fetch server config
    exec('sudo cat '. RASPI_WIREGUARD_CONFIG, $return);
    $conf = ParseConfig($return, $parseFlag);

    // show the kill switch settings of the active configuration, unless the
    // user has just submitted them
    if (!isset($_POST['savewgsettings'])) {
        exec('sudo cat '. RASPI_WIREGUARD_CONFIG, $wgConfig);
        $ksSettings = getKillSwitchSettings($wgConfig);
        if ($ksSettings !== null) {
            $optKSwitch = 1;
            $optKSwitchNtp = $ksSettings['ntp'] ? 1 : null;
            $optKSwitchDns = $ksSettings['dns'] ? 1 : null;
            $optKSwitchPortal = $ksSettings['portal'] ? 1 : null;
            $optKSwitchPortalAuto = $ksSettings['portalAuto'] ? 1 : null;
        }
    }
    $wg_srvpubkey = exec('sudo cat '. RASPI_WIREGUARD_PATH .'wg-server-public.key', $return);
    $wg_srvport = ($conf['ListenPort'] ?? '') === ''
        ? getDefaultNetValue('wireguard','server','ListenPort')
        : $conf['ListenPort'];
    $wg_srvipaddress = ($conf['Address'] ?? '') === '' ? getDefaultNetValue('wireguard','server','Address') : $conf['Address'];
    $wg_srvdns = ($conf['DNS'] ?? '') === '' ? getDefaultNetValue('wireguard','server','DNS') : $conf['DNS'];
    if (is_array($wg_srvdns)) {
        $wg_srvdns = implode(', ', $wg_srvdns);
    }
    $wg_peerpubkey = exec('sudo cat '. RASPI_WIREGUARD_PATH .'wg-peer-public.key', $return);
    $wg_senabled = false;
    if (sizeof($conf) >0) {
        $wg_senabled = true;
    }

    // fetch client config
    exec('sudo cat '. RASPI_WIREGUARD_PATH.'client.conf', $preturn);
    $conf = ParseConfig($preturn, $parseFlag);
    $wg_pipaddress = ($conf['Address'] ?? '') === '' ? getDefaultNetValue('wireguard','peer','Address') : $conf['Address'];
    $wg_plistenport = ($conf['ListenPort'] ?? '') === '' ? getDefaultNetValue('wireguard','peer','ListenPort') : $conf['ListenPort'];
    $wg_pendpoint = ($conf['Endpoint'] ?? '') === '' ? getDefaultNetValue('wireguard','peer','Endpoint') : $conf['Endpoint'];
    $wg_pallowedips = ($conf['AllowedIPs'] ?? '') === '' ? getDefaultNetValue('wireguard','peer','AllowedIPs') : $conf['AllowedIPs'];
    $wg_pkeepalive = ($conf['PersistentKeepalive'] ?? '') === '' ? getDefaultNetValue('wireguard','peer','PersistentKeepalive') : $conf['PersistentKeepalive'];
    $wg_penabled = false;
    if (sizeof($conf) >0) {
        $wg_penabled = true;
    }
    $wg_psk = exec('sudo cat '. RASPI_WIREGUARD_PATH .'wg-psk.key 2>/dev/null');
    $wg_pskenabled = ($conf['PresharedKey'] ?? '') !== '';

    // fetch service status
    exec('ip link show wg0 2>/dev/null', $wgstatus, $wg_return);
    $serviceStatus = ($wg_return === 0) ? "up" : "down";
    $wg_state = ($wg_return === 0);
    // fetch uploaded file configs
    exec("sudo ls ".RASPI_WIREGUARD_PATH, $clist);
    $configs = preg_grep('/^((?!wg0).)*\.conf/', $clist);
    exec("sudo readlink ".RASPI_WIREGUARD_CONFIG." | xargs basename", $ret);
    $conf_default = empty($ret) ? "none" : $ret[0];

    // fetch wg log
    exec('sudo chmod o+r /tmp/wireguard.log');
    if (file_exists('/tmp/wireguard.log')) {
        $log = file_get_contents('/tmp/wireguard.log');
    } else {
        $log = '';
    }
    $peer_id = $peer_id ?? "1";

    // fetch available interfaces
    exec("ip -o link show | awk -F': ' '{print $2}'", $interfaces);
    sort($interfaces);

    $vpnWarning = (new VpnConflict())->getWarning();
    if ($vpnWarning !== null) {
        $status->addMessage($vpnWarning, 'warning');
    }
    addCaptivePortalMessage($status);

    echo renderTemplate(
        "wireguard", compact(
            "status",
            "wg_state",
            "serviceStatus",
            "interfaces",
            "optRules",
            "optKSwitch",
            "optKSwitchNtp",
            "optKSwitchDns",
            "optKSwitchPortal",
            "optKSwitchPortalAuto",
            "optLogEnable",
            "peer_id",
            "wg_srvpubkey",
            "wg_srvport",
            "wg_srvipaddress",
            "wg_srvdns",
            "wg_senabled",
            "wg_penabled",
            "wg_pipaddress",
            "wg_plistenport",
            "wg_peerpubkey",
            "wg_pendpoint",
            "wg_pallowedips",
            "wg_pkeepalive",
            "wg_psk",
            "wg_pskenabled",
            "configs",
            "conf_default",
            "log"
        )
    );
}

/**
 * Reads the kill switch settings from the lines of a WireGuard configuration
 *
 * @param  array $lines
 * @return array|null ntp and dns options, or null if there is no kill switch
 */
function getKillSwitchSettings(array $lines)
{
    foreach ($lines as $line) {
        if (preg_match('/^\s*PostUp\s*=.*\bwg-killswitch\.sh\s+up\b(.*)$/', $line, $match)) {
            return [
                'ntp' => (bool) preg_match('/(^|\s)--allow-ntp(\s|$)/', $match[1]),
                'dns' => (bool) preg_match('/(^|\s)--allow-dns(\s|$)/', $match[1]),
                'portal' => (bool) preg_match('/(^|\s)--allow-portal(\s|$)/', $match[1]),
                'portalAuto' => (bool) preg_match('/(^|\s)--portal-auto(\s|$)/', $match[1])
            ];
        }
        // kill switch rule of older versions, without NTP and DNS options
        if (preg_match('/^\s*PostUp\s*=\s*iptables -I OUTPUT ! -o %i .*-j REJECT/', $line)) {
            return ['ntp' => false, 'dns' => false, 'portal' => false, 'portalAuto' => false];
        }
    }
    return null;
}

/**
 * Keeps only the section headers and keys of a WireGuard configuration that
 * wg-quick and wg setconf know and that run no commands. wg-quick executes
 * the PreUp, PostUp, PreDown and PostDown hooks as root.
 *
 * Each key is parsed the way wg-quick does: the text after "#" is a comment,
 * the key is the text before the first "=" without surrounding whitespace,
 * and it is compared without case.
 *
 * @param  string $contents
 * @param  array  $removed receives the keys of the removed lines
 * @return string
 */
function sanitizeWireGuardConfig($contents, &$removed = [])
{
    $allowed = [
        '', '[interface]', '[peer]',
        // [Interface], wg-quick
        'address', 'dns', 'mtu', 'table', 'saveconfig',
        // [Interface], wg setconf
        'privatekey', 'listenport', 'fwmark',
        // [Peer], wg setconf
        'publickey', 'presharedkey', 'allowedips', 'endpoint', 'persistentkeepalive'
    ];
    $removed = [];
    $lines = explode("\n", $contents);
    foreach ($lines as $i => $line) {
        $stripped = explode('#', $line, 2)[0];
        $key = strtolower(trim(explode('=', $stripped, 2)[0], " \t\n\r\v\f"));
        if (!in_array($key, $allowed, true)) {
            $removed[] = preg_replace('/[^A-Za-z0-9\[\]]/', '', substr($key, 0, 32));
            unset($lines[$i]);
        }
    }
    return implode("\n", $lines);
}

/**
 * Checks that a value of the WireGuard form fits in one line of the
 * configuration
 *
 * @param  string $value
 * @return boolean
 */
function isWireGuardValue($value)
{
    return is_string($value) && !preg_match('/[\x00-\x1f\x7f#]/', $value);
}

/**
 * Validates uploaded .conf file, adds iptables post-up and
 * post-down rules.
 *
 * @param  object $status
 * @param  object $file
 * @param  boolean $optRules
 * @param  boolean $optKSwitch
 * @param  string $optInterface
 * @param  boolean $optKSwitchNtp kill switch lets NTP pass outside the tunnel
 * @param  boolean $optKSwitchDns kill switch lets DNS to the uplink resolvers pass outside the tunnel
 * @param  boolean $optKSwitchPortal AP clients can log in to a captive portal of the uplink
 * @param  boolean $optKSwitchPortalAuto portal mode starts without a click of the user
 * @return object $status
 */
function SaveWireGuardUpload($status, $file, $optRules, $optKSwitch, $optInterface, $optKSwitchNtp = 1, $optKSwitchDns = null, $optKSwitchPortal = null, $optKSwitchPortalAuto = null)
{
    define('KB', 1024);
    $tmp_destdir = '/tmp/';
    $auth_flag = 0;

    try {
        // If undefined or multiple files, treat as invalid
        if (!isset($file['error']) || is_array($file['error'])) {
            throw new RuntimeException('Invalid parameters');
        }

        $upload = \RaspAP\Uploader\FileUpload::factory('wg',$tmp_destdir);
        $upload->set_max_file_size(64*KB);
        $upload->set_allowed_mime_types(array('text/plain'));
        $upload->file($file);

        $validation = new validation;
        $upload->callbacks($validation, array('check_name_length'));
        $results = $upload->upload();

        if (!empty($results['errors'])) {
            throw new RuntimeException($results['errors'][0]);
        }

        // Valid upload, get file contents
        $tmp_wgconfig = $results['full_path'];
        $tmp_contents = file_get_contents($tmp_wgconfig);
        if ($tmp_contents === false || strpos($tmp_contents, "\0") !== false) {
            unlink($tmp_wgconfig);
            throw new RuntimeException('Invalid WireGuard configuration');
        }

        // wg-quick runs PreUp, PostUp, PreDown and PostDown as root, so keep
        // only the keys it knows that are no commands
        $tmp_contents = sanitizeWireGuardConfig($tmp_contents, $removed);
        if (count($removed) > 0) {
            file_put_contents($tmp_wgconfig, $tmp_contents);
            $status->addMessage('Removed from WireGuard configuration: '.implode(', ', array_unique($removed)), 'warning');
        }

        // Set rules from default config
        if (isset($optRules)) {
            $rules[] = 'PostUp = '.getDefaultNetValue('wireguard','server','PostUp');
            $rules[] = 'PostDown = '.getDefaultNetValue('wireguard','server','PostDown');
            // "ap" makes wg-forward.sh use the AP interface of the time the
            // tunnel starts, so the rules follow a later change of the AP
            $fwdIface = ($optInterface === null || $optInterface === ($_SESSION['ap_interface'] ?? null)) ? 'ap' : $optInterface;
            if (!preg_match('/^[A-Za-z0-9_.-]{1,15}$/', $fwdIface)) {
                $fwdIface = 'ap';
            }
            $rules = preg_replace('/%a/m', $fwdIface, $rules);
            // defaults.json of an older version, with inline iptables rules
            $rules = preg_replace('/wlan0/m', $fwdIface === 'ap' ? ($_SESSION['ap_interface'] ?? 'wlan0') : $fwdIface, $rules);
        }
        if (isset($optKSwitch)) {
            // wg-killswitch.sh finds the current AP subnet when the tunnel
            // starts, so the configuration does not contain it
            $ksOptions = [];
            if (!empty($optKSwitchNtp)) {
                $ksOptions[] = '--allow-ntp';
            }
            if (!empty($optKSwitchDns)) {
                $ksOptions[] = '--allow-dns';
            }
            if (!empty($optKSwitchPortal)) {
                $ksOptions[] = '--allow-portal';
                if (!empty($optKSwitchPortalAuto)) {
                    $ksOptions[] = '--portal-auto';
                }
            }

            $rules[] = 'PostUp = '.getDefaultNetValue('wireguard','server','PostUpEx');
            $rules[] = 'PreDown = '.getDefaultNetValue('wireguard','server','PreDown');
            // defaults.json of an older version, with the AP subnet as %s
            $rules = preg_replace('/\s*%s/m', '', $rules);
            $rules = preg_replace('/\s*%o/m', $ksOptions ? ' '.implode(' ', $ksOptions) : '', $rules);
        }
        if ((isset($rules) && count($rules) > 0)) {
            $rules[] = '';
            $rules = join(PHP_EOL, $rules);
            $tmp_contents = preg_replace('/^\s*$/ms', $rules, $tmp_contents, 1);
            file_put_contents($tmp_wgconfig, $tmp_contents);
            $status->addMessage('iptables rules added to WireGuard configuration', 'info');
        }

        // Sanitize, move processed file from /tmp and create symlink
        $stem = preg_replace('/[^A-Za-z0-9\-_]/', '_', pathinfo($file['name'], PATHINFO_FILENAME));
        $client_wg = RASPI_WIREGUARD_PATH.$stem.'.conf';
        chmod($tmp_wgconfig, 0644);
        system("sudo mv ".escapeshellarg($tmp_wgconfig)." ".escapeshellarg($client_wg), $return);
        system("sudo rm ".RASPI_WIREGUARD_CONFIG, $return);
        system("sudo ln -s ".escapeshellarg($client_wg)." ".RASPI_WIREGUARD_CONFIG, $return);

        if ($return ==0) {
            $status->addMessage('WireGuard configuration uploaded successfully', 'info');
        } else {
            $status->addMessage('Unable to save WireGuard configuration', 'danger');
        }
        return $status;

    } catch (RuntimeException $e) {
        $status->addMessage($e->getMessage(), 'danger');
        return $status;
    }
}

/**
 * Validate user input, save wireguard configuration
 *
 * @param object $status
 * @return boolean
 */
function SaveWireGuardConfig($status)
{
    // Set defaults
    $good_input = true;
    $peer_id = 1;
    // Each value becomes one line of a configuration that wg-quick runs as
    // root, so no value may start a new line with a key like PostUp
    $fields = ['wg_srvipaddress', 'wg_srvport', 'wg_srvdns', 'wg-peer', 'wg_pallowedips',
        'wg_pkeepalive', 'wg_pipaddress', 'wg_plistenport', 'wg-server', 'wg_pendpoint'];
    foreach ($fields as $field) {
        if (isset($_POST[$field]) && !isWireGuardValue($_POST[$field])) {
            $status->addMessage('Invalid value for '.$field, 'danger');
            return false;
        }
    }
    foreach (['wg-peer', 'wg-server'] as $field) {
        if (isset($_POST[$field]) && $_POST[$field] !== '' && !isWireGuardKey($_POST[$field])) {
            $status->addMessage('Invalid value for public key', 'danger');
            $good_input = false;
        }
    }
    // Validate server input
    if ($_POST['wgSrvEnable'] == 1) {
        if (isset($_POST['wg_srvport'])) {
            if (strlen($_POST['wg_srvport']) > 5 || !is_numeric($_POST['wg_srvport'])) {
                $status->addMessage('Invalid value for server local port', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_plistenport'])) {
            if (strlen($_POST['wg_plistenport']) > 5 || !is_numeric($_POST['wg_plistenport'])) {
                $status->addMessage('Invalid value for peer local port', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_srvipaddress'])) {
            if (!validateCidr($_POST['wg_srvipaddress'])) {
                $status->addMessage('Invalid value for server IP address', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_srvdns'])) {
            if (!filter_var($_POST['wg_srvdns'],FILTER_VALIDATE_IP)) {
                $status->addMessage('Invalid value for DNS', 'danger');
                $good_input = false;
            }
        }
    }
    // Validate peer input
    if ($_POST['wg_penabled'] == 1) {
        if (isset($_POST['wg_pipaddress'])) {
            if (!validateCidr($_POST['wg_pipaddress'])) {
                $status->addMessage('Invalid value for peer IP address', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_pendpoint']) && strlen(trim($_POST['wg_pendpoint']) >0 )) {
            $wg_pendpoint_seg = substr($_POST['wg_pendpoint'],0,strpos($_POST['wg_pendpoint'],':'));
            $host_port = explode(':', $wg_pendpoint_seg);
            $hostname = $host_port[0];
            if (!filter_var($hostname, FILTER_VALIDATE_IP) &&
                !filter_var($hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                $status->addMessage('Invalid value for endpoint address', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_pallowedips']) && strlen(trim($_POST['wg_pallowedips']) >0)) {
            if (!validateCidr($_POST['wg_pallowedips'])) {
                $status->addMessage('Invalid value for allowed IPs', 'danger');
                $good_input = false;
            }
        }
        if (isset($_POST['wg_pkeepalive']) && strlen(trim($_POST['wg_pkeepalive']) >0 )) {
            if (strlen($_POST['wg_pkeepalive']) > 4 || !is_numeric($_POST['wg_pkeepalive'])) {
                $status->addMessage('Invalid value for persistent keepalive', 'danger');
                $good_input = false;
            }
        }
    }

    // Pre-shared key, written to both sides of the tunnel
    $wg_psk = '';
    $wg_pskenabled = ($_POST['wg_penabled'] ?? '') == 1 && ($_POST['wg_pskenabled'] ?? '') == 1;
    if ($good_input && $wg_pskenabled) {
        $wg_psk = getWireGuardPsk();
        if ($wg_psk === '') {
            $status->addMessage('Unable to generate a pre-shared key', 'danger');
            $good_input = false;
        }
    }

    // Save settings
    if ($good_input) {
        // /tmp/wgdata holds private keys and the pre-shared key
        $umask = umask(077);
        @unlink('/tmp/wgdata');
        // server (wg0.conf)
        if ($_POST['wgSrvEnable'] == 1) {
            // fetch server private key from filesytem
            $wg_srvprivkey = exec('sudo cat '. RASPI_WIREGUARD_PATH .'wg-server-private.key', $return);
            $config[] = '[Interface]';
            $config[] = 'Address = '.$_POST['wg_srvipaddress'];
            $config[] = 'ListenPort = '.$_POST['wg_srvport'];
            $config[] = 'DNS = '.$_POST['wg_srvdns'];
            $config[] = 'PrivateKey = '.$wg_srvprivkey;
            // wg-quick does not replace %a. "ap" makes wg-forward.sh use the
            // AP interface of the time the tunnel starts.
            $config[] = 'PostUp = '.str_replace('%a', 'ap', getDefaultNetValue('wireguard','server','PostUp'));
            $config[] = 'PostDown = '.str_replace('%a', 'ap', getDefaultNetValue('wireguard','server','PostDown'));
            $config[] = '';
            $config[] = '[Peer]';
            $config[] = 'PublicKey = '.$_POST['wg-peer'];
            if ($wg_psk !== '') {
                $config[] = 'PresharedKey = '.$wg_psk;
            }
            $config[] = 'AllowedIPs = '.$_POST['wg_pallowedips'];
            if ($_POST['wg_pkeepalive'] !== '') {
                $config[] = 'PersistentKeepalive = '.trim($_POST['wg_pkeepalive']);
            }
            $config[] = '';
            $config = join(PHP_EOL, $config);

            file_put_contents("/tmp/wgdata", $config);
            system('sudo cp /tmp/wgdata '.RASPI_WIREGUARD_CONFIG, $return);
        } else {
            # remove selected conf + keys
            system('sudo rm '. RASPI_WIREGUARD_PATH .'wg-server-private.key', $return);
            system('sudo rm '. RASPI_WIREGUARD_PATH .'wg-server-public.key', $return);
            system('sudo rm '. RASPI_WIREGUARD_CONFIG, $return);
        }
        // client1 (client.conf)
        if ($_POST['wg_penabled'] == 1) {
            // fetch peer private key from filesystem 
            $wg_peerprivkey = exec('sudo cat '. RASPI_WIREGUARD_PATH .'wg-peer-private.key', $return);
            $config = [];
            $config[] = '[Interface]';
            $config[] = 'Address = '.trim($_POST['wg_pipaddress']);
            $config[] = 'PrivateKey = '.$wg_peerprivkey;
            $config[] = 'ListenPort = '.$_POST['wg_plistenport'];
            $config[] = '';
            $config[] = '[Peer]';
            $config[] = 'PublicKey = '.$_POST['wg-server'];
            if ($wg_psk !== '') {
                $config[] = 'PresharedKey = '.$wg_psk;
            }
            $config[] = 'AllowedIPs = '.$_POST['wg_pallowedips'];
            $config[] = 'Endpoint = '.$_POST['wg_pendpoint'];
            if ($_POST['wg_pkeepalive'] !== '') {
                $config[] = 'PersistentKeepalive = '.trim($_POST['wg_pkeepalive']);
            }
            $config[] = '';
            $config = join(PHP_EOL, $config);
            file_put_contents("/tmp/wgdata", $config);
            system('sudo cp /tmp/wgdata '.RASPI_WIREGUARD_PATH.'client.conf', $return);
        } else {
            # remove selected conf + keys
            system('sudo rm '. RASPI_WIREGUARD_PATH .'wg-peer-private.key', $return);
            system('sudo rm '. RASPI_WIREGUARD_PATH .'wg-peer-public.key', $return);
            system('sudo rm '. RASPI_WIREGUARD_PATH.'client.conf', $return);
        }
        if (!$wg_pskenabled) {
            exec('sudo rm '. RASPI_WIREGUARD_PATH .'wg-psk.key 2>/dev/null');
        }
        @unlink('/tmp/wgdata');
        umask($umask);

        foreach ($return as $line) {
            $status->addMessage($line, 'info');
        }
        if ($return == 0) {
            $status->addMessage('WireGuard configuration updated successfully', 'success');
        } else {
            $status->addMessage('WireGuard configuration failed to be updated', 'danger');
        }
    }
}

/**
 * Returns the WireGuard pre-shared key, generating one if none exists
 *
 * @return string the base64 key, or an empty string on failure
 */
function getWireGuardPsk()
{
    $keyfile = RASPI_WIREGUARD_PATH .'wg-psk.key';
    $psk = trim((string)exec('sudo cat '. $keyfile .' 2>/dev/null'));
    if (!isWireGuardKey($psk)) {
        $psk_tmp = '/tmp/wg-psk.key';
        $umask = umask(077);
        exec('wg genpsk > '. $psk_tmp, $return, $rc);
        umask($umask);
        $psk = ($rc === 0) ? trim((string)file_get_contents($psk_tmp)) : '';
        exec('sudo mv '. $psk_tmp .' '. $keyfile, $return, $rc);
        if ($rc !== 0) {
            @unlink($psk_tmp);
            $psk = '';
        }
    }
    return isWireGuardKey($psk) ? $psk : '';
}

/**
 * Tells whether a value is a base64 encoded 32 byte WireGuard key
 *
 * @param  string $value
 * @return boolean
 */
function isWireGuardKey($value)
{
    return (bool)preg_match('/^[A-Za-z0-9+\/]{42}[AEIMQUYcgkosw048]=$/D', $value);
}

/**
 *
 * @return object $status
 */
function CheckWireGuardLog( $opt, $status )
{
   // handle log option
    if ( $opt == "1") {
        exec("sudo journalctl --identifier wg-quick > /tmp/wireguard.log");
        $status->addMessage('WireGuard debug log updated', 'success');
    }
    return $status;
}

