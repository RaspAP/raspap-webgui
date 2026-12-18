<?php

require_once 'config.php';

use RaspAP\Networking\Hotspot\DhcpcdManager;
use RaspAP\Networking\Hotspot\DnsmasqManager;
use RaspAP\Networking\Hotspot\WiFiManager;
use RaspAP\Messages\StatusMessage;

/**
 * Displays DHCP configuration
 */
function DisplayDHCPConfig()
{
    $status = new StatusMessage();
    $dhcpcd = new DhcpcdManager();
    $wifi = new WiFiManager();
    $wifi->getWifiInterface();

    if (!RASPI_MONITOR_ENABLED) {
        if (isset($_POST['savedhcpdsettings'])) {
            saveDHCPConfig($status);
        }
    }

    exec("ip -o link show | awk -F': ' '{print $2}'", $ifaces);

    // data for general tab
    $interface_configs = [];
    foreach ($ifaces as $iface) {
        $interface_configs[$iface] = $dhcpcd->getInterfaceConfig($iface);
    }

    exec('pidof dnsmasq | wc -l', $dnsmasq);
    $dnsmasq_state = ($dnsmasq[0] > 0);

    // handle service control actions
    if (!RASPI_MONITOR_ENABLED) {
        if (isset($_POST['startdhcpd'])) {
            if ($dnsmasq_state) {
                $status->addMessage('dnsmasq already running', 'info');
            } else {
                exec('sudo /bin/systemctl start dnsmasq.service', $dnsmasq, $return);
                if ($return == 0) {
                    $status->addMessage('Successfully started dnsmasq', 'success');
                    $dnsmasq_state = true;
                } else {
                    $status->addMessage('Failed to start dnsmasq', 'danger');
                }
            }
        } elseif (isset($_POST['restartdhcpd'])) {
            if ($dnsmasq_state) {
                exec('sudo /bin/systemctl restart dnsmasq.service', $dnsmasq, $return);
                if ($return == 0) {
                    $status->addMessage('Successfully restarted dnsmasq', 'success');
                    $dnsmasq_state = false;
                } else {
                    $status->addMessage('Failed to restart dnsmasq', 'danger');
                }
            } else {
                $status->addMessage('dnsmasq already stopped', 'info');
            }
        } elseif (isset($_POST['stopdhcpd'])) {
            if ($dnsmasq_state) {
                exec('sudo /bin/systemctl stop dnsmasq.service', $dnsmasq, $return);
                if ($return == 0) {
                    $status->addMessage('Successfully stopped dnsmasq', 'success');
                    $dnsmasq_state = false;
                } else {
                    $status->addMessage('Failed to stop dnsmasq', 'danger');
                }
            } else {
                $status->addMessage('dnsmasq already stopped', 'info');
            }
        }
    }
    
    $ap_iface = $_SESSION['ap_interface'];
    $initial_iface = isset($_POST['interface']) ? $_POST['interface'] : $ap_iface;
    $serviceStatus = $dnsmasq_state ? "up" : "down";
    exec('cat '. RASPI_DNSMASQ_PREFIX.'raspap.conf', $return);
    $log_dhcp = (preg_grep('/log-dhcp/', $return));
    $log_queries = (preg_grep('/log-queries/', $return));
    $log_queries_extra = (preg_grep('/^\s*log-queries\s*=\s*extra\b/', $return));
    $disable_dns = (preg_grep('/^\s*port\s*=\s*0\s*$/', $return));
    $conf = ParseConfig($return);
    exec('cat '. RASPI_DNSMASQ_PREFIX.$ap_iface.'.conf', $return);
    $conf = array_merge(ParseConfig($return));
    $hosts = (array)($conf['dhcp-host'] ?? []);
    $upstreamServers = (array)($conf['server'] ?? []);
    $interfaces = [];
    foreach ($ifaces as $iface) {
        $ifaceServices = [];
        if ($iface === $_SESSION['ap_interface']) {
            $ifaceServices[] = 'AP';
        }
        if ($iface === $_SESSION['wifi_client_interface']) {
            $ifaceServices[] = 'Client';
        }
        $label = !empty($ifaceServices) ? $iface . ' (' . implode(', ', $ifaceServices) . ')' : $iface;
        $interfaces[$iface] = $label;
    }
    exec('cat ' . RASPI_DNSMASQ_LEASES, $leases);

    count($log_dhcp) > 0 ? $conf['log-dhcp'] = true : false ;
    count($log_queries) > 0 ? $conf['log-queries'] = true : false ;
    count($log_queries_extra) > 0 ? $conf['log-queries-extra'] = true : false ;
    count($disable_dns) > 0 ? $conf['disable-dns'] = true : false ;

    exec('sudo /bin/chmod o+r '.RASPI_DHCPCD_LOG);
    $logdata = getLogLimited(RASPI_DHCPCD_LOG);

    echo renderTemplate(
        "dhcp", compact(
            "status",
            "serviceStatus",
            "interface_configs",
            "dnsmasq_state",
            "initial_iface",
            "conf",
            "hosts",
            "upstreamServers",
            "interfaces",
            "leases",
            "logdata"
        )
    );
}

/**
 * Saves a DHCP configuration
 *
 * @return object $status
 */
function saveDHCPConfig($status)
{
    $dhcpcd = new DhcpcdManager();
    $dnsmasq = new DnsmasqManager();
    $iface = $_POST['interface'] ?? '';

    if (!is_string($iface) || !preg_match('/^[a-zA-Z0-9_.-]{1,15}$/', $iface)) {
        $status->addMessage(_('Invalid interface name.'), 'danger');
        return false;
    }

    // Always save dhcpcd static IP config
    $errors = $dhcpcd->validate($_POST);
    if (empty($errors)) {
        $dhcp_cfg = $dhcpcd->buildConfigEx($iface, $_POST, $status);
        $dhcpcd->saveConfig($dhcp_cfg, $iface, $status);
    } else {
        foreach ($errors as $error) {
            $status->addMessage($error, 'danger');
        }
    }

    // dnsmasq: remove if DHCP was previously enabled but now disabled
    if (!isset($_POST['dhcp-iface']) && file_exists(RASPI_DNSMASQ_PREFIX.$iface.'.conf')) {
        $dnsmasq->remove($iface, $status);
    } elseif (($_POST['dhcp-iface'] ?? '') == "1" || isset($_POST['mac'])) {
        $errors = $dnsmasq->validate($_POST);
        if (empty($errors)) {
            $config = $dnsmasq->buildConfigEx($iface, $_POST);
            try {
                $dnsmasq->saveConfig($config, $iface);
            } catch (\RuntimeException $e) {
                $status->addMessage($e->getMessage(), 'danger');
            }
            $config = $dnsmasq->buildDefault($_POST);
            try {
                $dnsmasq->saveConfigDefault($config);
            } catch (\RuntimeException $e) {
                $status->addMessage($e->getMessage(), 'danger');
            }
        } else {
            foreach ($errors as $error) {
                $status->addMessage($error, 'danger');
            }
        }
    }
    return true;
}

