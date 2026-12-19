<?php require_once 'session.php'; ?>
<?php
/* Functions for Networking */

/**
 * Get a human readable data size string from a number of bytes.
 *
 * @param  long $numbytes  The number of bytes.
 * @param  int  $precision The number of numbers to round to after the dot/comma.
 * @return string Data size in units: PB, TB, GB, MB or KB otherwise an empty string.
 */
function getHumanReadableDatasize($numbytes, $precision = 2)
{
    $humanDatasize = '';
    $kib = 1024;
    $mib = $kib * 1024;
    $gib = $mib * 1024;
    $tib = $gib * 1024;
    $pib = $tib * 1024;
    if ($numbytes >= $pib) {
        $humanDatasize = ' ('.round($numbytes / $pib, $precision).' PB)';
    } elseif ($numbytes >= $tib) {
        $humanDatasize = ' ('.round($numbytes / $tib, $precision).' TB)';
    } elseif ($numbytes >= $gib) {
        $humanDatasize = ' ('.round($numbytes / $gib, $precision).' GB)';
    } elseif ($numbytes >= $mib) {
        $humanDatasize = ' ('.round($numbytes / $mib, $precision).' MB)';
    } elseif ($numbytes >= $kib) {
        $humanDatasize = ' ('.round($numbytes / $kib, $precision).' KB)';
    }

    return $humanDatasize;
}

/**
 * Converts a netmask to CIDR notation string
 *
 * @param string $mask
 * @return string
 */
function mask2cidr($mask)
{
    $long = ip2long($mask);
    $base = ip2long('255.255.255.255');
    return 32-log(($long ^ $base)+1, 2);
}

/**
 * Converts a CIDR notation string to a netmask
 *
 * @param string $cidr
 * @return string
 */
function cidr2mask($cidr)
{
    $ipParts = explode('/', $cidr);
    $ip = $ipParts[0];
    $prefixLength = $ipParts[1] ?? null;

    $ipLong = ip2long($ip);
    $netmaskLong = bindec(str_pad(str_repeat('1', $prefixLength), 32, '0'));
    $netmask = long2ip(intval($netmaskLong));

    return $netmask;
}

/**
 * Returns a default (fallback) value for the selected service, interface & setting
 * from /etc/raspap/networking/defaults.json
 *
 * Interfaces with a predictable name based on the MAC address (enx<mac>,
 * wlx<mac>) use the defaults of their prefix when they have no own entry.
 *
 * @param string $svc
 * @param string $iface
 * @return string $value
 */
function getDefaultNetValue($svc,$iface,$key)
{
    $json = json_decode(file_get_contents(RASPI_CONFIG_NETWORK), true);
    if ($json === null) {
        return false;
    }
    if (!isset($json[$svc][$iface]) && preg_match('/^(enx|wlx)[0-9a-fA-F]{12}$/', (string)$iface)) {
        $iface = substr($iface, 0, 3);
    }
    return $json[$svc][$iface][$key][0] ?? null;
}

/**
 * Returns default options for the specified service
 *
 * @param string $svc
 * @param string $key
 * @return object $json
 */
function getDefaultNetOpts($svc,$key)
{
    $json = json_decode(file_get_contents(RASPI_CONFIG_NETWORK), true);
    if ($json === null) {
        return false;
    } else {
        return $json[$svc][$key];
    }
}

/**
 * Returns a value for the specified VPN provider
 *
 * @param numeric $id
 * @param string $key
 * @return object $json
 */
function getProviderValue($id, $key)
{
    $obj = json_decode(file_get_contents(RASPI_CONFIG_PROVIDERS), true);
    if (!isset($obj['providers']) || !is_array($obj['providers'])) {
        return false;
    }
    if ($id === null || !is_numeric($id)) {
        return false;
    }
    $id--;
    if (!isset($obj['providers'][$id]) || !is_array($obj['providers'][$id])) {
        return false;
    }
    return $obj['providers'][$id][$key] ?? false;
}

/* Functions to write ini files */

/**
 * Writes a configuration to an .ini file
 *
 * @param array $array
 * @param string $file
 * @return boolean
 */
function write_php_ini($array, $file)
{
    $res = array();
    foreach ($array as $key => $val) {
        if (is_array($val)) {
            $res[] = "[$key]";
            foreach ($val as $skey => $sval) {
                $res[] = "$skey = $sval";
            }
        } else {
            $res[] = "$key = $val";
        }
    }
    if (safefilerewrite($file, implode(PHP_EOL, $res))) {
        return true;
    } else {
        return false;
    }
}

/**
 * Writes to a file without conflicts
 *
 * @param string $fileName
 * @param string $dataToSave
 * @return boolean
 */
function safefilerewrite($fileName, $dataToSave)
{
    if ($fp = fopen($fileName, 'w')) {
        $startTime = microtime(true);
        do {
            $canWrite = flock($fp, LOCK_EX);
            // If lock not obtained sleep for 0 - 100 milliseconds, to avoid collision and CPU load
            if (!$canWrite) {
                usleep(round(rand(0, 100)*1000));
            }
        } while ((!$canWrite)and((microtime(true)-$startTime) < 5));

        //file was locked so now we can store information
        if ($canWrite) {
            fwrite($fp, $dataToSave.PHP_EOL);
            flock($fp, LOCK_UN);
        }
        fclose($fp);
        return true;
    } else {
        return false;
    }
}

/**
 * Prepends data to a file if not exists
 *
 * @param string $filename
 * @param string $dataToSave
 * @return boolean
 */
function file_prepend_data($filename, $dataToSave)
{
    $context = stream_context_create();
    $file = fopen($filename, 'r', 1, $context);
    $file_data = readfile($file);

    if (!preg_match('/^'.$dataToSave.'/', $file_data)) {
        $tmp_file = tempnam(sys_get_temp_dir(), 'php_prepend_');
        file_put_contents($tmp_file, $dataToSave);
        file_put_contents($tmp_file, $file, FILE_APPEND);
        fclose($file);
        unlink($filename);
        rename($tmp_file, $filename);
        return true;
    } else {
        return false;
    }
}

/**
 * Fetches a meta value from a file
 *
 * @param string $filename
 * @param string $pattern
 * @return string
 */
function file_get_meta($filename, $pattern)
{
    if(file_exists($filename)) {
        $context = stream_context_create();
        $file_data = file_get_contents($filename, false, $context);
        preg_match('/^'.$pattern.'/', $file_data, $matched);
        return $matched[1];
    } else {
        return false;
    }
}

/**
 * Callback function for array_filter
 *
 * @param string $var
 * @return filtered value
 */
function filter_comments($var)
{
    return $var[0] != '#';
}

/**
 * Test whether array is associative
 */
function isAssoc($arr)
{
    return array_keys($arr) !== range(0, count($arr) - 1);
}

/**
 * Display a selector field for a form. Arguments are:
 *
 * @param string $name:     Field name
 * @param array  $options:  Array of options
 * @param string $selected: Selected option (optional)
 * @param string $id:       $options is an associative array this should be the key
 * @param string $event:    onChange event (optional)
 * @param string $disabled  (optional)
 * @param string $addclass  additonal classes for select (optional)
 * @param string $placehold placeholder text (optional)
 */
function SelectorOptions($name, $options, $selected = null, $id = null, $event = null, $disabled = null, $addclass = null, $placehold = null)
{
    echo '<select class="form-select ' .$addclass.'" name="'.htmlspecialchars($name, ENT_QUOTES).'"';
    if (isset($id)) {
        echo ' id="' . htmlspecialchars($id, ENT_QUOTES) .'"';
    }
    if (isset($event)) {
        echo ' onChange="' . htmlspecialchars($event, ENT_QUOTES).'()"';
    }
    echo '>' , PHP_EOL;
    if (isset($placehold)) {
        echo '<option disabled selected>'.htmlspecialchars($placehold, ENT_QUOTES).'</option>'.PHP_EOL;
    }
    foreach ($options as $opt => $label) {
        $select = '';
        $key = isAssoc($options) ? $opt : $label;
        if ($key == $selected) {
            $select = ' selected="selected"';
        }
        if ($key == $disabled) {
            $disabled = ' disabled';
        }
        echo '<option value="'.htmlspecialchars($key, ENT_QUOTES).'"'.$select.$disabled.'>'.
            htmlspecialchars($label, ENT_QUOTES).'</option>' , PHP_EOL;
    }

    echo '</select>' , PHP_EOL;
}

/**
 *
 * @param  string $input
 * @param  string $string
 * @param  int    $offset
 * @param  string $separator
 * @return $string
 */
function GetDistString($input, $string, $offset, $separator)
{
    $string = substr($input, strpos($input, $string)+$offset, strpos(substr($input, strpos($input, $string)+$offset), $separator));
    return $string;
}

/**
 * Parses a configuration file
 * Options and values are mapped with "=" characters
 * Optional $wg flag is used for parsing WireGuard .conf files
 * @param  array   $arrConfig
 * @param  boolean $wg
 * @return $config
 */
function ParseConfig($arrConfig, $wg = false)
{
    $config = array();
    foreach ($arrConfig as $line) {
        $line = trim($line);
        if ($line == "" || $line[0] == "#") {
            if ($wg) {
                $config[$option] = null;
                continue;
            } else {
                continue;
            }
        }

        if (strpos($line, "=") !== false) {
            list($option, $value) = array_map("trim", explode("=", $line, 2));
        } else {
            $option = $line;
            $value = "";
        }
        if (empty($config[$option])) {
            $config[$option] = $value ?: true;
        } else {
            if (!is_array($config[$option])) {
                $config[$option] = [ $config[$option] ];
            }
            $config[$option][] = $value;
        }
    }
    return $config;
}

/**
 * Fetches DHCP configuration for an interface, returned as JSON data
 *
 * @param  string $interface
 * @return json $jsonData
 */
function getNetConfig($interface)
{
    $URI = $_SERVER['REQUEST_SCHEME'].'://' .'localhost'. dirname($_SERVER['SCRIPT_NAME']) .'/ajax/networking/get_netcfg.php?iface='.$interface;
    $jsonData = file_get_contents($URI, true);
    return $jsonData;
}

/**
 *
 * @param  string $freq
 * @return $channel
 */
function ConvertToChannel($freq)
{
    if ($freq >= 2412 && $freq <= 2484) {
        $channel = ($freq - 2407)/5;
    } elseif ($freq >= 4915 && $freq <= 4980) {
        $channel = ($freq - 4910)/5 + 182;
    } elseif ($freq >= 5035 && $freq <= 5865) {
        $channel = ($freq - 5030)/5 + 6;
    } else {
        $channel = -1;
    }
    if ($channel >= 1 && $channel <= 196) {
        return $channel;
    } else {
        return 'Invalid Channel';
    }
}

/**
 * Converts WPA security string to readable format
 *
 * @param  string $security
 * @return string
 */
function ConvertToSecurity($security)
{
    $options = array();
    preg_match_all('/\[([^\]]+)\]/s', $security, $matches);
    foreach ($matches[1] as $match) {
        if (preg_match('/^(WPA\d?)/', $match, $protocol_match)) {
            $protocol = $protocol_match[1];
            $matchArr = explode('-', $match);
            if (count($matchArr) > 2) {
                $options[] = htmlspecialchars($protocol . ' ('. $matchArr[2] .')', ENT_QUOTES);
            } else {
                $options[] = htmlspecialchars($protocol, ENT_QUOTES);
            }
        }
    }

    if (count($options) === 0) {
        // This could also be WEP but wpa_supplicant doesn't have a way to determine
        // this.
        // And you shouldn't be using WEP these days anyway.
        return 'Open';
    } else {
        return implode(' / ', $options);
    }
}

/**
 * Renders a simple PHP template
 */
function renderTemplate($name, $__template_data = [], $pluginName = null)
{
    if (is_string($pluginName)) {
        $file = realpath(dirname(__FILE__) . "/../plugins/$pluginName/templates/$name.php");
    } else {
        $file = realpath(dirname(__FILE__) . "/../templates/$name.php");
    }
    if (!file_exists($file)) {
        return "template $name ($file) not found";
    }

    if (is_array($__template_data)) {
        extract($__template_data);
    }

    ob_start();
    include $file;
    return ob_get_clean();
}

function expandCacheKey($key)
{
    return RASPI_CACHE_PATH . "/" . $key;
}

function hasCache($key)
{
    $cacheKey = expandCacheKey($key);
    return file_exists($cacheKey);
}

function readCache($key)
{
    $cacheKey = expandCacheKey($key);
    if (!file_exists($cacheKey)) {
        return null;
    }
    return file_get_contents($cacheKey);
}

function writeCache($key, $data)
{
    if (!file_exists(RASPI_CACHE_PATH)) {
        mkdir(RASPI_CACHE_PATH, 0777, true);
        $cacheKey = expandCacheKey($key);
        file_put_contents($cacheKey, $data);
    }
}

function deleteCache($key)
{
    if (hasCache($key)) {
        $cacheKey = expandCacheKey($key);
        unlink($cacheKey);
    }
}

function cache($key, $callback)
{
    if (hasCache($key)) {
        return readCache($key);
    } else {
        $data = $callback();
        writeCache($key, $data);
        return $data;
    }
}

// insspired by
// http://markushedlund.com/dev/php-escapeshellarg-with-unicodeutf-8-support
function mb_escapeshellarg($arg)
{
    $isWindows = strtolower(substr(PHP_OS, 0, 3)) === 'win';
    if ($isWindows) {
        return '"' . str_replace(array('"', '%'), '', $arg) . '"';
    } else {
        return "'" . str_replace("'", "'\\''", $arg) . "'";
    }
}

function safeOutputValue($def, $arr)
{
    if (array_key_exists($def, $arr)) {
        echo htmlspecialchars($arr[$def], ENT_QUOTES);
    }
}

function dnsServers()
{
    $data = json_decode(file_get_contents("./config/dns-servers.json"));
    return (array) $data;
}

function blocklistProviders()
{
    $raw = json_decode(file_get_contents("./config/blocklists.json"), true);
    $result = [];

    foreach ($raw as $group => $entries) {
        $result[$group] = array_keys($entries);
    }
    return $result;
}

function optionsForSelect($options)
{
    $html = "";
    foreach ($options as $key => $value) {
        // optgroup
        if (is_array($value)) {
            $html .= "<optgroup label=\"$key\">";
            $html .= optionsForSelect($value);
            $html .= "</optgroup>";
        }
        // option
        else {
            $key = is_int($key) ? $value : $key;
            $html .= "<option value=\"$value\">$key</option>";
        }
    }
    return $html;
}

function blocklistUpdated($file)
{
    $blocklist = RASPI_CONFIG.'/adblock/'.$file;
    if (file_exists($blocklist)) {
        $lastModified = date ("F d Y H:i:s.", filemtime($blocklist));
        $lastModified = formatDateAgo($lastModified);
        return $lastModified;
    } else {
        return 'Never';
    }
}

function formatDateAgo($datetime, $full = false)
{
    $now = new DateTime;
    $ago = new DateTime($datetime);
    $diff = $now->diff($ago);

    $diff->w = floor($diff->d / 7);
    $diff->d -= $diff->w * 7;

    $string = array(
        'y' => 'year',
        'm' => 'month',
        'w' => 'week',
        'd' => 'day',
        'h' => 'hour',
        'i' => 'minute',
        's' => 'second',
    );
    foreach ($string as $k => &$v) {
        if ($diff->$k) {
            $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
        } else {
            unset($string[$k]);
        }
    }
    if (!$full) $string = array_slice($string, 0, 1);
    return $string ? implode(', ', $string) . ' ago' : 'just now';
}

function initializeApp()
{
    $_SESSION["theme"] = getThemeOpt();
    $_SESSION["bridgedEnabled"] = getBridgedState();
    $_SESSION["providerID"] = getProviderID();
}

function getThemeOpt()
{
    if (!isset($_COOKIE['theme']) || !RASPI_THEMES[$_COOKIE['theme']]) {
        $theme = "default";
        setcookie('theme', $theme);
    } else {
        $theme = $_COOKIE['theme'];
    }
    return RASPI_THEMES[$theme];
}

function getColorOpt()
{
    $defaultColor = defined('RASPI_BRAND_COLOR') ? RASPI_BRAND_COLOR : '#2b8080';

    if (!isset($_COOKIE['color'])) {
        $color = $defaultColor;
    } else {
        $color = $_COOKIE['color'];
    }

    // Define the regex pattern for valid CSS color formats
    $colorPattern = "/^(" .
        "#([a-fA-F0-9]{3}|[a-fA-F0-9]{6})" . "|" .           	// hex colors
        "rgb\(\s*(?:\d{1,3}\s*,\s*){2}\d{1,3}\s*\)" . "|" .     // RGB
        "rgba\(\s*(?:\d{1,3}\s*,\s*){3}\s*(0|0\.\d+|1)\s*\)" . "|" . // RGBA
        "[a-zA-Z]+" .                                         	// named colors
    ")$/i";

    if (!preg_match($colorPattern, $color)) {
        // return default color if not valid
        $color = $defaultColor;
    }

    return $color;
}

/**
 * Renders brand icon (navbar, sidebar + login page)
 * Set with RASPI_BRAND_ICON in config.php
 */
function renderBrandIcon($width = 70, $height = 70, $class = 'navbar-logo', $static = true)
{
    $icon = defined('RASPI_BRAND_ICON') ? trim(RASPI_BRAND_ICON) : '';
    $class = htmlspecialchars($class, ENT_QUOTES, 'UTF-8');

    if ($icon === '') {
        $query = $static ? '?static=1' : '';
        echo '<img src="app/img/raspAP-logo.php'.$query.'" class="'.$class.'" width="'.(int)$width.'" height="'.(int)$height.'">';
        return;
    }

    // FontAwesome icon classes
    if (preg_match('/^(fa[srlbdk]?|fa-\w+)\s+fa-[\w-]+/', $icon)) {
        echo '<i class="'.htmlspecialchars($icon, ENT_QUOTES, 'UTF-8').' '.$class.'-icon" style="font-size: '.(int)$height.'px; color: var(--raspap-theme-color);"></i>';
        return;
    }

    echo '<img src="'.htmlspecialchars($icon, ENT_QUOTES, 'UTF-8').'" class="'.$class.'" width="'.(int)$width.'" height="'.(int)$height.'">';
}

function getBridgedState()
{

	$hostapdIni = RASPI_CONFIG . '/hostapd.ini';
	if (!file_exists($hostapdIni)) {
		return 0;
	} else {
		$arrHostapdConf = parse_ini_file($hostapdIni);
	}
    return  $arrHostapdConf['BridgedEnable'];
 }

// Returns VPN provider ID, if defined
function getProviderID()
{
    if (RASPI_VPN_PROVIDER_ENABLED) {
        $arrProvider = parse_ini_file(RASPI_CONFIG.'/provider.ini');
        if (isset($arrProvider['providerID'])) {
            return $arrProvider['providerID'];
        }
    }
}

/**
 * Validates the format of a CIDR notation string
 *
 * @param string $cidr
 * @return bool
 */
function validateCidr($cidr)
{
    $parts = explode('/', $cidr);
    if(count($parts) != 2) {
        return false;
    }
    $ip = $parts[0];
    if(!preg_match('/^[0-9]{1,3}$/D', $parts[1])) {
        return false;
    }
    $netmask = intval($parts[1]);

    if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $netmask <= 32;
    }
    if(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return $netmask <= 128;
    }
    return false;
}    

// Validates a host or FQDN
function validate_host($host)
{
  return preg_match('/^([a-z\d](-*[a-z\d])*)(\.([a-z\d](-*[a-z\d])*))*$/i', $host);
}

/**
 * Validates a MAC address
 *
 * @param string $mac
 * @return bool
 */
function validateMac($mac) {
    $macAddress = strtoupper(preg_replace('/[^a-fA-F0-9]/', '', $mac));
    if (strlen($macAddress) !== 12) {
        return false;
    }
    if (!ctype_xdigit($macAddress)) {
        return false;
    }
    return true;
}

// Gets dark mode toggle value
// @return boolean
function getDarkMode()
{
    if (isset($_COOKIE['use_system_color_scheme']) && $_COOKIE['use_system_color_scheme'] == 'true') {
        $preferredColorScheme = isset($_COOKIE['system_color_scheme']) ? $_COOKIE['system_color_scheme'] : 'light';
        return $preferredColorScheme === 'dark';
    } else {
        if (isset($_COOKIE['theme_mode']) && $_COOKIE['theme_mode'] === 'dark') {
            return true;
        } else {
            return false;
        }
    }
}

// Sets data-bs-theme
// @return string
function setTheme()
{
    if (getDarkMode()) {
        echo 'data-bs-theme="dark"';
    } else {
        echo 'data-bs-theme="light"';
    }
}
// search array for matching string and return only first matching group
function preg_only_match($pat,$haystack)
{
  $match = "";
  if(!empty($haystack) && !empty($pat)) {
    if(!is_array($haystack)) $haystack = array($haystack);
    $str = preg_grep($pat,$haystack);
    if (!empty($str) && preg_match($pat,array_shift($str),$match) === 1 ) $match = $match[1];
  }
  return $match;
}

// Sanitizes a string for QR encoding
// @param string $str
// @return string
function qr_encode($str)
{
    return preg_replace('/(?<!\\\)([\":;,])/', '\\\\\1', $str);
}

function evalHexSequence($string)
{
    $evaluator = function ($input) {
	return hex2bin($input[1]);
    };
    return preg_replace_callback('/\\\x(..)/', $evaluator, $string);
}

function hexSequence2lower($string) {
 return preg_replace_callback('/\\\\x([0-9A-F]{2})/', function($b){ return '\x'.strtolower($b[1]); }, $string);
}

/* File upload callback object
 *
 */
class validation
{
    public function check_name_length($object)
    {
        if (strlen($object->file['filename']) > 255) {
            $object->set_error('File name is too long.');
        }
    }
}

/* Resolves public IP address
 *
 * Queries each lookup service in turn and returns the first valid
 * IP address, so a service that is down or blocked (e.g. by a DNS
 * filter) does not leave the address empty. The last service is
 * addressed by IP, so it does not depend on DNS at all; it returns
 * key=value lines, of which the 'ip=' line is used. A short timeout
 * per service keeps the page load short when there is no connectivity.
 *
 * @return string $public_ip, or an empty string if no service answered
 */
function get_public_ip()
{
    $services = [
        'https://ipinfo.io/ip',
        'https://ifconfig.me/ip',
        'https://1.1.1.1/cdn-cgi/trace',
    ];
    foreach ($services as $service) {
        $output = [];
        exec('wget --timeout=2 --tries=1 -qO - ' . escapeshellarg($service) . ' 2>/dev/null', $output);
        foreach ($output as $line) {
            $public_ip = trim(preg_replace('/^ip=/', '', $line));
            if (filter_var($public_ip, FILTER_VALIDATE_IP) !== false) {
                return $public_ip;
            }
        }
    }
    return '';
}

/* Returns the public IP address, cached for a short time
 *
 * A successful lookup is kept in a cache file for all sessions. The
 * cache is bound to the interface of the route to the internet, so the
 * address is looked up again when that changes (e.g. when a VPN is
 * connected). Without a safe cache directory the address is looked up
 * every time.
 *
 * @param int $ttl cache lifetime in seconds
 * @return string $public_ip, or an empty string if no service answered
 */
function get_public_ip_cached(int $ttl = 120): string
{
    require_once __DIR__ . '/internetRoute.php';
    $iface = getInternetPath()['interface'] ?? '';
    $cacheDir = get_private_cache_dir();
    $cacheFile = ($cacheDir !== null) ? $cacheDir . '/public-ip.json' : null;

    if ($cacheFile !== null && is_file($cacheFile) && !is_link($cacheFile)) {
        $cache = json_decode((string)file_get_contents($cacheFile), true);
        $age = time() - (int)($cache['time'] ?? 0);
        if (is_array($cache)
            && ($cache['iface'] ?? null) === $iface
            && filter_var($cache['ip'] ?? '', FILTER_VALIDATE_IP) !== false
            && $age >= 0 && $age < $ttl
        ) {
            return $cache['ip'];
        }
    }

    $public_ip = get_public_ip();
    if ($cacheFile !== null && $public_ip !== '') {
        // write to a temporary file first, so a reader never sees a
        // partly written cache
        $tmpFile = tempnam($cacheDir, 'ip');
        if ($tmpFile !== false) {
            $cache = ['ip' => $public_ip, 'iface' => $iface, 'time' => time()];
            if (file_put_contents($tmpFile, json_encode($cache)) === false || !rename($tmpFile, $cacheFile)) {
                @unlink($tmpFile);
            }
        }
    }
    return $public_ip;
}

/* Returns a cache directory that is private to the user that runs PHP
 *
 * Used for the public IP cache and the login help QR code.
 * The directory is private to the user that runs PHP. If it is owned by
 * another user, is a symlink or is accessible by other users, it is not
 * used, so other local users can not change or replace the cache.
 *
 * @return string|null the directory, or null if there is no safe one
 */
function get_private_cache_dir(): ?string
{
    if (!function_exists('posix_geteuid')) {
        return null;
    }
    $uid = posix_geteuid();
    $dir = sys_get_temp_dir() . '/raspap-' . $uid;
    if (!file_exists($dir) && !is_link($dir) && !@mkdir($dir, 0700)) {
        return null;
    }
    clearstatcache(true, $dir);
    if (is_link($dir) || !is_dir($dir) || fileowner($dir) !== $uid || (fileperms($dir) & 0077) !== 0) {
        return null;
    }
    return $dir;
}

// Load non default JS/ECMAScript in footer
function loadFooterScripts($extraFooterScripts)
{
    foreach ($extraFooterScripts as $script) {
        echo '<script type="text/javascript" src="' , $script['src'] , '"';
        if ($script['defer']) {
            echo ' defer="defer"';
        }
        echo '></script>' , PHP_EOL;
    }
}

/**
 * Checks that a network interface name is safe to use in paths and commands.
 * It does not check that the interface exists, see validateInterface().
 *
 * @param mixed $interface
 * @return bool
 */
function isValidInterfaceName($interface): bool
{
    return is_string($interface) && preg_match('/^[a-zA-Z0-9_.-]{1,15}$/D', $interface) === 1;
}

/**
 * Validate whether the given network interface exists on the system.
 * This function retrieves all currently available network interfaces using the `ip link show` command
 * and checks if the provided interface name is in the list.
 */
function validateInterface($interface)
{
    // Retrieve all available network interfaces
    $valid_interfaces = shell_exec('ip -o link show | awk -F": " \'{print $2}\'');

    // Convert to array (one interface per line)
    $valid_interfaces = explode("\n", trim($valid_interfaces));

    // Check if the provided interface exists in the list
    return in_array($interface, $valid_interfaces, true);
}

/**
 * Prepares an ajax endpoint that returns JSON
 *
 * Accepts POST only, so the CSRF token is always verified. Releases the
 * session lock, so a slow endpoint does not block other requests from
 * the same session. Call this after authenticate.php.
 */
function initAsyncJsonEndpoint()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }
    session_write_close();
    header('Content-Type: application/json');
}

/**
 * Returns ISO standard 2-letter country codes
 *
 * @param string $locale
 * @param boolean $flag
 * @see   https://salsa.debian.org/debian/isoquery/
*/
function getCountryCodes($locale = 'en', $flag = true) {
    define("FLAG_SUPPORT", "3.3.0");
    $output = [];
    $version = shell_exec("isoquery --version | grep -oP '(?<=isoquery )\d+\.\d+\.\d+'");
    $compat = checkReleaseVersion(FLAG_SUPPORT, $version);

    if ($flag && $compat) {
        $opt = '--flag';
    }
    exec("isoquery $opt --locale " . escapeshellarg($locale) . " | awk -F'\t' '{print $5 \"\t\" $0}' | sort | cut -f2-", $output);

    $countryData = [];
    foreach ($output as $line) {
        $parts = explode("\t", $line);
        if (count($parts) >= 2) {
            $countryCode = $parts[0];
            if ($flag) {
                $countryFlag = $parts[3];
                $countryName = $parts[4] .' ';
            } else {
                $countryName = $parts[3];
            }
            $countryData[$countryCode] = $countryName.$countryFlag;
        }
    }
    return $countryData;
}

/**
 * Compares the current release with the latest available release
 *
 * @param string $installed
 * @param string $latest
 * @return boolean
 */
function checkReleaseVersion($installed, $latest) {
    $installedArray = explode('.', $installed);
    $latestArray = explode('.', $latest);

    // compare segments of the version number
    for ($i = 0; $i < max(count($installedArray), count($latestArray)); $i++) {
        $installedSegment = (int)($installedArray[$i] ?? 0);
        $latestSegment = (int)($latestArray[$i] ?? 0);

        if ($installedSegment < $latestSegment) {
            return true;
        } elseif ($installedSegment > $latestSegment) {
            return false;
        }
    }
    return false;
}

/**
 * Returns the update steps found in the installer log. Step 6 indicates
 * the update completed and step 7 that the installer reported an error
 *
 * @param string $logFile
 * @param int $since ignore a log last modified before this timestamp
 * @return array
 */
function getUpdateLogStatus($logFile, $since = 0) {
    $steps = [];
    if (!is_readable($logFile) || filemtime($logFile) < $since) {
        return $steps;
    }
    $searchStrings = [
        'Configure update' => 1,
        'Updating sources' => 2,
        'Installing required packages' => 3,
        'Cloning latest files' => 4,
        'Installing application' => 5,
        'Installation completed' => 6
    ];
    $handle = fopen($logFile, 'r');
    if ($handle === false) {
        return $steps;
    }
    while (($line = fgets($handle)) !== false) {
        // installer errors are logged as "[ ✘ error ] message"
        if (preg_match('/^\[[^\]]*\berror\b/', $line)) {
            $steps[] = 7;
            break;
        }
        foreach ($searchStrings as $searchString => $value) {
            if (strpos($line, $searchString) !== false && !in_array($value, $steps)) {
                $steps[] = $value;
            }
        }
        if (in_array(6, $steps)) {
            break;
        }
    }
    fclose($handle);
    return $steps;
}

 /**
 * Returns logfile contents up to a maximum defined limit, in kilobytes
 *
 * @param string $file_path
 * @param string $file_data optional
 * @return string $log_limited
 */
function getLogLimited($file_path, $file_data = null) {
    $limit_in_kb = isset($_SESSION['log_limit']) ? $_SESSION['log_limit'] : RASPI_LOG_SIZE_LIMIT;
    $limit = $limit_in_kb * 1024; // convert KB to bytes

    if ($file_data === null) {
        $file_size = filesize($file_path);
        $start_position = max(0, $file_size - $limit);
        $log_limited = file_get_contents($file_path, false, null, $start_position);
    } else {
        $file_size = strlen($file_data);
        $start_position = max(0, $file_size - $limit);
        $log_limited = substr($file_data, $start_position);
    }
    return $log_limited;
 }

/**
 * Function to darken a color by a percentage
 * From @marek-guran's material-dark theme for RaspAP
 * Author URI: https://github.com/marek-guran
 */
function darkenColor($color, $percent)
{
    $percent /= 100;
    $r = hexdec(substr($color, 1, 2));
    $g = hexdec(substr($color, 3, 2));
    $b = hexdec(substr($color, 5, 2));

    $r = round($r * (1 - $percent));
    $g = round($g * (1 - $percent));
    $b = round($b * (1 - $percent));

    return sprintf("#%02x%02x%02x", $r, $g, $b);
}

/**
 * Function to lighten a color by a percentage
 * From @marek-guran's material-dark theme for RaspAP
 * Author URI: https://github.com/marek-guran
 */
function lightenColor($color, $percent)
{
    $percent /= 100;
    $r = hexdec(substr($color, 1, 2));
    $g = hexdec(substr($color, 3, 2));
    $b = hexdec(substr($color, 5, 2));

    $r = round($r + (255 - $r) * $percent);
    $g = round($g + (255 - $g) * $percent);
    $b = round($b + (255 - $b) * $percent);

    return sprintf("#%02x%02x%02x", $r, $g, $b);
}

/**
 * Returns the limit for failed logins (RASPI_LOGIN_MAX_FAILURES and
 * RASPI_LOGIN_LOCK_TIME), with the counts in the private cache directory
 *
 * @return \RaspAP\Auth\LoginLimiter
 */
function getLoginLimiter(): \RaspAP\Auth\LoginLimiter
{
    return new \RaspAP\Auth\LoginLimiter(get_private_cache_dir(), RASPI_LOGIN_MAX_FAILURES, RASPI_LOGIN_LOCK_TIME);
}

/**
 * Returns the message for a client that must wait after failed logins
 *
 * @param int $wait the wait time in seconds
 * @return string
 */
function loginLockMessage(int $wait): string
{
    $minutes = max(1, (int)ceil($wait / 60));
    return sprintf(ngettext(
        "Too many failed logins. Try again in %d minute.",
        "Too many failed logins. Try again in %d minutes.",
        $minutes
    ), $minutes);
}

/**
 * Returns the path of the uploaded avatar from the avatar cookie
 *
 * The upload (ajax/system/sys_avatar_upload.php) sets the cookie to
 * app/img/avatars/<name>.<ext>. Other values are not used.
 *
 * @return string|null the path, or null if there is no valid avatar
 */
function getAvatarPath(): ?string
{
    $path = $_COOKIE['avatar'] ?? null;
    if (!is_string($path) || !preg_match('#^app/img/avatars/[A-Za-z0-9_-]+\.[A-Za-z0-9]{1,5}$#', $path)) {
        return null;
    }
    return file_exists($path) ? $path : null;
}

/**
 * Returns a custom user avatar or placeholder
 * @return string $avatar
 */
function getUserAvatar()
{
    $userId = htmlspecialchars($_SESSION['user_id'] ?? '', ENT_QUOTES);
    $avatarPath = getAvatarPath();

    if ($avatarPath !== null) {
        $avatar = '<span class="text-muted small">' . $userId . '</span>';
        $avatar .= '<img class="avatar topbar-avatar" src="' . htmlspecialchars($avatarPath, ENT_QUOTES) . '">';
    } else {
        $avatar = '<span class="text-muted small">' . $userId . '</span>';
        $avatar .= '<i class="fas fa-user-circle text-muted fa-3x"></i>';
    }
    return $avatar;
}

/**
 * Determines if a given interface name is configured with
 * predictable naming
 * @param string $interface
 * @return boolean
 */
function isPredictableIfaceName($interface)
{
    $pattern = '/^(eth|en|wlan|wlp|eno)[0-9]+$/';
    $enx_pattern = '/^(enx|wlx)[0-9a-fA-F]{12}$/';
    if (preg_match($pattern, $interface) ||
        preg_match($enx_pattern, $interface)) {
        return true;
    } else {
        return false;
    }
}

/**
 * Checks if a wireless interface is in access point mode
 *
 * Uses iw first. The kernel does not give wireless extensions (iwconfig)
 * to Wi-Fi 7 (MLO) devices, so iwconfig is only a fallback.
 *
 * @param string $interface
 * @return boolean
 */
function isAccessPoint($interface)
{
    exec('iw dev ' . escapeshellarg($interface) . ' info 2>/dev/null', $iwInfo);
    if (!empty($iwInfo)) {
        return preg_grep('/^\s*type AP$/', $iwInfo) !== [];
    }
    exec('iwconfig ' . escapeshellarg($interface) . ' 2>/dev/null', $iwconfig);
    return preg_grep('/mode:master/i', $iwconfig) !== [];
}

/**
 * Sets a configuration option value
 * @param string $option
 * @param string $value
 * @return boolean
 */
function setConfigurationOption($option, $value)
{
    $file = $_SERVER['DOCUMENT_ROOT'].'/includes/config.php';
    $content = file_get_contents($file);
    $pattern = "/define\('$option', (true|false)\);/";
    if (preg_match($pattern, $content)) {
        $replace = "define('$option', $value);";
        $tmp = preg_replace($pattern, $replace, $content);
        if (file_put_contents($file, $tmp) > 0) {
            return true;
        } else {
            return false;
        }
    } else {
        return false;
    }
}

function renderStatus($hostapd_led, $hostapd_status, $memused_led, $memused, $cputemp_led, $cputemp)
{
    ?>
    <div class="row g-0">
      <div class="col-4 ms-2 sidebar-brand-icon">
        <?php renderBrandIcon(70, 70, 'navbar-logo'); ?>
      </div>
      <div class="col ml-2">
        <div class="ml-1 sb-status"><?php echo _("Status"); ?></div>
        <div class="info-item-xs"><span class="icon">
          <i class="fas fa-fw fa-circle hostapd-led <?php echo ($hostapd_led); ?>"></i></span> <?php echo _("Hotspot").' '. _($hostapd_status); ?>
        </div>
        <div class="info-item-xs"><span class="icon">
          <i class="fas fa-fw fa-memory <?php echo ($memused_led); ?>"></i></span> <?php echo _("Mem Use").': '. htmlspecialchars(strval($memused), ENT_QUOTES); ?>%
        </div>
        <div class="info-item-xs"><span class="icon">
          <i class="fas fa-fw fa-microchip <?php echo ($cputemp_led); ?>"></i></span> <?php echo _("CPU").': '. htmlspecialchars($cputemp, ENT_QUOTES); ?>°C
        </div>
      </div>
    </div>
    <?php
}


/**
 * Executes a callback with a timeout
 *
 * @param callable $callback function to execute
 * @param int $interval timeout in milliseconds
 * @return mixed result of the callback
 * @throws \Exception if the execution exceeds the timeout or an error occurs
 */
function callbackTimeout(callable $callback, int $interval)
{
    $startTime = microtime(true); // use high-resolution timer
    $result = $callback();
    $elapsed = (microtime(true) - $startTime) * 1000;

    if ($elapsed > $interval) {
        throw new \Exception('Operation timed out');
    }

    return $result;
}

/**
 * Returns the state of the captive portal helper (raspap-captive-portal.sh)
 *
 * @return array|null state, uplink, url, since, until and auto, or null if there is no state
 */
function getCaptivePortalState(): ?array
{
    $file = '/run/raspap/captive-portal';
    if (!is_file($file) || !is_readable($file)) {
        return null;
    }
    $state = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^(state|uplink|url|since|until|auto)=(.*)$/', $line, $m)) {
            $state[$m[1]] = $m[2];
        }
    }
    return isset($state['state']) ? $state : null;
}

/**
 * Adds a warning while the uplink has a captive portal. In the state
 * "detected", the warning has a button that allows the login for 5 minutes.
 * In portal mode, it has the link to the login page and a button that ends
 * portal mode. The warning stays until the user closes it.
 *
 * @param object $status StatusMessage
 */
function addCaptivePortalMessage($status): void
{
    $portal = getCaptivePortalState();
    $state = $portal['state'] ?? '';
    if ($state !== 'portal' && $state !== 'detected') {
        return;
    }
    $url = $portal['url'] ?? '-';
    // the URL comes from the portal, so it must match a strict pattern
    $link = '';
    if (strlen($url) <= 2048 && preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[^\s"\'<>]*)?$#', $url)) {
        $link = ' <a href="' . htmlspecialchars($url, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">'
            . _('Open the login page') . '</a>';
    }
    if ($state === 'detected') {
        $message = _('The uplink network needs a login (captive portal). The VPN tunnel can not connect until the login.')
            . ' <button type="button" class="btn btn-sm btn-warning ms-1 js-captive-portal" data-action="open">'
            . _('Allow the login for 5 minutes') . '</button>';
    } else {
        $message = _('The uplink network needs a login (captive portal). On a device that is connected to the hotspot, open a website that starts with http://. The login page of the network then opens. After the login, the VPN tunnel connects again.')
            . $link;
        $until = (int)($portal['until'] ?? 0);
        if ($until > 0) {
            $message .= ' ' . sprintf(_('The login is allowed until %s.'), formatSystemTime($until))
                . ' <button type="button" class="btn btn-sm btn-outline-secondary ms-1 js-captive-portal" data-action="close">'
                . _('End the login now') . '</button>';
        }
    }
    $status->addMessage($message, 'warning alert-persistent');
}

/**
 * Returns the time zone of the system. PHP uses UTC when date.timezone is
 * not set, but the user expects the time zone of the device.
 *
 * @return DateTimeZone
 */
function getSystemTimeZone(): DateTimeZone
{
    $zone = trim((string)@file_get_contents('/etc/timezone'));
    if ($zone === '' && is_link('/etc/localtime')) {
        $zone = preg_replace('#^.*/zoneinfo/#', '', (string)readlink('/etc/localtime'));
    }
    try {
        return new DateTimeZone($zone ?: date_default_timezone_get());
    } catch (Exception $e) {
        return new DateTimeZone(date_default_timezone_get());
    }
}

/**
 * Formats a time in the time zone of the system
 *
 * @param int $timestamp
 * @return string time as HH:MM
 */
function formatSystemTime(int $timestamp): string
{
    return (new DateTime('@' . $timestamp))->setTimezone(getSystemTimeZone())->format('H:i');
}
