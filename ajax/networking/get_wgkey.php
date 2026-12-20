<?php
require_once '../../includes/autoload.php';
require_once '../../includes/CSRF.php';
require_once '../../includes/session.php';
require_once '../../includes/config.php';
require_once '../../includes/authenticate.php';

// pre-shared key shared by the server and the peer, mixed into the
// handshake for post-quantum resistance
if (($_POST['entity'] ?? '') === 'wg-psk') {
    $psk_tmp = '/tmp/wg-psk.key';
    $umask = umask(077);
    exec('wg genpsk > '.$psk_tmp, $return, $rc);
    umask($umask);
    $wgdata['psk'] = ($rc === 0) ? trim(file_get_contents($psk_tmp)) : '';
    exec('sudo mv '.$psk_tmp.' '.RASPI_WIREGUARD_PATH.'wg-psk.key', $return);
    echo json_encode($wgdata);
    exit;
}

// generate a public/private key pair for the server or the peer
$entity = $_POST['entity'] ?? '';
if (!in_array($entity, ['wg-server', 'wg-peer'], true)) {
    http_response_code(400);
    exit;
}

$pubkey = RASPI_WIREGUARD_PATH.$entity.'-public.key';
$privkey = RASPI_WIREGUARD_PATH.$entity.'-private.key';
$pubkey_tmp = '/tmp/'.$entity.'-public.key';
$privkey_tmp = '/tmp/'.$entity.'-private.key';

$umask = umask(077);
exec("wg genkey | tee $privkey_tmp | wg pubkey > $pubkey_tmp", $return, $rc);
umask($umask);
$wgdata['pubkey'] = ($rc === 0) ? trim(file_get_contents($pubkey_tmp)) : '';
exec("sudo mv $privkey_tmp $privkey", $return);
exec("sudo mv $pubkey_tmp $pubkey", $return);

echo json_encode($wgdata);
